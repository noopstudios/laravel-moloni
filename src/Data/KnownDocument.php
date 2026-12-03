<?php

namespace Noop\Moloni\Data;

use Carbon\CarbonInterface;
use InvalidArgumentException;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Support\Message;

/**
 * A document that exists in Moloni, as the application knows it, for Moloni::adoptKnown(): where
 * the package cannot read it (e.g. a development copy of production data, whose company is not
 * the configured one). Nothing of it is checked against Moloni.
 */
final readonly class KnownDocument
{
    /**
     * A receipt: the invoices it settles and how much of each. A credit note: the one document it
     * credits and the value Moloni associated (0 is valid). None for invoices and invoice-receipts.
     *
     * @var list<array{0: InvoiceDocument, 1: int}>
     */
    public array $allocations;

    /**
     * @param  int  $documentId  Its Moloni id.
     * @param  int  $companyId  The Moloni company it belongs to; never defaulted to the configured one.
     * @param  string  $reference  Its our_reference, or its number when it has none.
     * @param  string|null  $documentNumber  "{series}/{number}", e.g. "FT/12".
     * @param  int  $totalCents  Its total with VAT.
     * @param  CarbonInterface  $issuedOn  Its date (only the date is kept).
     * @param  array<array-key, mixed>  $allocations  list<array{0: InvoiceDocument, 1: int}>; see $allocations.
     */
    public function __construct(
        public DocumentType $type,
        public int $documentId,
        public int $companyId,
        public string $reference,
        public ?string $documentNumber,
        public int $totalCents,
        public ?string $customerVat,
        public CarbonInterface $issuedOn,
        array $allocations = [],
    ) {
        if ($type === DocumentType::Proforma) {
            throw new InvalidArgumentException(Message::get('Only invoices, invoice-receipts, receipts and credit notes can be adopted.'));
        }

        if ($documentId <= 0 || $companyId <= 0) {
            throw new InvalidArgumentException(Message::get('A known document needs its Moloni id and company.'));
        }

        if (trim($reference) === '') {
            throw new InvalidArgumentException(Message::get('A known document needs a reference.'));
        }

        if ($totalCents < 0) {
            throw new InvalidArgumentException(Message::get('The total of a known document cannot be negative.'));
        }

        $expected = match ($type) {
            DocumentType::Receipt => count($allocations) >= 1,
            DocumentType::CreditNote => count($allocations) === 1,
            default => $allocations === [],
        };

        if (! $expected || ! array_is_list($allocations)) {
            throw new InvalidArgumentException(Message::get('A known receipt settles at least one invoice, a known credit note credits exactly one document, and other documents settle nothing.'));
        }

        $valid = [];

        foreach ($allocations as $allocation) {
            if (! is_array($allocation)
                || array_keys($allocation) !== [0, 1]
                || ! $allocation[0] instanceof InvoiceDocument
                || ! $allocation[0]->exists
                || ! is_int($allocation[1])
                || $allocation[1] < ($type === DocumentType::Receipt ? 1 : 0)) {
                throw new InvalidArgumentException(Message::get('Each allocation of a known document must be a saved document and an amount in cents.'));
            }

            $valid[] = [$allocation[0], $allocation[1]];
        }

        $this->allocations = $valid;
    }
}
