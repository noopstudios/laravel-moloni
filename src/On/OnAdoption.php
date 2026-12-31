<?php

namespace Noop\Moloni\On;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Noop\Moloni\Data\AdoptableDocument;
use Noop\Moloni\Data\CreditedLines;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Moloni;
use Noop\Moloni\On\Data\Document;
use Noop\Moloni\On\Data\DocumentLine;
use Noop\Moloni\On\Data\DocumentRelation;
use Noop\Moloni\Support\Message;

/**
 * Reads a document of Moloni ON to adopt it, refusing what cannot be adopted. A document of
 * another company, or read as another type, is one Moloni ON does not have.
 */
class OnAdoption
{
    public function __construct(private readonly OnClient $client) {}

    public function read(DocumentType $type, int $documentId): AdoptableDocument
    {
        $document = $this->client->document($type, $documentId);
        $header = $document->header;

        if (! $header->isClosed || $header->isNullified) {
            throw new MoloniException(Message::get('The Moloni document :id is a draft or cancelled, so it cannot be adopted.', ['id' => $documentId]), FailureType::Validation);
        }

        $settles = $this->settles($document, $type);
        $issuedAt = $header->date === null ? null : CarbonImmutable::make($header->date);

        return new AdoptableDocument(
            documentSetId: $header->documentSetId,
            reference: trim((string) $header->reference) !== '' ? (string) $header->reference : $header->label() ?? throw self::unreadable($documentId, 'number'),
            number: $header->label(),
            // Moloni ON holds an instant: its day in Portugal is what classic would hold.
            issuedAt: $issuedAt?->setTimezone(Moloni::TIMEZONE)->startOfDay() ?? throw self::unreadable($documentId, 'date'),
            dueAt: $document->dueDate === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', substr($document->dueDate, 0, 10), Moloni::TIMEZONE),
            totalCents: $header->totalCents,
            customerId: $header->customerId,
            customerNumber: $header->customerNumber,
            customerVat: $header->vat,
            reconciledCents: $header->settledCents,
            // A draft or nullified one can never be adopted, and would stop credit notes on this one for good.
            dependantIds: array_values(array_map(
                fn (DocumentRelation $relation) => $relation->documentId,
                array_filter($document->dependants, fn (DocumentRelation $relation) => $relation->isClosed && ! $relation->isNullified),
            )),
            settles: $settles,
            invoice: in_array($type, [DocumentType::Invoice, DocumentType::InvoiceReceipt], true) ? $this->invoiceOf($document) : null,
            credited: $type === DocumentType::CreditNote ? $this->creditedLines($document) : null,
        );
    }

    /**
     * What a receipt or credit note took off the debt of each document: 0 for a credit note on a
     * paid one.
     *
     * @return array<int, int> Moloni id => cents.
     */
    private function settles(Document $document, DocumentType $type): array
    {
        if (! in_array($type, [DocumentType::Receipt, DocumentType::CreditNote], true)) {
            return [];
        }

        $settles = [];

        foreach ($document->origins as $origin) {
            $settles[$origin->documentId] = ($settles[$origin->documentId] ?? 0) + $origin->appliedCents;
        }

        if ($settles === [] || ($type === DocumentType::CreditNote && count($settles) !== 1)) {
            throw new MoloniException(Message::get('The Moloni document :id cannot be adopted: a receipt must settle at least one document and a credit note credit exactly one.', ['id' => $document->header->id]), FailureType::Validation);
        }

        return $settles;
    }

    /**
     * The credited lines as positions among the origin's lines; null when anything does not match.
     */
    private function creditedLines(Document $credit): ?CreditedLines
    {
        $relation = $credit->origins[0];

        if ($relation->type === null) {
            return null;
        }

        $origin = $this->client->document($relation->type, $relation->documentId);
        $positions = array_flip(array_map(fn (DocumentLine $line) => $line->id, $origin->lines));
        $lines = [];

        foreach ($credit->lines as $line) {
            if ($line->originDocumentId !== $relation->documentId || ! isset($positions[$line->originLineId]) || $line->quantity <= 0) {
                return null;
            }

            $lines[] = ['index' => $positions[$line->originLineId], 'quantity' => $line->quantity];
        }

        return $lines === [] ? null : new CreditedLines(array_map(fn (DocumentLine $line) => $line->name, $origin->lines), $lines);
    }

    /**
     * The request the document would have been issued from, rebuilt from what Moloni stored, or why
     * it cannot be: only what the package itself issues is representable, and the rebuilt total
     * must be Moloni's.
     */
    private function invoiceOf(Document $document): InvoiceData|string
    {
        if ($document->header->calculationsMode !== OnAmounts::CALCULATIONS_MODE) {
            return 'rounded in another calculation mode';
        }

        if ($document->adjustments !== []) {
            return 'has a '.$document->adjustments[0];
        }

        if ($document->lines === []) {
            return 'has no readable lines';
        }

        $lines = [];

        foreach ($document->lines as $index => $line) {
            $rebuilt = $this->lineOf($line);

            if (is_string($rebuilt)) {
                return "line {$index}: {$rebuilt}";
            }

            $lines[] = $rebuilt;
        }

        $header = $document->header;
        $invoice = new InvoiceData(new CustomerData(
            key: $header->customerNumber ?? (string) $header->customerId,
            vat: $header->vat,
            name: $document->customer->name,
            email: null,
            address: $document->customer->address,
            postalCode: $document->customer->zipCode,
            city: $document->customer->city,
        ), $lines);

        return $invoice->totalCents() === $header->totalCents ? $invoice : 'its lines do not add up to its total';
    }

    private function lineOf(DocumentLine $line): InvoiceLine|string
    {
        if ($line->discount !== 0.0) {
            return 'has a discount';
        }

        if (count($line->taxes) > 1) {
            return 'more than one tax, or a cumulative one';
        }

        $rate = $line->taxes === [] ? 0.0 : $line->taxes[0]->rate;
        $exemption = trim((string) $line->exemptionReason) === '' ? null : $line->exemptionReason;

        if ($line->taxes === [] && $exemption === null) {
            return 'no tax and no exemption';
        }

        try {
            return new InvoiceLine(
                $line->name,
                $line->quantity,
                (string) BigDecimal::of($line->unitNetPrice)->strippedOfTrailingZeros(),
                $rate,
                InvoiceLine::isZeroRate($rate) ? $exemption : null,
                productId: $line->productId,
                summary: $line->summary,
            );
        } catch (InvalidArgumentException) {
            return 'not a line the package can issue';
        }
    }

    private static function unreadable(int $documentId, string $field): MoloniException
    {
        return new MoloniException(Message::get('Moloni returned the document :id without a readable :field.', ['id' => $documentId, 'field' => $field]), FailureType::Validation);
    }
}
