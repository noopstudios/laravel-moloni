<?php

namespace Noop\Moloni\On\Data;

/**
 * One Moloni ON document in full.
 */
final readonly class Document
{
    /**
     * @param  list<string>  $adjustments  The discounts, retentions and currency exchange it has, which the package never makes.
     * @param  string|null  $dueDate  As Moloni ON returns it (Y-m-d); null on a receipt and a credit note.
     * @param  int|null  $netCents  Null on a receipt, as $taxCents.
     * @param  list<DocumentLine>  $lines  Empty on a receipt.
     * @param  list<DocumentRelation>  $origins  The documents this one settles, credits or converts.
     * @param  list<DocumentRelation>  $dependants  The documents that settle, credit or convert this one.
     */
    public function __construct(
        public DocumentHeader $header,
        public DocumentCustomer $customer,
        public array $adjustments,
        public ?string $dueDate,
        public ?int $netCents,
        public ?int $taxCents,
        public array $lines,
        public array $origins,
        public array $dependants,
    ) {}

    /** What it took off the debt of the documents it settles, credits or converts. */
    public function appliedCents(): int
    {
        return array_sum(array_map(fn (DocumentRelation $origin) => $origin->appliedCents, $this->origins));
    }
}
