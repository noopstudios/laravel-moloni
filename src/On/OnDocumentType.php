<?php

namespace Noop\Moloni\On;

use Noop\Moloni\Enums\DocumentType;

/**
 * How Moloni ON names the package's document types.
 */
final class OnDocumentType
{
    /** The prefix of the type's operations, e.g. "invoice" in invoiceCreate. */
    public static function operation(DocumentType $type): string
    {
        return match ($type) {
            DocumentType::Proforma => 'proFormaInvoice',
            DocumentType::Invoice => 'invoice',
            DocumentType::InvoiceReceipt => 'invoiceReceipt',
            DocumentType::Receipt => 'receipt',
            DocumentType::CreditNote => 'creditNote',
        };
    }

    public static function id(DocumentType $type): int
    {
        return match ($type) {
            DocumentType::Invoice => 1,
            DocumentType::Receipt => 2,
            DocumentType::CreditNote => 3,
            DocumentType::Proforma => 13,
            DocumentType::InvoiceReceipt => 27,
        };
    }

    /** Null for a type the package does not issue. */
    public static function fromId(int $id): ?DocumentType
    {
        foreach (DocumentType::cases() as $type) {
            if (self::id($type) === $id) {
                return $type;
            }
        }

        return null;
    }
}
