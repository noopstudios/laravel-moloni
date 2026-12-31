<?php

namespace Noop\Moloni\Actions;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\Moloni;
use Noop\Moloni\MoloniClient;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Vat;
use Throwable;

/**
 * Records a document that already exists in Moloni (issued before the package, or whose row was
 * lost) as an Issued row, in the shapes the package's own documents have, so balances, receipts
 * and credit notes count it. Nothing is written to Moloni, no job is dispatched, and
 * DocumentIssued never fires: hosts react to it (e.g. by emailing the document), and an adopted
 * document was issued, and sent, long ago.
 *
 * One row per (platform, company_id, document_id): adopting again returns it, when it is the same type for
 * the same invoiceable, issued or superseded (and, for a known document, of the same total). The
 * row is inserted in a savepoint, so adopting inside a host transaction survives a concurrent
 * adoption of the same document (on PostgreSQL a failed insert would otherwise abort the host
 * transaction).
 *
 * A receipt or credit note links to the documents it settles or credits, which must already be in
 * the package: adopt in the order Moloni issued them. They are locked in ascending id order and
 * what they still owe is read with FOR UPDATE, as receipts do, so an adoption never allocates more
 * than a document owes in the package (the same guarantees and deadlock rules as Moloni::receipt()).
 */
class AdoptDocument
{
    /** payload.adopted.source of a document read from Moloni. */
    public const SOURCE_MOLONI = 'moloni';

    /** payload.adopted.source of a document recorded from what the application knew. */
    public const SOURCE_KNOWN = 'known';

    /** Document amounts a rebuilt request cannot carry: any of them non-zero leaves it unrebuilt. */
    private const DOCUMENT_ADJUSTMENTS = ['financial_discount', 'financial_discount_value', 'comercial_discount_value', 'deduction_value'];

    /** Tries of a transaction the package owns, when it deadlocks. */
    private const DEADLOCK_ATTEMPTS = 3;

    public function __construct(private readonly MoloniClient $client) {}

    /**
     * Refuses (Validation) to act on a document adopted with Moloni::adoptKnown(): the package never
     * read it from Moloni, whose company may not even be the configured one, so it neither calls
     * Moloni for it nor records receipts or credit notes against it.
     */
    public static function assertNotKnown(InvoiceDocument $document): void
    {
        if (self::isKnown($document)) {
            throw new MoloniException(Message::get('The document :document was adopted from what the application knew, not read from Moloni: the package cannot act on it.', [
                'document' => $document->document_number ?? $document->reference,
            ]), FailureType::Validation);
        }
    }

    /**
     * Whether the document was adopted with Moloni::adoptKnown().
     */
    public static function isKnown(InvoiceDocument $document): bool
    {
        return ($document->payload['adopted']['source'] ?? null) === self::SOURCE_KNOWN;
    }

    /**
     * Adopts a document of the configured company, read with documents/getOne (and, for a credit
     * note, its origin too, to match the credited lines).
     */
    public function fromMoloni(DocumentType $type, int $documentId, ?Model $invoiceable): InvoiceDocument
    {
        $owner = $this->owner($type, $documentId, $invoiceable);
        $companyId = app(MoloniSettings::class)->companyIdOrNull()
            ?? throw new MoloniException(Message::get('No Moloni company is configured.'), FailureType::Validation);
        $platform = app(Platform::class)->key();

        // A plain read: a repeated call needs nothing from Moloni. A concurrent first call is
        // caught by the unique key when inserting.
        $existing = InvoiceDocument::query()->where('platform', $platform)->where('company_id', $companyId)->where('document_id', $documentId)->first();

        if ($existing !== null) {
            return $this->same($existing, $type, $owner);
        }

        // Moloni is read before any transaction or lock.
        $row = $this->client->document($documentId);
        $this->assertRow($row, $type, $documentId, $companyId);
        $amounts = $this->associations($row, $type, $documentId);
        $originProducts = $type === DocumentType::CreditNote ? ($this->client->document((int) array_key_first($amounts))['products'] ?? null) : null;

        $issuedAt = self::date($row['date'] ?? null) ?? throw self::unreadable($documentId, 'date');
        $reference = is_string($row['our_reference'] ?? null) && trim($row['our_reference']) !== ''
            ? $row['our_reference']
            // Receipts never have one.
            : MoloniClient::documentNumber($row) ?? throw self::unreadable($documentId, 'number');
        $vat = is_scalar($row['entity_vat'] ?? null) ? (string) $row['entity_vat'] : null;
        $payload = [];
        $invoice = null;
        $creditable = false;

        if (in_array($type, [DocumentType::Invoice, DocumentType::InvoiceReceipt], true)) {
            $invoice = $this->invoiceOf($row);
            $payload = is_string($invoice) ? [] : ['invoice' => $invoice->toArray()];
            $creditable = ! is_string($invoice);
        }

        $dueAt = $type === DocumentType::Invoice ? self::date($row['expiration_date'] ?? null) : null;

        if ($dueAt !== null && $dueAt->greaterThanOrEqualTo($issuedAt)) {
            // What a reissue keeps when it is not given a term.
            $payload['due_in_days'] = (int) $issuedAt->diffInDays($dueAt);
        }

        $payload['adopted'] = [
            'source' => self::SOURCE_MOLONI,
            'creditable' => $creditable,
            ...(is_string($invoice) ? ['reason' => $invoice] : []),
            // Snapshots, for the host's import report (see InvoiceDocument::adoptionGapCents()).
            'reconciled_cents' => MoloniClient::cents($row['reconciled_value'] ?? null),
            'reverse_document_ids' => self::reverseIds($row),
        ];

        $attributes = [
            'type' => $type,
            'platform' => $platform,
            'company_id' => $companyId,
            'document_set_id' => is_numeric($row['document_set_id'] ?? null) ? (int) $row['document_set_id'] : null,
            'reference' => $reference,
            'expected_total_cents' => MoloniClient::cents($row['net_value'] ?? null) ?? throw self::unreadable($documentId, 'net_value'),
            'customer_id' => is_numeric($row['customer_id'] ?? null) ? (int) $row['customer_id'] : null,
            'customer_number' => is_scalar($row['entity_number'] ?? null) && (string) $row['entity_number'] !== '' ? (string) $row['entity_number'] : null,
            'customer_vat' => Vat::isFinalConsumer($vat) ? null : $vat,
            'document_id' => $documentId,
            'document_number' => MoloniClient::documentNumber($row),
            'issued_at' => $issuedAt,
            'due_at' => $dueAt,
            'payload' => $payload,
        ];

        $credited = $row['products'] ?? null;

        return $this->record($attributes, $this->localTargets($platform, $companyId, $amounts, $reference), $owner, self::SOURCE_MOLONI, is_array($credited) ? $credited : [], $originProducts);
    }

    /**
     * Adopts a document from what the application knows, without calling Moloni. It is never
     * creditable by the package, and a known credit note counts as one whose lines are unknown.
     */
    public function fromKnown(KnownDocument $known, ?Model $invoiceable): InvoiceDocument
    {
        $owner = $this->owner($known->type, $known->documentId, $invoiceable);
        $platform = app(Platform::class)->key();
        $existing = InvoiceDocument::query()->where('platform', $platform)->where('company_id', $known->companyId)->where('document_id', $known->documentId)->first();

        if ($existing !== null) {
            return $this->same($existing, $known->type, $owner, $known->totalCents);
        }

        $targets = [];

        foreach ($known->allocations as [$document, $cents]) {
            if (isset($targets[$document->id])) {
                throw new InvalidArgumentException(Message::get('Each allocation of a known document must be a saved document and an amount in cents.'));
            }

            $targets[$document->id] = $cents;
        }

        $vat = Vat::normalize($known->customerVat);
        $issuedAt = CarbonImmutable::createFromFormat('!Y-m-d', $known->issuedOn->format('Y-m-d'), Moloni::TIMEZONE);

        return $this->record([
            'type' => $known->type,
            'platform' => $platform,
            'company_id' => $known->companyId,
            'reference' => $known->reference,
            'expected_total_cents' => $known->totalCents,
            'customer_vat' => Vat::isFinalConsumer($vat) ? null : $vat,
            'document_id' => $known->documentId,
            'document_number' => $known->documentNumber,
            'issued_at' => $issuedAt,
            'payload' => ['adopted' => ['source' => self::SOURCE_KNOWN, 'creditable' => false]],
        ], $targets, $owner, self::SOURCE_KNOWN, null, null);
    }

    /**
     * Classic keys carry no platform: rows adopted before there was one hold them.
     */
    private static function operationKey(string $platform, int $companyId, int $documentId): string
    {
        return ($platform === ClassicPlatform::KEY ? 'adopt' : "adopt:{$platform}").":{$companyId}:{$documentId}";
    }

    /**
     * The invoiceable as a [morph class, key] pair, after checking the request.
     *
     * @return array{0: string, 1: string}|null
     */
    private function owner(DocumentType $type, int $documentId, ?Model $invoiceable): ?array
    {
        if ($type === DocumentType::Proforma) {
            throw new InvalidArgumentException(Message::get('Only invoices, invoice-receipts, receipts and credit notes can be adopted.'));
        }

        if ($documentId <= 0) {
            throw new InvalidArgumentException(Message::get('A Moloni document id must be greater than zero.'));
        }

        if ($invoiceable === null) {
            return null;
        }

        if (! $invoiceable->exists || $invoiceable->getKey() === null) {
            throw new InvalidArgumentException(Message::get('The invoiceable of an adopted document must be a saved model.'));
        }

        return [$invoiceable->getMorphClass(), (string) $invoiceable->getKey()];
    }

    /**
     * The row already recorded for the Moloni document, when it is the same type for the same
     * invoiceable (for a credit note, which takes its origin's, only when one was given), valid in
     * Moloni as far as the package knows (issued, or superseded by a reissue), and, when a total is
     * given (a known document), of that total.
     *
     * @param  array{0: string, 1: string}|null  $owner
     */
    private function same(InvoiceDocument $existing, DocumentType $type, ?array $owner, ?int $totalCents = null): InvoiceDocument
    {
        $existingOwner = $existing->invoiceable_type === null || $existing->invoiceable_id === null
            ? null
            : [$existing->invoiceable_type, (string) $existing->invoiceable_id];
        $sameOwner = ($type === DocumentType::CreditNote && $owner === null) || $existingOwner === $owner;

        if ($existing->type !== $type || ! $sameOwner) {
            throw new MoloniException(Message::get('The Moloni document :id is already in the package as another type of document or for another invoiceable.', ['id' => (int) $existing->document_id]), FailureType::Validation);
        }

        if (! in_array($existing->status, [DocumentStatus::Issued, DocumentStatus::Superseded], true) || $existing->document_id === null) {
            throw new MoloniException(Message::get('The Moloni document :id is already in the package, but not as an issued document.', ['id' => (int) $existing->document_id]), FailureType::Validation);
        }

        if ($totalCents !== null && $existing->expected_total_cents !== $totalCents) {
            throw new MoloniException(Message::get('The Moloni document :id is already in the package with another total.', ['id' => (int) $existing->document_id]), FailureType::Validation);
        }

        return $existing;
    }

    /**
     * Checks the document Moloni returned: of the requested type, closed (drafts and cancelled
     * documents are refused) and in the configured company.
     *
     * @param  array<string, mixed>  $row
     */
    private function assertRow(array $row, DocumentType $type, int $documentId, int $companyId): void
    {
        // Moloni's document_type_id of each type (sandbox).
        $typeId = match ($type) {
            DocumentType::Invoice => 1,
            DocumentType::InvoiceReceipt => 27,
            DocumentType::Receipt => 2,
            DocumentType::CreditNote => MoloniClient::CREDIT_NOTE_TYPE_ID,
            DocumentType::Proforma => null,
        };

        if (! is_numeric($row['document_type_id'] ?? null) || (int) $row['document_type_id'] !== $typeId) {
            throw new MoloniException(Message::get('The Moloni document :id is not of the type :type.', ['id' => $documentId, 'type' => $type->getLabel()]), FailureType::Validation);
        }

        if (! is_numeric($row['status'] ?? null) || (int) $row['status'] !== 1) {
            throw new MoloniException(Message::get('The Moloni document :id is a draft or cancelled, so it cannot be adopted.', ['id' => $documentId]), FailureType::Validation);
        }

        if (is_numeric($row['company_id'] ?? null) && (int) $row['company_id'] !== $companyId) {
            throw new MoloniException(Message::get('The Moloni document :id belongs to another Moloni company.', ['id' => $documentId]), FailureType::Validation);
        }
    }

    /**
     * What a receipt settles or a credit note credits, by Moloni id: a receipt at least one
     * document, a credit note exactly one.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, int> Moloni id => cents.
     */
    private function associations(array $row, DocumentType $type, int $documentId): array
    {
        if (! in_array($type, [DocumentType::Receipt, DocumentType::CreditNote], true)) {
            return [];
        }

        $entries = $row['associated_documents'] ?? null;

        if (! is_array($entries) || $entries === [] || ($type === DocumentType::CreditNote && count($entries) !== 1)) {
            throw new MoloniException(Message::get('The Moloni document :id cannot be adopted: a receipt must settle at least one document and a credit note credit exactly one.', ['id' => $documentId]), FailureType::Validation);
        }

        $amounts = [];

        foreach ($entries as $entry) {
            $associatedId = is_array($entry) ? ($entry['associated_id'] ?? null) : null;
            $cents = is_array($entry) ? MoloniClient::cents($entry['value'] ?? null) : null;

            if (! is_numeric($associatedId) || $cents === null || $cents < 0) {
                throw self::unreadable($documentId, 'associated_documents');
            }

            $amounts[(int) $associatedId] = ($amounts[(int) $associatedId] ?? 0) + $cents;
        }

        return $amounts;
    }

    /**
     * The package's rows of the Moloni documents a receipt or credit note acts on.
     *
     * @param  array<int, int>  $amounts  Moloni id => cents.
     * @return array<int, int> Row id => cents.
     */
    private function localTargets(string $platform, int $companyId, array $amounts, string $reference): array
    {
        if ($amounts === []) {
            return [];
        }

        $local = InvoiceDocument::query()->where('platform', $platform)->where('company_id', $companyId)->whereIn('document_id', array_keys($amounts))->pluck('id', 'document_id');
        $targets = [];

        foreach ($amounts as $moloniId => $cents) {
            $id = $local[$moloniId] ?? throw new MoloniException(Message::get('The Moloni document :id, which :reference settles or credits, is not in the package: adopt it first.', [
                'id' => $moloniId,
                'reference' => $reference,
            ]), FailureType::Validation);
            $targets[(int) $id] = $cents;
        }

        return $targets;
    }

    /**
     * Records the row and its links: the documents it acts on are locked and checked, the row is
     * inserted in a savepoint, and a concurrent adoption of the same document returns its row. A
     * request of the package for the same reference that has no Moloni id yet must be reconciled
     * instead: adopting beside it could leave two rows for one Moloni document.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, int>  $targets  Row id => cents.
     * @param  array{0: string, 1: string}|null  $owner
     * @param  array<array-key, mixed>|null  $credited  A credit note's lines from Moloni; null when unknown.
     */
    private function record(array $attributes, array $targets, ?array $owner, string $source, ?array $credited, mixed $originProducts): InvoiceDocument
    {
        /** @var DocumentType $type */
        $type = $attributes['type'];
        /** @var string $platform */
        $platform = $attributes['platform'];
        /** @var int $companyId */
        $companyId = $attributes['company_id'];
        /** @var int $documentId */
        $documentId = $attributes['document_id'];
        $reference = (string) $attributes['reference'];
        // A known document's total is what the application says: adopting it again must say the same.
        $totalCents = $source === self::SOURCE_KNOWN ? (int) $attributes['expected_total_cents'] : null;
        $connection = (new InvoiceDocument)->getConnection();

        return $connection->transaction(function () use ($connection, $attributes, $targets, $owner, $source, $credited, $originProducts, $type, $platform, $companyId, $documentId, $reference, $totalCents) {
            $locked = $this->lockTargets($type, $targets, $companyId, $source, $reference);

            if ($locked->isNotEmpty()) {
                // Adopted by another transaction while this one waited for the documents it acts
                // on, whose allocations it already counts: a locking read sees it even under a
                // host transaction's older snapshot.
                $existing = InvoiceDocument::query()->where('platform', $platform)->where('company_id', $companyId)->where('document_id', $documentId)->lockForUpdate()->first();

                if ($existing !== null) {
                    return $this->same($existing, $type, $owner, $totalCents);
                }
            }

            $unconfirmed = InvoiceDocument::query()
                ->where('platform', $platform)
                ->where('company_id', $companyId)
                ->where('type', $type)
                ->where('reference', $reference)
                ->whereNull('document_id')
                ->whereIn('status', DocumentStatus::live())
                ->exists();

            if ($unconfirmed) {
                throw new MoloniException(Message::get('A request for :reference in the package has not been confirmed yet: reconcile it instead of adopting the document.', ['reference' => $reference]), FailureType::Validation);
            }

            if ($type === DocumentType::Receipt) {
                $this->assertNoUnconfirmedReceipt($locked);
            }

            $this->assertOwed($locked, $targets, $reference);
            /** @var array<string, mixed> $payload */
            $payload = $attributes['payload'];

            if ($type === DocumentType::Receipt) {
                // As RequestReceipt::allocationsOf() reads them.
                $payload['allocations'] = $locked->map(fn (InvoiceDocument $invoice) => [
                    'invoice_document_id' => $invoice->id,
                    'moloni_document_id' => (int) $invoice->document_id,
                    'amount_cents' => $targets[$invoice->id],
                ])->values()->all();
            }

            if ($type === DocumentType::CreditNote) {
                $origin = $locked->firstOrFail();
                $owner = $this->originOwner($origin, $owner);
                $lines = $credited === null ? null : $this->creditLines($credited, $originProducts, $origin);
                // As RequestCreditNote::creditOf() reads it; an unmapped one stops further credit notes on its origin.
                $payload['credit'] = [
                    'origin_document_id' => $origin->id,
                    'moloni_document_id' => (int) $origin->document_id,
                    'lines' => $lines ?? [],
                    'all' => false,
                    'applied_cents' => $targets[$origin->id],
                    'unmapped' => $lines === null,
                ];
            }

            try {
                return $connection->transaction(function () use ($attributes, $payload, $owner, $targets, $platform, $companyId, $documentId) {
                    $document = new InvoiceDocument([
                        ...$attributes,
                        'operation_key' => self::operationKey($platform, $companyId, $documentId),
                        'status' => DocumentStatus::Issued,
                        'currency' => 'EUR',
                        // Honest: it exists in Moloni.
                        'insert_sent_at' => $attributes['issued_at'],
                        'attempts' => 0,
                        'payload' => $payload,
                    ]);

                    if ($owner !== null) {
                        [$document->invoiceable_type, $document->invoiceable_id] = $owner;
                    }

                    $document->save();

                    foreach ($targets as $id => $cents) {
                        InvoiceDocumentLink::create(['document_id' => $document->id, 'associated_document_id' => $id, 'amount_cents' => $cents]);
                    }

                    return $document;
                });
            } catch (UniqueConstraintViolationException) {
                // Adopted concurrently (a locking read sees it under a host transaction's older
                // snapshot), or the invoiceable's live slot is taken by another document.
                $existing = InvoiceDocument::query()->where('platform', $platform)->where('company_id', $companyId)->where('document_id', $documentId)->lockForUpdate()->first();

                if ($existing === null) {
                    throw new MoloniException(Message::get('Another live document already exists for :reference.', ['reference' => $reference]), FailureType::Validation);
                }

                return $this->same($existing, $type, $owner, $totalCents);
            }
        }, $connection->transactionLevel() === 0 ? self::DEADLOCK_ATTEMPTS : 1);
    }

    /**
     * The documents a receipt settles (issued invoices) or a credit note credits (an issued invoice
     * or invoice-receipt, or one superseded after it reached Moloni), locked in ascending id order.
     * What Moloni showed links only to documents read from Moloni, and a known document only to
     * known ones.
     *
     * @param  array<int, int>  $targets  Row id => cents.
     * @return Collection<int, InvoiceDocument>
     */
    private function lockTargets(DocumentType $type, array $targets, int $companyId, string $source, string $reference): Collection
    {
        if ($targets === []) {
            return new Collection;
        }

        $ids = array_keys($targets);
        sort($ids);
        $locked = InvoiceDocument::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

        if ($locked->count() !== count($ids)) {
            throw new MoloniException(Message::get('A document that :reference settles or credits is no longer in the package.', ['reference' => $reference]), FailureType::Validation);
        }

        foreach ($locked as $document) {
            if ($source === self::SOURCE_MOLONI) {
                self::assertNotKnown($document);
            } elseif (! self::isKnown($document)) {
                throw new MoloniException(Message::get(':reference was adopted from what the application knew, so it can only settle or credit documents adopted the same way, and :document was not.', [
                    'reference' => $reference,
                    'document' => $document->document_number ?? $document->reference,
                ]), FailureType::Validation);
            }

            $acts = $type === DocumentType::Receipt
                ? $document->type === DocumentType::Invoice && $document->status === DocumentStatus::Issued
                : in_array($document->type, [DocumentType::Invoice, DocumentType::InvoiceReceipt], true)
                    && in_array($document->status, [DocumentStatus::Issued, DocumentStatus::Superseded], true);

            if (! $acts || $document->document_id === null || $document->company_id !== $companyId) {
                throw new MoloniException(Message::get('The document :document that :reference settles or credits is not an issued invoice (or, for a credit note, invoice-receipt) of its company in the package.', [
                    'document' => $document->document_number ?? $document->reference,
                    'reference' => $reference,
                ]), FailureType::Validation);
            }

            $document->assertOnPlatform();
            // Not while it is being cancelled (Moloni::cancel() holds its lock).
            IssueDocument::assertNotBeingCancelled($document);
        }

        return $locked;
    }

    /**
     * No receipt of the package on the locked invoices is still without a Moloni id: its reference
     * is local only, so the reference check misses it, and reconciling it skips receipts recorded
     * on another row. Moloni may already have it as the receipt being adopted, and the job would
     * then insert it again. Read with FOR UPDATE through a join, as outstandingCentsForUpdate()
     * reads receipts, so a receipt committed while this transaction waited for the locks is seen.
     *
     * @param  Collection<int, InvoiceDocument>  $locked
     */
    private function assertNoUnconfirmedReceipt(Collection $locked): void
    {
        $waiting = (new InvoiceDocument)->getConnection()->table('invoice_document_links', 'l')
            ->join('invoice_documents as r', 'r.id', '=', 'l.document_id')
            ->whereIn('l.associated_document_id', $locked->modelKeys())
            ->where('r.type', DocumentType::Receipt->value)
            ->whereIn('r.status', array_map(fn (DocumentStatus $status) => $status->value, DocumentStatus::live()))
            ->whereNull('r.document_id')
            ->orderBy('l.associated_document_id')
            ->lockForUpdate()
            ->pluck('l.associated_document_id');

        if ($waiting->isNotEmpty()) {
            $invoice = $locked->firstOrFail(fn (InvoiceDocument $document) => $document->id === (int) $waiting->first());

            throw new MoloniException(Message::get('A receipt of the package on :reference has not been confirmed yet: reconcile it before adopting receipts.', [
                'reference' => $invoice->document_number ?? $invoice->reference,
            ]), FailureType::Validation);
        }
    }

    /**
     * Each locked document owes at least what is allocated to it in the package.
     *
     * @param  Collection<int, InvoiceDocument>  $locked
     * @param  array<int, int>  $targets  Row id => cents.
     */
    private function assertOwed(Collection $locked, array $targets, string $reference): void
    {
        $owed = InvoiceDocument::outstandingCentsForUpdate($locked);

        foreach ($locked as $document) {
            if ($targets[$document->id] > $owed[$document->id]) {
                throw new MoloniException(Message::get('The :amount that :reference settles or credits on :document is more than the :outstanding it still owes in the package.', [
                    'amount' => number_format($targets[$document->id] / 100, 2, '.', ''),
                    'reference' => $reference,
                    'document' => $document->document_number ?? $document->reference,
                    'outstanding' => number_format($owed[$document->id] / 100, 2, '.', ''),
                ]), FailureType::Validation);
            }
        }
    }

    /**
     * A credit note takes its origin's invoiceable; one given must be that one.
     *
     * @param  array{0: string, 1: string}|null  $given
     * @return array{0: string, 1: string}|null
     */
    private function originOwner(InvoiceDocument $origin, ?array $given): ?array
    {
        $owner = $origin->invoiceable_type === null || $origin->invoiceable_id === null
            ? null
            : [$origin->invoiceable_type, (string) $origin->invoiceable_id];

        if ($given !== null && $given !== $owner) {
            throw new InvalidArgumentException(Message::get('A credit note belongs to the invoiceable of the document it credits.'));
        }

        return $owner;
    }

    /**
     * The credited lines as positions among the origin's recorded lines: each credit note line's
     * related_id is the origin line's document_product_id. The origin's recorded lines must be the
     * lines Moloni stored, in the same order (the package sends them in order and Moloni keeps it);
     * null when anything does not match.
     *
     * @param  array<array-key, mixed>  $credited
     * @return list<array{index: int, quantity: float}>|null
     */
    private function creditLines(array $credited, mixed $originProducts, InvoiceDocument $origin): ?array
    {
        $recorded = $origin->payload['invoice']['lines'] ?? null;

        if ($credited === [] || ! is_array($originProducts) || ! is_array($recorded) || count($recorded) !== count($originProducts)) {
            return null;
        }

        $recorded = array_values($recorded);
        $positions = [];

        foreach (array_values($originProducts) as $index => $product) {
            if (! is_array($product) || ! is_numeric($product['document_product_id'] ?? null)
                || ! is_array($recorded[$index]) || ($recorded[$index]['name'] ?? null) !== ($product['name'] ?? null)) {
                return null;
            }

            $positions[(int) $product['document_product_id']] = $index;
        }

        $lines = [];

        foreach ($credited as $product) {
            $relatedId = is_array($product) ? ($product['related_id'] ?? null) : null;
            $quantity = is_array($product) ? ($product['qty'] ?? null) : null;

            if (! is_numeric($relatedId) || ! isset($positions[(int) $relatedId]) || ! is_numeric($quantity) || (float) $quantity <= 0) {
                return null;
            }

            $lines[] = ['index' => $positions[(int) $relatedId], 'quantity' => (float) $quantity];
        }

        return $lines;
    }

    /**
     * The request an invoice or invoice-receipt would have been issued from, rebuilt from what
     * Moloni stored, or why it cannot be: only what the package itself issues is representable (in
     * euros, without discounts or deductions, each line with one non-cumulative tax, or none with an
     * exemption), and the rebuilt total must be Moloni's. Lines keep Moloni's order, names, prices
     * and quantities as stored, so a credit note's line check later matches them.
     *
     * @param  array<string, mixed>  $row
     */
    private function invoiceOf(array $row): InvoiceData|string
    {
        if (is_numeric($row['exchange_currency_id'] ?? null) && (int) $row['exchange_currency_id'] > 0) {
            return 'issued with a currency exchange';
        }

        foreach (self::DOCUMENT_ADJUSTMENTS as $field) {
            if (! self::isZero($row[$field] ?? null)) {
                return "has a {$field}";
            }
        }

        $products = $row['products'] ?? null;

        if (! is_array($products) || $products === []) {
            return 'has no readable lines';
        }

        $lines = [];

        foreach (array_values($products) as $index => $product) {
            $line = is_array($product) ? $this->lineOf($product) : 'unreadable';

            if (is_string($line)) {
                return "line {$index}: {$line}";
            }

            $lines[] = $line;
        }

        $invoice = new InvoiceData($this->customerOf($row), $lines);

        if ($invoice->totalCents() !== MoloniClient::cents($row['net_value'] ?? null)) {
            return 'its lines do not add up to its total';
        }

        return $invoice;
    }

    /**
     * @param  array<array-key, mixed>  $product  A line of documents/getOne's products.
     */
    private function lineOf(array $product): InvoiceLine|string
    {
        if (! self::isZero($product['discount'] ?? null)) {
            return 'has a discount';
        }

        $taxes = $product['taxes'] ?? [];
        $exemption = is_string($product['exemption_reason'] ?? null) && trim($product['exemption_reason']) !== '' ? $product['exemption_reason'] : null;

        if (! is_array($taxes)) {
            return 'unreadable taxes';
        }

        $taxes = array_values($taxes);

        if ($taxes === []) {
            if ($exemption === null) {
                return 'no tax and no exemption';
            }

            $rate = 0.0;
        } elseif (count($taxes) === 1 && is_array($taxes[0]) && is_numeric($taxes[0]['value'] ?? null) && self::isZero($taxes[0]['cumulative'] ?? null)) {
            // A line tax's value is its rate (sandbox).
            $rate = (float) $taxes[0]['value'];
        } else {
            return 'more than one tax, or a cumulative one';
        }

        if (! is_string($product['name'] ?? null) || ! is_numeric($product['qty'] ?? null) || ! is_numeric($product['price'] ?? null) || ! is_numeric($product['product_id'] ?? null)) {
            return 'unreadable';
        }

        try {
            return new InvoiceLine(
                $product['name'],
                (float) $product['qty'],
                (string) self::decimal($product['price'])->strippedOfTrailingZeros(),
                $rate,
                InvoiceLine::isZeroRate($rate) ? $exemption : null,
                productId: (int) $product['product_id'],
                summary: is_string($product['summary'] ?? null) ? $product['summary'] : '',
            );
        } catch (InvalidArgumentException) {
            return 'not a line the package can issue';
        }
    }

    /**
     * The customer as Moloni printed it on the document.
     *
     * @param  array<string, mixed>  $row
     */
    private function customerOf(array $row): CustomerData
    {
        $text = fn (string $field): ?string => is_scalar($row[$field] ?? null) && trim((string) $row[$field]) !== '' ? (string) $row[$field] : null;

        return new CustomerData(
            key: $text('entity_number') ?? (string) ($text('customer_id') ?? ''),
            vat: $text('entity_vat'),
            name: $text('entity_name'),
            email: null,
            address: $text('entity_address'),
            postalCode: $text('entity_zip_code'),
            city: $text('entity_city'),
        );
    }

    /**
     * The ids of the documents acting on this one in Moloni (receipts, credit notes, conversions).
     * One shown as not closed (a draft, or cancelled) is left out: it can never be adopted, and it
     * would stop credit notes on this one for good. One whose status cannot be read is kept.
     *
     * @param  array<string, mixed>  $row
     * @return list<int>
     */
    private static function reverseIds(array $row): array
    {
        $entries = $row['reverse_associated_documents'] ?? null;

        if (! is_array($entries)) {
            return [];
        }

        return array_values(array_map(fn (mixed $entry) => (int) $entry['document_id'], array_filter(
            $entries,
            fn (mixed $entry) => is_array($entry) && is_numeric($entry['document_id'] ?? null)
                && ! (is_numeric($entry['reverse_associated_document']['status'] ?? null) && (int) $entry['reverse_associated_document']['status'] !== 1),
        )));
    }

    /**
     * A Moloni date ("2026-11-12T00:00:00+0000") as that day in Portugal's calendar: only the date
     * part is read, never converted between timezones.
     */
    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), Moloni::TIMEZONE) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Absent counts as zero; anything else not numeric does not.
     */
    private static function isZero(mixed $value): bool
    {
        return $value === null || (is_numeric($value) && self::decimal($value)->isZero());
    }

    private static function decimal(int|float|string $value): BigDecimal
    {
        return BigDecimal::of(is_float($value) ? var_export($value, true) : (string) $value);
    }

    private static function unreadable(int $documentId, string $field): MoloniException
    {
        return new MoloniException(Message::get('Moloni returned the document :id without a readable :field.', ['id' => $documentId, 'field' => $field]), FailureType::Validation);
    }
}
