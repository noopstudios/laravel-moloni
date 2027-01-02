<?php

namespace Noop\Moloni\Classic;

use Closure;
use Illuminate\Support\Collection;
use Noop\Moloni\Catalog\MoloniCatalog;
use Noop\Moloni\Enums\CatalogList;

/**
 * The lists of classic Moloni as options for the settings.
 */
class CatalogOptions
{
    public function __construct(private readonly MoloniCatalog $catalog) {}

    /**
     * @return array<int|string, string>
     */
    public function for(CatalogList $list): array
    {
        $label = fn (string ...$fields): Closure => fn (array $row): string => implode(' — ', array_filter(
            array_map(fn (string $field) => is_scalar($row[$field] ?? null) ? (string) $row[$field] : '', $fields),
            fn (string $part) => $part !== '',
        ));

        return match ($list) {
            CatalogList::Companies => self::toOptions($this->catalog->companies(), 'company_id', $label('name')),
            CatalogList::DocumentSets => self::toOptions($this->catalog->documentSets(), 'document_set_id', $label('name')),
            CatalogList::PaymentMethods => self::toOptions($this->catalog->paymentMethods(), 'payment_method_id', $label('name')),
            CatalogList::MaturityDates => self::toOptions($this->catalog->maturityDates(), 'maturity_date_id', $label('name')),
            CatalogList::Taxes => self::toOptions($this->catalog->taxes(), 'tax_id', fn (array $row): string => $label('name', 'fiscal_zone')($row).(is_numeric($row['value'] ?? null) ? " ({$row['value']}%)" : '')),
            CatalogList::TaxExemptions => self::toOptions($this->catalog->taxExemptions(), null, $label('code', 'name')),
            CatalogList::MeasurementUnits => self::toOptions($this->catalog->measurementUnits(), 'unit_id', $label('name')),
            CatalogList::ProductCategories => self::toOptions($this->catalog->productCategoryTree(), 'category_id', $label('path')),
        };
    }

    /**
     * Rows keyed by their id, or exemptions by the code invoice lines carry (see
     * MoloniCatalog::hasExemption()).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Closure(array<string, mixed>): string  $toLabel
     * @return array<int|string, string>
     */
    private static function toOptions(Collection $rows, ?string $key, Closure $toLabel): array
    {
        $options = [];

        foreach ($rows as $row) {
            $atCode = $row['at_code'] ?? null;
            $value = $key !== null ? ($row[$key] ?? null) : (is_string($atCode) && $atCode !== '' ? $atCode : ($row['code'] ?? null));

            if (is_numeric($value)) {
                $options[(int) $value] = $toLabel($row);
            } elseif (is_string($value) && $value !== '') {
                $options[$value] = $toLabel($row);
            }
        }

        return $options;
    }
}
