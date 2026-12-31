<?php

namespace Noop\Moloni\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\CreditedLines;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\Moloni;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Vat;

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

    /** Tries of a transaction the package owns, when it deadlocks. */
    private const DEADLOCK_ATTEMPTS = 3;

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
     * Adopts a document of the configured company, as the platform shows it (for a credit note,
     * with the lines it credits on its origin).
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
        $remote = app(Platform::class)->adoptable($type, $documentId, $companyId);
        $invoice = $remote->invoice;
        $dueAt = $type === DocumentType::Invoice ? $remote->dueAt : null;
        $payload = $invoice instanceof InvoiceData ? ['invoice' => $invoice->toArray()] : [];

        if ($dueAt !== null && $dueAt->greaterThanOrEqualTo($remote->issuedAt)) {
            // What a reissue keeps when it is not given a term.
            $payload['due_in_days'] = (int) $remote->issuedAt->diffInDays($dueAt);
        }

        $payload['adopted'] = [
            'source' => self::SOURCE_MOLONI,
            'creditable' => $invoice instanceof InvoiceData,
            ...(is_string($invoice) ? ['reason' => $invoice] : []),
            // Snapshots, for the host's import report (see InvoiceDocument::adoptionGapCents()).
            'reconciled_cents' => $remote->reconciledCents,
            'reverse_document_ids' => $remote->dependantIds,
        ];

        $attributes = [
            'type' => $type,
            'platform' => $platform,
            'company_id' => $companyId,
            'document_set_id' => $remote->documentSetId,
            'reference' => $remote->reference,
            'expected_total_cents' => $remote->totalCents,
            'customer_id' => $remote->customerId,
            'customer_number' => $remote->customerNumber,
            'customer_vat' => Vat::isFinalConsumer($remote->customerVat) ? null : $remote->customerVat,
            'document_id' => $documentId,
            'document_number' => $remote->number,
            'issued_at' => $remote->issuedAt,
            'due_at' => $dueAt,
            'payload' => $payload,
        ];

        return $this->record($attributes, $this->localTargets($platform, $companyId, $remote->settles, $remote->reference), $owner, self::SOURCE_MOLONI, $remote->credited);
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
        ], $targets, $owner, self::SOURCE_KNOWN, null);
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
     * @param  CreditedLines|null  $credited  What a credit note credits; null when unknown.
     */
    private function record(array $attributes, array $targets, ?array $owner, string $source, ?CreditedLines $credited): InvoiceDocument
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

        return $connection->transaction(function () use ($connection, $attributes, $targets, $owner, $source, $credited, $type, $platform, $companyId, $documentId, $reference, $totalCents) {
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
                $lines = $this->creditLines($credited, $origin);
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
     * The credited lines, when the origin's recorded lines are the lines Moloni stored, in the same
     * order (the package sends them in order and Moloni keeps it); null when anything does not match.
     *
     * @return list<array{index: int, quantity: float}>|null
     */
    private function creditLines(?CreditedLines $credited, InvoiceDocument $origin): ?array
    {
        $recorded = $origin->payload['invoice']['lines'] ?? null;

        if ($credited === null || ! is_array($recorded) || count($recorded) !== count($credited->originNames)) {
            return null;
        }

        foreach (array_values($recorded) as $index => $line) {
            if (! is_array($line) || ($line['name'] ?? null) !== $credited->originNames[$index]) {
                return null;
            }
        }

        return $credited->lines;
    }
}
