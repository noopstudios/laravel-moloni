<?php

namespace Noop\Moloni\Classic;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Noop\Moloni\Data\AdoptableDocument;
use Noop\Moloni\Data\CreditedLines;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Moloni;
use Noop\Moloni\MoloniClient;
use Noop\Moloni\Support\Message;
use Throwable;

/**
 * Reads a document of classic Moloni to adopt it, refusing what cannot be adopted.
 */
class AdoptionReader
{
    /** Document amounts a rebuilt request cannot carry: any of them non-zero leaves it unrebuilt. */
    private const DOCUMENT_ADJUSTMENTS = ['financial_discount', 'financial_discount_value', 'comercial_discount_value', 'deduction_value'];

    public function __construct(private readonly MoloniClient $client) {}

    /**
     * Read with documents/getOne; for a credit note its origin too, to match the credited lines.
     */
    public function read(DocumentType $type, int $documentId, int $companyId): AdoptableDocument
    {
        $row = $this->client->document($documentId);
        $this->assertRow($row, $type, $documentId, $companyId);
        $amounts = $this->associations($row, $type, $documentId);
        $originProducts = $type === DocumentType::CreditNote ? ($this->client->document((int) array_key_first($amounts))['products'] ?? null) : null;

        $issuedAt = self::date($row['date'] ?? null) ?? throw self::unreadable($documentId, 'date');
        $reference = is_string($row['our_reference'] ?? null) && trim($row['our_reference']) !== ''
            ? $row['our_reference']
            // Receipts never have one.
            : MoloniClient::documentNumber($row) ?? throw self::unreadable($documentId, 'number');

        return new AdoptableDocument(
            documentSetId: is_numeric($row['document_set_id'] ?? null) ? (int) $row['document_set_id'] : null,
            reference: $reference,
            number: MoloniClient::documentNumber($row),
            issuedAt: $issuedAt,
            dueAt: self::date($row['expiration_date'] ?? null),
            totalCents: MoloniClient::cents($row['net_value'] ?? null) ?? throw self::unreadable($documentId, 'net_value'),
            customerId: is_numeric($row['customer_id'] ?? null) ? (int) $row['customer_id'] : null,
            customerNumber: is_scalar($row['entity_number'] ?? null) && (string) $row['entity_number'] !== '' ? (string) $row['entity_number'] : null,
            customerVat: is_scalar($row['entity_vat'] ?? null) ? (string) $row['entity_vat'] : null,
            reconciledCents: MoloniClient::cents($row['reconciled_value'] ?? null),
            dependantIds: self::reverseIds($row),
            settles: $amounts,
            invoice: in_array($type, [DocumentType::Invoice, DocumentType::InvoiceReceipt], true) ? $this->invoiceOf($row) : null,
            credited: $type === DocumentType::CreditNote ? $this->creditedLines($row['products'] ?? null, $originProducts) : null,
        );
    }

    /**
     * Checks the document Moloni returned: of the requested type, closed (drafts and cancelled
     * documents are refused) and in the configured company.
     *
     * @param  array<string, mixed>  $row
     */
    private function assertRow(array $row, DocumentType $type, int $documentId, int $companyId): void
    {
        // Moloni's document_type_id of each type (sandbox).
        $typeId = match ($type) {
            DocumentType::Invoice => 1,
            DocumentType::InvoiceReceipt => 27,
            DocumentType::Receipt => 2,
            DocumentType::CreditNote => MoloniClient::CREDIT_NOTE_TYPE_ID,
            DocumentType::Proforma => null,
        };

        if (! is_numeric($row['document_type_id'] ?? null) || (int) $row['document_type_id'] !== $typeId) {
            throw new MoloniException(Message::get('The Moloni document :id is not of the type :type.', ['id' => $documentId, 'type' => $type->getLabel()]), FailureType::Validation);
        }

        if (! is_numeric($row['status'] ?? null) || (int) $row['status'] !== 1) {
            throw new MoloniException(Message::get('The Moloni document :id is a draft or cancelled, so it cannot be adopted.', ['id' => $documentId]), FailureType::Validation);
        }

        if (is_numeric($row['company_id'] ?? null) && (int) $row['company_id'] !== $companyId) {
            throw new MoloniException(Message::get('The Moloni document :id belongs to another Moloni company.', ['id' => $documentId]), FailureType::Validation);
        }
    }

    /**
     * What a receipt settles or a credit note credits, by Moloni id: a receipt at least one
     * document, a credit note exactly one.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, int> Moloni id => cents.
     */
    private function associations(array $row, DocumentType $type, int $documentId): array
    {
        if (! in_array($type, [DocumentType::Receipt, DocumentType::CreditNote], true)) {
            return [];
        }

        $entries = $row['associated_documents'] ?? null;

        if (! is_array($entries) || $entries === [] || ($type === DocumentType::CreditNote && count($entries) !== 1)) {
            throw new MoloniException(Message::get('The Moloni document :id cannot be adopted: a receipt must settle at least one document and a credit note credit exactly one.', ['id' => $documentId]), FailureType::Validation);
        }

        $amounts = [];

        foreach ($entries as $entry) {
            $associatedId = is_array($entry) ? ($entry['associated_id'] ?? null) : null;
            $cents = is_array($entry) ? MoloniClient::cents($entry['value'] ?? null) : null;

            if (! is_numeric($associatedId) || $cents === null || $cents < 0) {
                throw self::unreadable($documentId, 'associated_documents');
            }

            $amounts[(int) $associatedId] = ($amounts[(int) $associatedId] ?? 0) + $cents;
        }

        return $amounts;
    }

    /**
     * The credited lines as positions among the origin's lines: each credit note line's
     * related_id is the origin line's document_product_id. Null when anything does not match.
     *
     * @param  mixed  $credited  The credit note's products.
     * @param  mixed  $originProducts  The origin's products.
     */
    private function creditedLines(mixed $credited, mixed $originProducts): ?CreditedLines
    {
        if (! is_array($credited) || $credited === [] || ! is_array($originProducts)) {
            return null;
        }

        $positions = [];
        $names = [];

        foreach (array_values($originProducts) as $index => $product) {
            if (! is_array($product) || ! is_numeric($product['document_product_id'] ?? null) || ! is_string($product['name'] ?? null)) {
                return null;
            }

            $positions[(int) $product['document_product_id']] = $index;
            $names[] = $product['name'];
        }

        $lines = [];

        foreach ($credited as $product) {
            $relatedId = is_array($product) ? ($product['related_id'] ?? null) : null;
            $quantity = is_array($product) ? ($product['qty'] ?? null) : null;

            if (! is_numeric($relatedId) || ! isset($positions[(int) $relatedId]) || ! is_numeric($quantity) || (float) $quantity <= 0) {
                return null;
            }

            $lines[] = ['index' => $positions[(int) $relatedId], 'quantity' => (float) $quantity];
        }

        return new CreditedLines($names, $lines);
    }

    /**
     * The request an invoice or invoice-receipt would have been issued from, rebuilt from what
     * Moloni stored, or why it cannot be: only what the package itself issues is representable (in
     * euros, without discounts or deductions, each line with one non-cumulative tax, or none with an
     * exemption), and the rebuilt total must be Moloni's. Lines keep Moloni's order, names, prices
     * and quantities as stored, so a credit note's line check later matches them.
     *
     * @param  array<string, mixed>  $row
     */
    private function invoiceOf(array $row): InvoiceData|string
    {
        if (is_numeric($row['exchange_currency_id'] ?? null) && (int) $row['exchange_currency_id'] > 0) {
            return 'issued with a currency exchange';
        }

        foreach (self::DOCUMENT_ADJUSTMENTS as $field) {
            if (! self::isZero($row[$field] ?? null)) {
                return "has a {$field}";
            }
        }

        $products = $row['products'] ?? null;

        if (! is_array($products) || $products === []) {
            return 'has no readable lines';
        }

        $lines = [];

        foreach (array_values($products) as $index => $product) {
            $line = is_array($product) ? $this->lineOf($product) : 'unreadable';

            if (is_string($line)) {
                return "line {$index}: {$line}";
            }

            $lines[] = $line;
        }

        $invoice = new InvoiceData($this->customerOf($row), $lines);

        if ($invoice->totalCents() !== MoloniClient::cents($row['net_value'] ?? null)) {
            return 'its lines do not add up to its total';
        }

        return $invoice;
    }

    /**
     * @param  array<array-key, mixed>  $product  A line of documents/getOne's products.
     */
    private function lineOf(array $product): InvoiceLine|string
    {
        if (! self::isZero($product['discount'] ?? null)) {
            return 'has a discount';
        }

        $taxes = $product['taxes'] ?? [];
        $exemption = is_string($product['exemption_reason'] ?? null) && trim($product['exemption_reason']) !== '' ? $product['exemption_reason'] : null;

        if (! is_array($taxes)) {
            return 'unreadable taxes';
        }

        $taxes = array_values($taxes);

        if ($taxes === []) {
            if ($exemption === null) {
                return 'no tax and no exemption';
            }

            $rate = 0.0;
        } elseif (count($taxes) === 1 && is_array($taxes[0]) && is_numeric($taxes[0]['value'] ?? null) && self::isZero($taxes[0]['cumulative'] ?? null)) {
            // A line tax's value is its rate (sandbox).
            $rate = (float) $taxes[0]['value'];
        } else {
            return 'more than one tax, or a cumulative one';
        }

        if (! is_string($product['name'] ?? null) || ! is_numeric($product['qty'] ?? null) || ! is_numeric($product['price'] ?? null) || ! is_numeric($product['product_id'] ?? null)) {
            return 'unreadable';
        }

        try {
            return new InvoiceLine(
                $product['name'],
                (float) $product['qty'],
                (string) self::decimal($product['price'])->strippedOfTrailingZeros(),
                $rate,
                InvoiceLine::isZeroRate($rate) ? $exemption : null,
                productId: (int) $product['product_id'],
                summary: is_string($product['summary'] ?? null) ? $product['summary'] : '',
            );
        } catch (InvalidArgumentException) {
            return 'not a line the package can issue';
        }
    }

    /**
     * The customer as Moloni printed it on the document.
     *
     * @param  array<string, mixed>  $row
     */
    private function customerOf(array $row): CustomerData
    {
        $text = fn (string $field): ?string => is_scalar($row[$field] ?? null) && trim((string) $row[$field]) !== '' ? (string) $row[$field] : null;

        return new CustomerData(
            key: $text('entity_number') ?? (string) ($text('customer_id') ?? ''),
            vat: $text('entity_vat'),
            name: $text('entity_name'),
            email: null,
            address: $text('entity_address'),
            postalCode: $text('entity_zip_code'),
            city: $text('entity_city'),
        );
    }

    /**
     * The ids of the documents acting on this one in Moloni (receipts, credit notes, conversions).
     * One shown as not closed (a draft, or cancelled) is left out: it can never be adopted, and it
     * would stop credit notes on this one for good. One whose status cannot be read is kept.
     *
     * @param  array<string, mixed>  $row
     * @return list<int>
     */
    private static function reverseIds(array $row): array
    {
        $entries = $row['reverse_associated_documents'] ?? null;

        if (! is_array($entries)) {
            return [];
        }

        return array_values(array_map(fn (mixed $entry) => (int) $entry['document_id'], array_filter(
            $entries,
            fn (mixed $entry) => is_array($entry) && is_numeric($entry['document_id'] ?? null)
                && ! (is_numeric($entry['reverse_associated_document']['status'] ?? null) && (int) $entry['reverse_associated_document']['status'] !== 1),
        )));
    }

    /**
     * A Moloni date ("2026-11-12T00:00:00+0000") as that day in Portugal's calendar: only the date
     * part is read, never converted between timezones.
     */
    private static function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10), Moloni::TIMEZONE) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Absent counts as zero; anything else not numeric does not.
     */
    private static function isZero(mixed $value): bool
    {
        return $value === null || (is_numeric($value) && self::decimal($value)->isZero());
    }

    private static function decimal(int|float|string $value): BigDecimal
    {
        return BigDecimal::of(is_float($value) ? var_export($value, true) : (string) $value);
    }

    private static function unreadable(int $documentId, string $field): MoloniException
    {
        return new MoloniException(Message::get('Moloni returned the document :id without a readable :field.', ['id' => $documentId, 'field' => $field]), FailureType::Validation);
    }
}
