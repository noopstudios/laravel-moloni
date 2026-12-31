<?php

namespace Noop\Moloni\On;

use Closure;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\On\Data\CatalogItem;
use Noop\Moloni\On\Data\Company;
use Noop\Moloni\On\Data\Country;
use Noop\Moloni\On\Data\Customer;
use Noop\Moloni\On\Data\CustomerInput;
use Noop\Moloni\On\Data\Document;
use Noop\Moloni\On\Data\DocumentCustomer;
use Noop\Moloni\On\Data\DocumentHeader;
use Noop\Moloni\On\Data\DocumentInput;
use Noop\Moloni\On\Data\DocumentLine;
use Noop\Moloni\On\Data\DocumentRelation;
use Noop\Moloni\On\Data\ExemptionReason;
use Noop\Moloni\On\Data\Language;
use Noop\Moloni\On\Data\MaturityDate;
use Noop\Moloni\On\Data\PaymentInput;
use Noop\Moloni\On\Data\Product;
use Noop\Moloni\On\Data\ProductInput;
use Noop\Moloni\On\Data\ReceiptInput;
use Noop\Moloni\On\Data\Tax;
use Noop\Moloni\Support\Message;
use SensitiveParameter;
use Throwable;

/**
 * The Moloni ON operations the package needs, in the configured company.
 *
 * Every create and nullify sends its mutation once. When it throws Unknown the document may exist:
 * look for its reference (or read it) before sending anything again. A request that timed out may
 * still be running in Moloni ON, so finding nothing right after it proves nothing: look again once
 * it has had time to finish.
 */
class OnClient
{
    /** Moloni ON cuts a longer reference in silence, and then no longer finds the document by it. */
    public const MAX_REFERENCE_LENGTH = 250;

    /** Where Moloni ON serves PDFs; only the path and the signed token are taken from its answer. */
    public const MEDIA_URL = 'https://mediaapi.moloni.org';

    /** Bytes; a larger PDF is refused. */
    public const MAX_PDF_BYTES = 25 * 1024 * 1024;

    /** One second apart; a PDF is usually ready after two. */
    private const PDF_ATTEMPTS = 15;

    /** Amounts of a document the package never sets. */
    private const ADJUSTMENTS = ['globalDiscountValue', 'commercialDiscountValue', 'retentionsValue'];

    private const ERRORS = 'errors { field msg code }';

    private const COUNT = 'options { pagination { count } }';

    /** Portuguese, for the names of countries and exemption reasons. */
    private const LANGUAGE_ID = 1;

    /** A closed document; Moloni ON makes a draft without it. */
    private const STATUS_CLOSED = 1;

    private const PRODUCT_TYPE_SERVICE = 2;

    /**
     * @param  Closure(): ?int  $companyId
     */
    public function __construct(private readonly OnConnector $connector, private readonly Closure $companyId) {}

    public function createProforma(DocumentInput $input): int
    {
        return $this->create(DocumentType::Proforma, $this->documentPayload($input, requiresDueDate: true));
    }

    /**
     * Lines with an origin convert the pro-forma they come from.
     */
    public function createInvoice(DocumentInput $input): int
    {
        return $this->create(DocumentType::Invoice, $this->documentPayload($input, requiresDueDate: true));
    }

    public function createInvoiceReceipt(DocumentInput $input, PaymentInput $payment): int
    {
        // Moloni ON does not check it.
        if ($payment->cents !== $input->amounts()->totalCents()) {
            throw new InvalidArgumentException('The payment of an invoice-receipt must equal its total.');
        }

        return $this->create(DocumentType::InvoiceReceipt, [
            ...$this->documentPayload($input, requiresDueDate: false),
            'payments' => [$this->payment($payment)],
        ]);
    }

    public function createReceipt(ReceiptInput $input): int
    {
        return $this->create(DocumentType::Receipt, [
            'documentSetId' => $input->documentSetId,
            'customerId' => $input->customerId,
            'ourReference' => $input->reference,
            'notes' => $input->notes,
            'totalValue' => $input->payment->cents / 100,
            'relatedWith' => $this->relations($input->settledCents),
            'payments' => [$this->payment($input->payment)],
        ]);
    }

    /**
     * Every line must name the line it credits.
     */
    public function createCreditNote(DocumentInput $input): int
    {
        $payload = $this->documentPayload($input, requiresDueDate: false);
        unset($payload['expirationDate'], $payload['maturityDateId']);

        foreach ($input->lines as $line) {
            if ($line->originDocumentId === null) {
                throw new InvalidArgumentException("The credited line \"{$line->name}\" needs the line it credits.");
            }
        }

        // On an unpaid invoice, Moloni ON takes a credit note of value 0 without reducing the debt.
        if ($input->amounts()->totalCents() <= 0) {
            throw new InvalidArgumentException('A credit note must credit more than zero.');
        }

        return $this->create(DocumentType::CreditNote, $payload);
    }

    /**
     * The document in full. Validation when there is none of that type with that id.
     */
    public function document(DocumentType $type, int $documentId): Document
    {
        $operation = OnDocumentType::operation($type);
        $relation = fn (string $side) => "{ value appliedValue {$side} { documentId documentTypeId status nullified } }";
        // A receipt has no lines, and only a total.
        $isReceipt = $type === DocumentType::Receipt;
        $hasDueDate = ! $isReceipt && $type !== DocumentType::CreditNote;
        $fields = DocumentHeader::FIELDS
            .' entityName entityAddress entityZipCode entityCity'
            .' relatedWith '.$relation('relatedDocument')
            .' relatedIn '.$relation('mainDocument')
            .($hasDueDate ? ' expirationDate' : '')
            .($isReceipt ? '' : ' grossValue taxesValue '.implode(' ', self::ADJUSTMENTS).' currencyExchange { currencyExchangeId } products { '.DocumentLine::FIELDS.' }');

        [$header, $row] = $this->readDocument($type, $documentId, $fields);

        return new Document(
            header: $header,
            customer: new DocumentCustomer(
                $row->nullableString('entityName'),
                $row->nullableString('entityAddress'),
                $row->nullableString('entityZipCode'),
                $row->nullableString('entityCity'),
            ),
            adjustments: $isReceipt ? [] : $this->adjustments($row),
            dueDate: $row->nullableString('expirationDate'),
            netCents: $isReceipt ? null : $row->cents('grossValue'),
            taxCents: $isReceipt ? null : $row->cents('taxesValue'),
            lines: $isReceipt ? [] : array_map(DocumentLine::fromRow(...), $row->rows('products')),
            origins: array_map(fn (Row $row) => DocumentRelation::fromRow($row, 'relatedDocument'), $row->rows('relatedWith')),
            dependants: array_map(fn (Row $row) => DocumentRelation::fromRow($row, 'mainDocument'), $row->rows('relatedIn')),
        );
    }

    /**
     * What the package needs to know of a document it issued. Validation when there is none of that
     * type with that id.
     */
    public function header(DocumentType $type, int $documentId): DocumentHeader
    {
        return $this->readDocument($type, $documentId, DocumentHeader::FIELDS)[0];
    }

    /**
     * Every document whose reference is exactly this one: of any type, drafts and nullified ones
     * included, oldest first. Moloni ON accepts repeated references, and its filter ignores case
     * and accents, so the match is checked again here.
     *
     * @return list<DocumentHeader>
     */
    public function findByReference(string $reference): array
    {
        $this->assertReference($reference);

        $rows = $this->connector->readAll(
            'documents',
            'query($companyId: Int!, $reference: String!, $page: Int!, $qty: Int!) { documents(companyId: $companyId, options: {filter: [{field: ourReference, comparison: eq, value: $reference}], order: [{field: documentId, sort: ASC}], pagination: {page: $page, qty: $qty}}) { '.self::ERRORS.' data { '.DocumentHeader::FIELDS.' } '.self::COUNT.' } }',
            'documentId',
            ['companyId' => $this->companyId('documents'), 'reference' => $reference],
        );

        return array_map(
            fn (array $row) => DocumentHeader::fromRow(new Row($row, 'documents')),
            array_values(array_filter($rows, fn (array $row) => ($row['ourReference'] ?? null) === $reference)),
        );
    }

    /**
     * Nullifies a document. Moloni ON refuses it (Validation) while another document depends on it
     * or when it already is nullified.
     */
    public function nullify(DocumentType $type, int $documentId, string $reason): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Nullifying a document needs a reason.');
        }

        $operation = OnDocumentType::operation($type).'Nullify';
        $data = $this->connector->write(
            $operation,
            'mutation($companyId: Int!, $documentId: Int!, $reason: String) { '.$operation.'(companyId: $companyId, documentId: $documentId, nullifiedReason: $reason) { '.self::ERRORS.' data { documentId nullified } } }',
            ['companyId' => $this->companyId($operation), 'documentId' => $documentId, 'reason' => $reason],
        );

        if (($data['documentId'] ?? null) !== $documentId || ($data['nullified'] ?? null) !== true) {
            throw new MoloniException(Message::get('Moloni returned an unexpected response for :endpoint.', ['endpoint' => $operation]), FailureType::Unknown);
        }
    }

    /**
     * The bytes of the document's PDF. Moloni ON makes it on request and has no lasting link to it,
     * so this waits for it, up to PDF_ATTEMPTS seconds plus the requests, then throws Transient.
     */
    public function pdf(DocumentType $type, int $documentId): string
    {
        $prefix = OnDocumentType::operation($type);
        $operation = $prefix.'GetPDF';

        $queued = $this->connector->read(
            $operation,
            'mutation($companyId: Int!, $documentId: Int!) { '.$operation.'(companyId: $companyId, documentId: $documentId) }',
            ['companyId' => $this->companyId($operation), 'documentId' => $documentId],
        );

        if ($queued !== true) {
            throw new MoloniException(Message::get('Moloni has no PDF for the document :id; it may be a draft or not exist.', ['id' => $documentId]), FailureType::Validation);
        }

        for ($attempt = 1; $attempt <= self::PDF_ATTEMPTS; $attempt++) {
            Sleep::for(1)->second();

            $url = $this->pdfUrl($prefix.'GetPDFToken', $documentId);

            if ($url !== null) {
                return $this->download($url, $documentId);
            }
        }

        throw $this->noPdf($documentId);
    }

    /**
     * @return list<Customer>
     */
    public function customersByVat(string $vat): array
    {
        return $this->customers('vat', $vat, fn (Customer $customer) => $customer->vat === $vat);
    }

    /**
     * The customer with the number, whose case Moloni ON ignores.
     *
     * @return list<Customer>
     */
    public function customersByNumber(string $number): array
    {
        return $this->customers('number', $number, fn (Customer $customer) => mb_strtolower($customer->number) === mb_strtolower($number));
    }

    public function createCustomer(CustomerInput $input): int
    {
        return $this->mutate('customerCreate', 'CustomerInsert', $input->payload(), 'customerId')
            ?? throw new MoloniException(Message::get('Moloni confirmed the customer :number without returning its id.', ['number' => $input->number]), FailureType::Unknown);
    }

    /**
     * Moloni ON refuses (Validation) another VAT number for a customer that has documents.
     */
    public function updateCustomer(int $customerId, CustomerInput $input): void
    {
        if ($this->mutate('customerUpdate', 'CustomerUpdate', ['customerId' => $customerId, ...$input->payload()], 'customerId') !== $customerId) {
            throw new MoloniException(Message::get('Moloni confirmed the customer :number without returning its id.', ['number' => $input->number]), FailureType::Unknown);
        }
    }

    /**
     * The product with the reference, whose case Moloni ON ignores.
     *
     * @return list<Product>
     */
    public function productsByReference(string $reference): array
    {
        $rows = $this->list(
            'products',
            'productId reference name',
            'productId',
            ', options: {filter: [{field: reference, comparison: eq, value: $value}], pagination: {page: $page, qty: $qty}}',
            ', $value: String!',
            ['value' => $reference],
        );

        return array_values(array_filter(
            array_map(fn (Row $row) => new Product($row->int('productId'), $row->string('reference'), $row->string('name')), $rows),
            fn (Product $product) => mb_strtolower($product->reference) === mb_strtolower($reference),
        ));
    }

    public function createProduct(ProductInput $input): int
    {
        return $this->mutate('productCreate', 'ProductInsert', [
            'type' => self::PRODUCT_TYPE_SERVICE,
            'reference' => $input->reference,
            'name' => $input->name,
            'price' => (float) $input->unitNetPrice,
            'hasStock' => false,
            'measurementUnitId' => $input->measurementUnitId,
            'productCategoryId' => $input->categoryId,
            ...$this->taxation($input->taxId, $input->exemptionReason),
        ], 'productId') ?? throw new MoloniException(Message::get('Moloni confirmed the product :reference without returning its id.', ['reference' => $input->reference]), FailureType::Unknown);
    }

    public function hasProduct(int $productId): bool
    {
        $data = $this->connector->read(
            'product',
            'query($companyId: Int!, $productId: Int!) { product(companyId: $companyId, productId: $productId) { '.self::ERRORS.' data { productId } } }',
            ['companyId' => $this->companyId('product'), 'productId' => $productId],
        );

        return $data !== null && (new Row($data, 'product'))->int('productId') === $productId;
    }

    /**
     * The taxes of the company, or only those of a fiscal zone (e.g. PT) and of a rate.
     *
     * @return list<Tax>
     */
    public function taxes(?string $fiscalZone = null, ?float $rate = null): array
    {
        $fields = 'taxId name value fiscalZone type isDefault';
        $rows = $fiscalZone === null ? $this->list('taxes', $fields, 'taxId') : $this->list(
            'taxes',
            $fields,
            'taxId',
            ', options: {filter: [{field: fiscalZone, comparison: eq, value: $value}], pagination: {page: $page, qty: $qty}}',
            ', $value: String!',
            ['value' => strtolower($fiscalZone)],
        );
        $taxes = array_map(fn (Row $row) => new Tax(
            $row->int('taxId'),
            $row->string('name'),
            $row->float('value'),
            strtoupper($row->string('fiscalZone')),
            $row->int('type'),
            $row->bool('isDefault'),
        ), $rows);

        return array_values(array_filter($taxes, fn (Tax $tax) => ($fiscalZone === null || $tax->fiscalZone === strtoupper($fiscalZone))
            && ($rate === null || abs($tax->rate - $rate) < InvoiceLine::RATE_TOLERANCE)));
    }

    /**
     * The companies the API key can reach.
     *
     * @return list<Company>
     */
    public function companies(): array
    {
        $rows = $this->globalList('companies', 'companyId name vat countryId', 'companyId');

        return array_map(fn (Row $row) => new Company($row->int('companyId'), $row->string('name'), $row->nullableString('vat'), $row->nullableInt('countryId')), $rows);
    }

    /**
     * The series a document of the type can be issued in.
     *
     * @return list<CatalogItem>
     */
    public function documentSets(DocumentType $type): array
    {
        $operation = 'documentSetsForDocument';
        $data = $this->connector->read(
            $operation,
            'query($companyId: Int!, $documentTypeId: Int!) { documentSetsForDocument(companyId: $companyId, documentTypeId: $documentTypeId) { '.self::ERRORS.' data { documentSetId name } } }',
            ['companyId' => $this->companyId($operation), 'documentTypeId' => OnDocumentType::id($type)],
        );

        return $this->items((new Row(['sets' => $data], $operation))->rows('sets'), 'documentSetId');
    }

    /**
     * @return list<CatalogItem>
     */
    public function paymentMethods(): array
    {
        return $this->items($this->list('paymentMethods', 'paymentMethodId name', 'paymentMethodId'), 'paymentMethodId');
    }

    /**
     * @return list<MaturityDate>
     */
    public function maturityDates(): array
    {
        $rows = $this->list('maturityDates', 'maturityDateId name days', 'maturityDateId');

        return array_map(fn (Row $row) => new MaturityDate($row->int('maturityDateId'), $row->string('name'), $row->int('days')), $rows);
    }

    /**
     * @return list<CatalogItem>
     */
    public function measurementUnits(): array
    {
        return $this->items($this->list('measurementUnits', 'measurementUnitId name', 'measurementUnitId'), 'measurementUnitId');
    }

    /**
     * @return list<CatalogItem>
     */
    public function productCategories(): array
    {
        return $this->items($this->list('productCategories', 'productCategoryId name', 'productCategoryId'), 'productCategoryId');
    }

    /**
     * @return list<Country>
     */
    public function countries(): array
    {
        $rows = $this->globalList('countries', 'countryId iso3166_1 title languageId', 'countryId');

        return array_map(fn (Row $row) => new Country($row->int('countryId'), strtoupper($row->string('iso3166_1')), $row->nullableString('title'), $row->int('languageId')), $rows);
    }

    /**
     * @return list<Language>
     */
    public function languages(): array
    {
        $rows = $this->globalList('languages', 'languageId iso3166 name', 'languageId');

        return array_map(fn (Row $row) => new Language($row->int('languageId'), strtoupper($row->string('iso3166')), $row->string('name')), $rows);
    }

    /**
     * The exemption reasons in force in a fiscal zone (e.g. PT).
     *
     * @return list<ExemptionReason>
     */
    public function exemptionReasons(string $fiscalZone): array
    {
        $operation = 'fiscalZoneTaxSettings';
        $data = $this->connector->read(
            $operation,
            'query($companyId: Int!, $fiscalZone: String!) { fiscalZoneTaxSettings(companyId: $companyId, fiscalZone: $fiscalZone) { exemption { reasons(languageId: '.self::LANGUAGE_ID.') { code name } } } }',
            ['companyId' => $this->companyId($operation), 'fiscalZone' => strtolower($fiscalZone)],
        );

        return array_map(
            fn (Row $row) => new ExemptionReason($row->string('code'), $row->string('name')),
            (new Row($data, $operation))->row('exemption')->rows('reasons'),
        );
    }

    /**
     * @return array{0: DocumentHeader, 1: Row}
     */
    private function readDocument(DocumentType $type, int $documentId, string $fields): array
    {
        $operation = OnDocumentType::operation($type);
        $data = $this->connector->read(
            $operation,
            'query($companyId: Int!, $documentId: Int!) { '.$operation.'(companyId: $companyId, documentId: $documentId) { '.self::ERRORS.' data { '.$fields.' } } }',
            ['companyId' => $this->companyId($operation), 'documentId' => $documentId],
        );

        if ($data === null) {
            throw new MoloniException(Message::get('Moloni has no document :id.', ['id' => $documentId]), FailureType::Validation);
        }

        $row = new Row($data, $operation);
        $header = DocumentHeader::fromRow($row);

        if ($header->id !== $documentId || $header->type !== $type) {
            throw $this->unexpected($operation);
        }

        return [$header, $row];
    }

    /**
     * @return list<string>
     */
    private function adjustments(Row $row): array
    {
        $fields = array_values(array_filter(self::ADJUSTMENTS, fn (string $field) => ($row->nullableCents($field) ?? 0) !== 0));

        return $row->has('currencyExchange') ? [...$fields, 'currencyExchange'] : $fields;
    }

    /**
     * Sends the insert with the moment as its date: Moloni ON refuses a closed document dated before
     * the last one of its type in the series, comparing the time and not only the day, and a future
     * date would then block the series. Two documents sent at the same moment can arrive in the other
     * order: the later one is then refused (Validation, field `date`), with nothing issued.
     *
     * Only the id is asked for: a field that failed to resolve would take the id away with it.
     *
     * @param  array<string, mixed>  $payload
     */
    private function create(DocumentType $type, array $payload): int
    {
        $this->assertReference($payload['ourReference']);

        $operation = OnDocumentType::operation($type);
        $now = now()->toIso8601ZuluString('millisecond');

        foreach (array_keys($payload['payments'] ?? []) as $index) {
            $payload['payments'][$index]['date'] ??= $now;
        }

        return $this->mutate($operation.'Create', ucfirst($operation).'Insert', [
            ...$payload,
            'date' => $now,
            'status' => self::STATUS_CLOSED,
            'documentCalculationsMode' => OnAmounts::CALCULATIONS_MODE,
        ], 'documentId') ?? throw new MoloniException(Message::get('Moloni confirmed the :type without returning its id.', ['type' => $type->getLabel()]), FailureType::Unknown);
    }

    /**
     * Creates or updates a record and returns its id; null when Moloni ON answered without a usable one.
     *
     * @param  array<string, mixed>  $data
     */
    private function mutate(string $operation, string $inputType, array $data, string $idField): ?int
    {
        $result = $this->connector->write(
            $operation,
            'mutation($companyId: Int!, $data: '.$inputType.'!) { '.$operation.'(companyId: $companyId, data: $data) { '.self::ERRORS.' data { '.$idField.' } } }',
            ['companyId' => $this->companyId($operation), 'data' => $data],
        );
        $id = $result[$idField] ?? null;

        return is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function documentPayload(DocumentInput $input, bool $requiresDueDate): array
    {
        if ($requiresDueDate && $input->dueDate === null) {
            throw new InvalidArgumentException('An invoice and a pro-forma need a due date.');
        }

        $lines = [];
        $origins = [];

        foreach ($input->lines as $line) {
            $lines[] = [
                'productId' => $line->productId,
                'ordering' => count($lines) + 1,
                'name' => $line->name,
                'summary' => $line->summary,
                'qty' => $line->quantity,
                'price' => (float) $line->unitNetPrice,
                ...$this->taxation($line->taxId, $line->exemptionReason),
                ...($line->originDocumentId === null ? [] : [
                    'relatedDocumentId' => $line->originDocumentId,
                    'relatedDocumentProductId' => $line->originLineId,
                ]),
            ];

            if ($line->originDocumentId !== null) {
                $origins[$line->originDocumentId][] = $line->amounts();
            }
        }

        $payload = [
            'documentSetId' => $input->documentSetId,
            'customerId' => $input->customerId,
            'ourReference' => $input->reference,
            'yourReference' => $input->yourReference,
            'notes' => $input->notes,
            'expirationDate' => $input->dueDate,
            'maturityDateId' => $input->maturityDateId,
            'products' => $lines,
            // What this document takes from each origin, also from one already paid.
            'relatedWith' => $this->relations(array_map(fn (array $amounts) => OnAmounts::sum($amounts)->totalCents(), $origins)),
        ];

        return array_filter($payload, fn (mixed $value) => $value !== null);
    }

    /**
     * Without the taxes key, Moloni ON would charge the taxes of the product.
     *
     * @return array{taxes: list<array<string, mixed>>, exemptionReason?: string}
     */
    private function taxation(?int $taxId, ?string $exemptionReason): array
    {
        return $taxId === null
            ? ['taxes' => [], 'exemptionReason' => (string) $exemptionReason]
            : ['taxes' => [['taxId' => $taxId, 'ordering' => 1, 'cumulative' => false]]];
    }

    /**
     * @param  array<int, int>  $cents  Document id => cents.
     * @return list<array{relatedDocumentId: int, value: float|int}>
     */
    private function relations(array $cents): array
    {
        return array_map(fn (int $id, int $value) => ['relatedDocumentId' => $id, 'value' => $value / 100], array_keys($cents), $cents);
    }

    /**
     * @return array<string, mixed>
     */
    private function payment(PaymentInput $payment): array
    {
        return [
            'paymentMethodId' => $payment->paymentMethodId,
            'value' => $payment->cents / 100,
            ...($payment->notes === null ? [] : ['notes' => $payment->notes]),
            ...($payment->paidAt === null ? [] : ['date' => $payment->paidAt->toIso8601ZuluString('millisecond')]),
        ];
    }

    /**
     * @param  Closure(Customer): bool  $matches
     * @return list<Customer>
     */
    private function customers(string $field, string $value, Closure $matches): array
    {
        $rows = $this->list(
            'customers',
            Customer::FIELDS,
            'customerId',
            ', options: {filter: [{field: '.$field.', comparison: eq, value: $value}], pagination: {page: $page, qty: $qty}}',
            ', $value: String!',
            ['value' => $value],
        );

        return array_values(array_filter(array_map(Customer::fromRow(...), $rows), $matches));
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return list<Row>
     */
    private function list(string $operation, string $fields, string $idField, string $arguments = ', options: {pagination: {page: $page, qty: $qty}}', string $declarations = '', array $variables = []): array
    {
        $rows = $this->connector->readAll(
            $operation,
            'query($companyId: Int!, $page: Int!, $qty: Int!'.$declarations.') { '.$operation.'(companyId: $companyId'.$arguments.') { '.self::ERRORS.' data { '.$fields.' } '.self::COUNT.' } }',
            $idField,
            ['companyId' => $this->companyId($operation), ...$variables],
        );

        return array_map(fn (array $row) => new Row($row, $operation), $rows);
    }

    /**
     * A list that belongs to no company.
     *
     * @return list<Row>
     */
    private function globalList(string $operation, string $fields, string $idField): array
    {
        $rows = $this->connector->readAll(
            $operation,
            'query($page: Int!, $qty: Int!) { '.$operation.'(options: {defaultLanguageId: '.self::LANGUAGE_ID.', pagination: {page: $page, qty: $qty}}) { '.self::ERRORS.' data { '.$fields.' } '.self::COUNT.' } }',
            $idField,
        );

        return array_map(fn (array $row) => new Row($row, $operation), $rows);
    }

    /**
     * @param  list<Row>  $rows
     * @return list<CatalogItem>
     */
    private function items(array $rows, string $idField): array
    {
        return array_map(fn (Row $row) => new CatalogItem($row->int($idField), $row->string('name')), $rows);
    }

    /**
     * The signed URL of a PDF on MEDIA_URL; null while it is not ready. It lives about ten seconds.
     */
    private function pdfUrl(string $operation, int $documentId): ?string
    {
        try {
            $data = $this->connector->read(
                $operation,
                'query($documentId: Int!) { '.$operation.'(documentId: $documentId) { '.self::ERRORS.' data { token path } } }',
                ['documentId' => $documentId],
            );
        } catch (MoloniException $e) {
            // "Not ready yet" is an error of no field; a document that does not exist names one.
            if ($e->type === FailureType::Validation && array_column($e->errors, 'field') === ['*']) {
                return null;
            }

            throw $e;
        }

        $row = new Row($data, $operation);
        $path = $row->string('path');
        $token = $row->string('token');

        // The path is appended to the host, so nothing in it may change the host.
        if (preg_match('~\A(/[A-Za-z0-9_-][A-Za-z0-9._-]*)+\z~', $path) !== 1 || preg_match('/\A[A-Za-z0-9._-]+\z/', $token) !== 1) {
            throw new MoloniException(Message::get('Moloni returned an unexpected PDF link for the document :id.', ['id' => $documentId]), FailureType::Validation);
        }

        return self::MEDIA_URL.$path.'?jwt='.$token;
    }

    /**
     * No exception thrown here carries the URL, whose token gives access to the document.
     */
    private function download(#[SensitiveParameter] string $url, int $documentId): string
    {
        try {
            $response = Http::timeout(OnConnector::timeout())->connectTimeout(OnConnector::CONNECT_TIMEOUT)->withoutRedirecting()->get($url);
        } catch (StrayRequestException) {
            throw new StrayRequestException(self::MEDIA_URL);
        } catch (Throwable) {
            throw new MoloniException(Message::get('Could not download the PDF of the document :id from Moloni.', ['id' => $documentId]), FailureType::Transient);
        }

        // As in MoloniClient: without a Content-Length, the body is read whole before its size is checked.
        if ((int) $response->header('Content-Length') > self::MAX_PDF_BYTES || strlen($response->body()) > self::MAX_PDF_BYTES) {
            throw new MoloniException(Message::get('The PDF of the document :id is larger than the package accepts.', ['id' => $documentId]), FailureType::Validation);
        }

        if ($response->status() !== 200 || ! str_starts_with($response->body(), '%PDF-')) {
            throw $this->noPdf($documentId);
        }

        return $response->body();
    }

    private function noPdf(int $documentId): MoloniException
    {
        return new MoloniException(Message::get('Moloni did not return the PDF of the document :id.', ['id' => $documentId]), FailureType::Transient);
    }

    private function assertReference(string $reference): void
    {
        if (trim($reference) === '' || mb_strlen($reference) > self::MAX_REFERENCE_LENGTH) {
            throw new InvalidArgumentException('A Moloni ON document needs a reference of at most '.self::MAX_REFERENCE_LENGTH.' characters.');
        }
    }

    private function companyId(string $operation): int
    {
        return ($this->companyId)() ?? throw new MoloniException(Message::get('No Moloni company is configured, so :endpoint cannot be read.', ['endpoint' => $operation]), FailureType::Validation);
    }

    private function unexpected(string $operation): MoloniException
    {
        return new MoloniException(Message::get('Moloni returned an unexpected response for :endpoint.', ['endpoint' => $operation]), FailureType::Transient);
    }
}
