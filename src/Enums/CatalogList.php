<?php

namespace Noop\Moloni\Enums;

/**
 * The lists a platform offers to choose the settings from.
 */
enum CatalogList: string
{
    case Companies = 'companies';
    case DocumentSets = 'documentSets';
    case PaymentMethods = 'paymentMethods';
    case MaturityDates = 'maturityDates';
    case Taxes = 'taxes';
    case TaxExemptions = 'taxExemptions';
    case MeasurementUnits = 'measurementUnits';
    case ProductCategories = 'productCategories';

    /**
     * Whether the list is read for the configured company, so not before there is one.
     */
    public function needsCompany(): bool
    {
        return ! in_array($this, [self::Companies, self::TaxExemptions], true);
    }
}
