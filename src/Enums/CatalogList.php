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
}
