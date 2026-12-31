<?php

namespace Noop\Moloni\On\Data;

use InvalidArgumentException;

/**
 * A service to create in Moloni ON.
 */
final readonly class ProductInput
{
    /**
     * @param  string  $unitNetPrice  Price without VAT, with at most 5 decimals.
     * @param  int|null  $taxId  Its default tax; null for an exempt product.
     * @param  string|null  $exemptionReason  Required without a tax.
     */
    public function __construct(
        public string $reference,
        public string $name,
        public string $unitNetPrice,
        public int $measurementUnitId,
        public int $categoryId,
        public ?int $taxId = null,
        public ?string $exemptionReason = null,
    ) {
        if (preg_match('/\A\d+(\.\d{1,5})?\z/', $unitNetPrice) !== 1) {
            throw new InvalidArgumentException("The price of \"{$reference}\" must be a non-negative number with at most 5 decimals.");
        }

        if (($taxId === null) === (trim((string) $exemptionReason) === '')) {
            throw new InvalidArgumentException("The product \"{$reference}\" needs either a tax or an exemption reason.");
        }
    }
}
