<?php

namespace Noop\Moloni\Data;

use Carbon\CarbonImmutable;

/**
 * A closed document of the platform, with everything adopting it needs, already validated.
 */
final readonly class AdoptableDocument
{
    /**
     * @param  string  $reference  Its our_reference, or its number when it has none.
     * @param  string|null  $number  "{series}/{number}", e.g. "GR/8".
     * @param  CarbonImmutable  $issuedAt  Its date, at midnight in Portugal's calendar.
     * @param  int  $totalCents  Its total with VAT.
     * @param  int|null  $reconciledCents  What the platform shows settled on it.
     * @param  list<int>  $dependantIds  The documents acting on it (receipts, credit notes, conversions), without drafts and cancelled ones.
     * @param  array<int, int>  $settles  What a receipt settles or a credit note takes off its origin's debt: document id => cents. Empty for other types.
     * @param  InvoiceData|string|null  $invoice  The request it would have been issued from, or why it cannot be rebuilt exactly; null for receipts and credit notes.
     * @param  CreditedLines|null  $credited  The lines a credit note credits; null for other types, or when they cannot be matched to its origin's.
     */
    public function __construct(
        public ?int $documentSetId,
        public string $reference,
        public ?string $number,
        public CarbonImmutable $issuedAt,
        public ?CarbonImmutable $dueAt,
        public int $totalCents,
        public ?int $customerId,
        public ?string $customerNumber,
        public ?string $customerVat,
        public ?int $reconciledCents,
        public array $dependantIds,
        public array $settles,
        public InvoiceData|string|null $invoice,
        public ?CreditedLines $credited,
    ) {}
}
