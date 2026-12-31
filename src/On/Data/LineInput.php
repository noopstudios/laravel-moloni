<?php

namespace Noop\Moloni\On\Data;

use InvalidArgumentException;
use Noop\Moloni\On\OnAmounts;

/**
 * A line of a document to create in Moloni ON.
 */
final readonly class LineInput
{
    /**
     * @param  float  $quantity  With at most 3 decimals: ON stores no more, but charges for them.
     * @param  string  $unitNetPrice  Unit price without VAT, with at most 5 decimals.
     * @param  float  $taxRate  VAT percentage of $taxId; 0 for an exempt line.
     * @param  int|null  $taxId  Required unless the line is exempt.
     * @param  string|null  $exemptionReason  AT exemption code (e.g. M07), required on an exempt line.
     * @param  int|null  $originDocumentId  The document this line converts or credits, with $originLineId.
     */
    public function __construct(
        public int $productId,
        public string $name,
        public float $quantity,
        public string $unitNetPrice,
        public float $taxRate,
        public ?int $taxId = null,
        public ?string $exemptionReason = null,
        public string $summary = '',
        public ?int $originDocumentId = null,
        public ?int $originLineId = null,
    ) {
        if (! is_finite($quantity) || $quantity <= 0 || round($quantity, 3) !== $quantity) {
            throw new InvalidArgumentException("The quantity of \"{$name}\" must be greater than zero, with at most 3 decimals.");
        }

        if (preg_match('/\A\d+(\.\d{1,5})?\z/', $unitNetPrice) !== 1) {
            throw new InvalidArgumentException("The unit price of \"{$name}\" must be a non-negative number with at most 5 decimals.");
        }

        $isTaxed = is_finite($taxRate) && $taxRate > 0 && $taxId !== null && $exemptionReason === null;
        $isExempt = $taxRate === 0.0 && $taxId === null && trim((string) $exemptionReason) !== '';

        if (! $isTaxed && ! $isExempt) {
            throw new InvalidArgumentException("The line \"{$name}\" needs either a tax with its rate or an exemption reason.");
        }

        if (($originDocumentId === null) !== ($originLineId === null)) {
            throw new InvalidArgumentException("The line \"{$name}\" needs both the document and the line it comes from.");
        }
    }

    public function amounts(): OnAmounts
    {
        return OnAmounts::line($this->quantity, $this->unitNetPrice, $this->taxRate);
    }
}
