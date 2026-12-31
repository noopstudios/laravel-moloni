<?php

namespace Noop\Moloni\Classic;

use Carbon\CarbonImmutable;
use Closure;
use Noop\Moloni\Actions\RequestReceipt;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\MoloniClient;
use Noop\Moloni\Resolvers\CustomerResolver;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Vat;

/**
 * Looks in classic Moloni for a document that may already be there.
 *
 * Blocking candidates: closed documents of the same type with exactly the row's our_reference, in
 * its series, not recorded on another local row (e.g. the document a reissue superseded). A row
 * whose series or id cannot be read blocks as well.
 *
 * - None: absent.
 * - Exactly one, with the row's customer and total (and, for a credit note, crediting exactly the
 *   row's document): found.
 * - Anything else: inconclusive.
 *
 * Receipts carry no our_reference in Moloni, so a receipt is looked for on the invoices it settles:
 * each invoice is read (documents/getOne) and its reverse associations give the closed receipts in
 * the row's series that settle it, less those recorded on another local row. None on any invoice:
 * absent. One receipt on every invoice, with the row's amount on each and the row's total, which
 * itself settles exactly the row's invoices and amounts for the row's customer: found. Anything
 * else (on some invoices only, other amounts, more than one, an entry that cannot be read):
 * inconclusive.
 */
class Reconciler
{
    /** Moloni's document_type_id of a receipt (3 is a credit note). */
    private const RECEIPT_TYPE_ID = 2;

    public function __construct(private readonly MoloniClient $client) {}

    /**
     * @param  Closure(int): bool  $recordedElsewhere  Whether a Moloni id is recorded on another local row.
     */
    public function reconcile(InvoiceDocument $document, Closure $recordedElsewhere): Reconciliation
    {
        if ($document->type === DocumentType::Receipt) {
            return $this->receipt($document, $recordedElsewhere);
        }

        $blocking = array_values(array_filter(
            $this->client->findByReference($document->type, $document->reference),
            fn (array $row) => $this->blocks($document, $row, $recordedElsewhere),
        ));

        if ($blocking === []) {
            return Reconciliation::absent();
        }

        if (count($blocking) === 1 && $this->adoptable($document, $blocking[0])) {
            $row = $blocking[0];

            return Reconciliation::found(
                (int) $row['document_id'],
                MoloniClient::documentNumber($row),
                customerId: is_numeric($row['customer_id'] ?? null) ? (int) $row['customer_id'] : null,
                customerNumber: is_scalar($row['entity_number'] ?? null) ? (string) $row['entity_number'] : null,
            );
        }

        return Reconciliation::inconclusive(Message::get('Moloni already has :count document(s) with the reference :reference in this series that cannot be confirmed as this one; check them in Moloni.', [
            'count' => count($blocking),
            'reference' => $document->reference,
        ]));
    }

    /**
     * @param  Closure(int): bool  $recordedElsewhere
     */
    private function receipt(InvoiceDocument $receipt, Closure $recordedElsewhere): Reconciliation
    {
        $allocations = RequestReceipt::allocationsOf($receipt);
        $found = [];

        foreach ($allocations as $index => $allocation) {
            $found[$index] = $this->unrecordedReceipts($receipt, $this->client->document($allocation['moloni_document_id']), $recordedElsewhere);
        }

        $all = array_merge(...$found);

        if ($all === []) {
            return Reconciliation::absent();
        }

        $ids = array_values(array_unique(array_map(fn (array $candidate) => $candidate['id'], $all), SORT_REGULAR));
        $receiptId = count($ids) === 1 ? $ids[0] : null;

        if ($receiptId !== null && $this->receiptMatches($receipt, $allocations, $found)) {
            $row = $this->client->document($receiptId);

            if ($this->settlesExactly($receipt, $allocations, $row)) {
                return Reconciliation::found($receiptId, MoloniClient::documentNumber($row));
            }
        }

        return Reconciliation::inconclusive(Message::get('Moloni already has receipts on the invoices of :reference that cannot be confirmed as this one; check them in Moloni.', [
            'reference' => $receipt->reference,
        ]));
    }

    /**
     * The closed receipts in the row's series that settle the invoice and are not recorded on
     * another local row, with the value they settle on it and their total. An entry that cannot
     * be read is kept with a null id, so it blocks.
     *
     * @param  array<string, mixed>  $invoice  As documents/getOne returns it.
     * @param  Closure(int): bool  $recordedElsewhere
     * @return list<array{id: int|null, value: int|null, total: int|null}>
     */
    private function unrecordedReceipts(InvoiceDocument $receipt, array $invoice, Closure $recordedElsewhere): array
    {
        $unreadable = ['id' => null, 'value' => null, 'total' => null];
        $reverse = $invoice['reverse_associated_documents'] ?? null;

        if (! is_array($reverse)) {
            return [$unreadable];
        }

        $found = [];

        foreach ($reverse as $entry) {
            $settling = is_array($entry) ? ($entry['reverse_associated_document'] ?? null) : null;

            if (! is_array($entry) || ! is_array($settling)) {
                $found[] = $unreadable;

                continue;
            }

            $type = $settling['document_type_id'] ?? null;
            $status = $settling['status'] ?? null;
            $setId = $settling['document_set_id'] ?? null;

            if ((is_numeric($type) && (int) $type !== self::RECEIPT_TYPE_ID)
                || (is_numeric($status) && (int) $status !== 1)
                || (is_numeric($setId) && (int) $setId !== $receipt->document_set_id)) {
                continue;
            }

            $id = $entry['document_id'] ?? null;
            $settlingId = $settling['document_id'] ?? $id;
            $readable = is_numeric($type) && is_numeric($status) && is_numeric($setId)
                && is_numeric($id) && is_numeric($settlingId) && (int) $id === (int) $settlingId;

            if ($readable && $recordedElsewhere((int) $id)) {
                continue;
            }

            $found[] = [
                'id' => $readable ? (int) $id : null,
                'value' => MoloniClient::cents($entry['value'] ?? null),
                'total' => MoloniClient::cents($settling['net_value'] ?? null),
            ];
        }

        return $found;
    }

    /**
     * Whether the one receipt found settles exactly the row's amount on every invoice, and has
     * the row's total.
     *
     * @param  list<array{invoice_document_id: int, moloni_document_id: int, amount_cents: int}>  $allocations
     * @param  array<int, list<array{id: int|null, value: int|null, total: int|null}>>  $found
     */
    private function receiptMatches(InvoiceDocument $receipt, array $allocations, array $found): bool
    {
        foreach ($allocations as $index => $allocation) {
            $candidates = $found[$index];

            if (count($candidates) !== 1
                || $candidates[0]['value'] !== $allocation['amount_cents']
                || $candidates[0]['total'] !== $receipt->expected_total_cents) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the Moloni receipt settles exactly the row's invoices with the row's amounts (no
     * other invoice) and belongs to the row's customer.
     *
     * @param  list<array{invoice_document_id: int, moloni_document_id: int, amount_cents: int}>  $allocations
     * @param  array<string, mixed>  $row  The receipt, from documents/getOne.
     */
    private function settlesExactly(InvoiceDocument $receipt, array $allocations, array $row): bool
    {
        $associated = $row['associated_documents'] ?? null;

        if (! is_array($associated)
            || ! is_numeric($row['customer_id'] ?? null)
            || (int) $row['customer_id'] !== $receipt->customer_id) {
            return false;
        }

        $settles = [];

        foreach ($associated as $entry) {
            $id = is_array($entry) ? ($entry['associated_id'] ?? null) : null;

            if (! is_numeric($id) || isset($settles[(int) $id])) {
                return false;
            }

            $settles[(int) $id] = MoloniClient::cents($entry['value'] ?? null);
        }

        $expected = [];

        foreach ($allocations as $allocation) {
            $expected[$allocation['moloni_document_id']] = $allocation['amount_cents'];
        }

        ksort($settles);
        ksort($expected);

        return $settles === $expected;
    }

    /**
     * @param  array<string, mixed>  $row  A document of the type with our reference (see MoloniClient::findByReference()).
     * @param  Closure(int): bool  $recordedElsewhere
     */
    private function blocks(InvoiceDocument $document, array $row, Closure $recordedElsewhere): bool
    {
        $setId = $row['document_set_id'] ?? null;
        $documentId = $row['document_id'] ?? null;

        // What cannot be read cannot be ruled out.
        if (! is_numeric($setId) || ! is_numeric($documentId)) {
            return true;
        }

        return (int) $setId === $document->document_set_id
            && ! $recordedElsewhere((int) $documentId);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function adoptable(InvoiceDocument $document, array $row): bool
    {
        return is_numeric($row['document_id'] ?? null)
            && is_numeric($row['document_set_id'] ?? null)
            // Credit notes are looked for among every type: one whose type cannot be read blocks.
            && ($document->type !== DocumentType::CreditNote || is_numeric($row['document_type_id'] ?? null))
            && $this->sameCustomer($document, $row)
            && MoloniClient::cents($row['net_value'] ?? null) === $document->expected_total_cents
            && ($document->type !== DocumentType::CreditNote || $this->creditsOrigin($document, (int) $row['document_id']));
    }

    /**
     * Whether the Moloni credit note credits the row's document and no other. Only the document
     * counts, not the value: a credit note on a paid document is associated with 0.
     */
    private function creditsOrigin(InvoiceDocument $credit, int $documentId): bool
    {
        $associated = $this->client->document($documentId)['associated_documents'] ?? null;
        $originId = is_array($associated) && count($associated) === 1 ? data_get(array_values($associated), '0.associated_id') : null;

        return is_numeric($originId) && (int) $originId === data_get($credit->payload, 'credit.moloni_document_id');
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function sameCustomer(InvoiceDocument $document, array $row): bool
    {
        $vat = Vat::normalize(is_scalar($row['entity_vat'] ?? null) ? (string) $row['entity_vat'] : null);

        if ($document->customer_vat !== null) {
            return $vat === $document->customer_vat;
        }

        // Final consumers share one VAT: their own customer tells them apart, by its id or, before it is
        // known, by the number this one would get.
        if ($document->customer_id !== null) {
            return is_numeric($row['customer_id'] ?? null) && (int) $row['customer_id'] === $document->customer_id;
        }

        $invoice = $document->payload['invoice'] ?? null;
        $number = $row['entity_number'] ?? null;

        if (! is_array($invoice) || ! is_scalar($number) || $vat !== Vat::FINAL_CONSUMER) {
            return false;
        }

        // The day the document has, read without converting it between timezones.
        $date = is_string($row['date'] ?? null) ? substr($row['date'], 0, 10) : '';
        $sentAt = CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d') ? CarbonImmutable::parse($date) : null;

        return (string) $number === CustomerResolver::finalConsumerNumber(InvoiceData::fromArray($invoice)->customer, $sentAt);
    }
}
