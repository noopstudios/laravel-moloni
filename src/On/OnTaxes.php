<?php

namespace Noop\Moloni\On;

use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\On\Data\Tax;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;

/**
 * The Moloni ON tax or exemption reason of an invoice line.
 */
class OnTaxes
{
    /** Moloni ON's type of a VAT tax. */
    private const VAT = 1;

    public function __construct(private readonly OnCatalog $catalog, private readonly MoloniSettings $settings) {}

    /**
     * Null for a zero-rate line, whose exemption reason must exist in Moloni. Otherwise the tax
     * configured for the rate, or the only VAT tax of the fiscal zone with it, preferring the
     * default one when there are several.
     */
    public function for(InvoiceLine $line): ?Tax
    {
        // An empty reason is no reason, on taxed and zero-rate lines alike.
        $reason = $line->exemptionReason === '' ? null : $line->exemptionReason;

        if ($line->isZeroRated()) {
            if ($reason === null) {
                throw new MoloniException(Message::get('The zero-rate line ":line" needs an exemption reason.', ['line' => $line->name]), FailureType::Validation);
            }

            if (! $this->catalog->hasExemption($reason)) {
                throw new MoloniException(Message::get('The exemption reason :code does not exist in Moloni.', ['code' => $reason]), FailureType::Validation);
            }

            return null;
        }

        if ($reason !== null) {
            throw new MoloniException(Message::get('The line ":line" is taxed at :rate and cannot carry an exemption reason.', ['line' => $line->name, 'rate' => self::percent($line->taxRate)]), FailureType::Validation);
        }

        return $this->ofRate($line->taxRate);
    }

    private function ofRate(float $rate): Tax
    {
        $taxes = array_filter($this->catalog->taxes(), fn (Tax $tax) => self::sameRate($tax->rate, $rate));

        foreach ($this->settings->tax_overrides as $percentage => $taxId) {
            if (self::sameRate((float) $percentage, $rate)) {
                return array_values(array_filter($taxes, fn (Tax $tax) => $tax->id === $taxId))[0]
                    ?? throw new MoloniException(Message::get('The tax :tax configured for :rate is not a :rate tax in Moloni.', ['tax' => $taxId, 'rate' => self::percent($rate)]), FailureType::Validation);
            }
        }

        $zone = $this->settings->fiscal_zone;
        $candidates = array_filter($taxes, fn (Tax $tax) => $tax->type === self::VAT && $tax->fiscalZone === strtoupper($zone));

        if ($candidates === []) {
            throw new MoloniException(Message::get('Moloni has no :rate VAT tax in the fiscal zone :zone.', ['rate' => self::percent($rate), 'zone' => $zone]), FailureType::Validation);
        }

        $chosen = array_values(count($candidates) > 1 ? array_filter($candidates, fn (Tax $tax) => $tax->isDefault) : $candidates);

        if (count($chosen) !== 1) {
            throw new MoloniException(Message::get('Moloni has more than one :rate VAT tax in the fiscal zone :zone; choose one in the settings.', ['rate' => self::percent($rate), 'zone' => $zone]), FailureType::Validation);
        }

        return $chosen[0];
    }

    private static function sameRate(float $a, float $b): bool
    {
        return abs($a - $b) < InvoiceLine::RATE_TOLERANCE;
    }

    private static function percent(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 3, '.', ''), '0'), '.').'%';
    }
}
