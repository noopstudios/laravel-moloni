<?php

namespace Noop\Moloni\On;

use Carbon\CarbonImmutable;
use Closure;
use Noop\Moloni\Actions\RequestReceipt;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\Reconciliation;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\On\Data\DocumentHeader;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Support\Vat;

/**
 * Looks in Moloni ON for a document that may already be there, by its reference, which every type
 * has, receipts too.
 *
 * Blocking candidates: closed documents of the same type with exactly the row's reference, in its
 * series, not nullified nor recorded on another local row. None: absent. Exactly one, with the
 * row's customer and total (and, for a receipt, exactly its invoices and amounts): found. Anything
 * else: inconclusive.
 */
class OnReconciler
{
    public function __construct(private readonly OnClient $client) {}

    /**
     * @param  Closure(int): bool  $recordedElsewhere  Whether a Moloni id is recorded on another local row.
     */
    public function reconcile(InvoiceDocument $document, Closure $recordedElsewhere): Reconciliation
    {
        $candidates = array_values(array_filter(
            $this->client->findByReference($document->reference),
            fn (DocumentHeader $header) => $header->type === $document->type
                // A series that is not known cannot be ruled out.
                && ($header->documentSetId === null || $header->documentSetId === $document->document_set_id)
                && $header->isClosed
                && ! $header->isNullified
                && ! $recordedElsewhere($header->id),
        ));

        if ($candidates === []) {
            return Reconciliation::absent();
        }

        if (count($candidates) === 1 && $this->isSame($document, $candidates[0])) {
            $applied = $document->type === DocumentType::CreditNote
                ? $this->client->document($document->type, $candidates[0]->id)->appliedCents()
                : null;

            return Reconciliation::found($candidates[0]->id, $candidates[0]->label(), $applied);
        }

        return Reconciliation::inconclusive(Message::get('Moloni already has :count document(s) with the reference :reference in this series that cannot be confirmed as this one; check them in Moloni.', [
            'count' => count($candidates),
            'reference' => $document->reference,
        ]));
    }

    private function isSame(InvoiceDocument $document, DocumentHeader $header): bool
    {
        return $header->documentSetId !== null
            && $header->totalCents === $document->expected_total_cents
            && $this->sameCustomer($document, $header)
            && ($document->type !== DocumentType::Receipt || $this->settlesExactly($document, $header->id));
    }

    private function sameCustomer(InvoiceDocument $document, DocumentHeader $header): bool
    {
        if ($document->customer_vat !== null) {
            return Vat::normalize($header->vat) === $document->customer_vat;
        }

        // Final consumers have no VAT number: their own customer tells them apart, by its id or, before
        // it is known, by the number this one would get.
        if ($document->customer_id !== null) {
            return $header->customerId === $document->customer_id;
        }

        $invoice = $document->payload['invoice'] ?? null;

        if (! is_array($invoice) || ! Vat::isFinalConsumer($header->vat)) {
            return false;
        }

        $customer = InvoiceData::fromArray($invoice)->customer;

        // Its number then has the year it was sent in, which may not be the current one.
        if ($customer->createdAt === null && $header->date !== null) {
            $sentAt = CarbonImmutable::parse($header->date)->setTimezone(now()->getTimezone());
            $customer = CustomerData::fromArray(['createdAt' => $sentAt->format(CustomerData::DATE_FORMAT)] + $customer->toArray());
        }

        return $header->customerNumber === OnCustomers::numberOf($customer);
    }

    private function settlesExactly(InvoiceDocument $receipt, int $documentId): bool
    {
        $settles = [];

        foreach ($this->client->document(DocumentType::Receipt, $documentId)->origins as $origin) {
            $settles[$origin->documentId] = ($settles[$origin->documentId] ?? 0) + $origin->valueCents;
        }

        $expected = array_column(RequestReceipt::allocationsOf($receipt), 'amount_cents', 'moloni_document_id');
        ksort($settles);
        ksort($expected);

        return $settles === $expected;
    }
}
