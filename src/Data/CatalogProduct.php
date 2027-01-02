<?php

namespace Noop\Moloni\Data;

/**
 * A product of the Moloni catalogue, as read from Moloni.
 */
final readonly class CatalogProduct
{
    /**
     * @param  string|null  $unitNetPrice  Price without VAT, with at most 5 decimals and no trailing zeros; null when Moloni gives none.
     * @param  float|null  $taxRate  VAT percentage, 0 without tax; null when the product has more than one tax or one that is not a percentage.
     * @param  string|null  $exemptionReason  AT exemption code of a product without tax.
     */
    public function __construct(
        public int $id,
        public string $reference,
        public string $name,
        public ?string $unitNetPrice,
        public ?float $taxRate,
        public ?string $exemptionReason,
        public ?int $categoryId,
    ) {}
}
