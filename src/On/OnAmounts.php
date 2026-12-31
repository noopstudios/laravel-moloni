<?php

namespace Noop\Moloni\On;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What Moloni ON charges for a line or a document in its calculation mode 1, in cents.
 *
 * ON rounds each line's base and each line's total with tax, half up; the tax is the difference.
 * Moloni classic rounds the base and the tax instead, so the two can differ by a cent per line.
 */
final readonly class OnAmounts
{
    /** The documentCalculationsMode these amounts are for; the company's default may be another. */
    public const CALCULATIONS_MODE = 1;

    public function __construct(public int $netCents, public int $taxCents) {}

    /**
     * @param  string  $unitNetPrice  Unit price without VAT, with at most 5 decimals (what ON stores).
     * @param  float  $taxRate  VAT percentage, e.g. 23.
     */
    public static function line(float $quantity, string $unitNetPrice, float $taxRate): self
    {
        $base = self::decimal($quantity)->multipliedBy($unitNetPrice);
        $net = self::cents($base);
        $total = self::cents($base->multipliedBy(self::decimal($taxRate)->plus(100))->dividedByExact(100));

        return new self($net, $total - $net);
    }

    /**
     * @param  iterable<self>  $lines
     */
    public static function sum(iterable $lines): self
    {
        $net = $tax = 0;

        foreach ($lines as $line) {
            $net += $line->netCents;
            $tax += $line->taxCents;
        }

        return new self($net, $tax);
    }

    public function totalCents(): int
    {
        return $this->netCents + $this->taxCents;
    }

    private static function cents(BigDecimal $amount): int
    {
        return $amount->toScale(2, RoundingMode::HalfUp)->getUnscaledValue()->toInt();
    }

    /**
     * The float's shortest exact-round-trip form, so 0.1 is 0.1.
     */
    private static function decimal(float $value): BigDecimal
    {
        return BigDecimal::of(var_export($value, true));
    }
}
