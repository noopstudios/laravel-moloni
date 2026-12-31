<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\On\Data\CustomerInput;
use Noop\Moloni\On\Data\DocumentHeader;
use Noop\Moloni\On\Data\DocumentInput;
use Noop\Moloni\On\Data\DocumentRelation;
use Noop\Moloni\On\Data\LineInput;
use Noop\Moloni\On\Data\LineTax;
use Noop\Moloni\On\Data\PaymentInput;
use Noop\Moloni\On\Data\Product;
use Noop\Moloni\On\Data\ProductInput;
use Noop\Moloni\On\Data\ReceiptInput;
use Noop\Moloni\On\OnClient;
use Noop\Moloni\On\OnConnector;
use Noop\Moloni\Tests\Fixtures\On\FakeOn;

/**
 * Two lines, 40.00 in all: 24.39 at 23% (30.00) and 10.00 exempt.
 *
 * @param  array<LineInput>|null  $lines
 */
function onDocument(?array $lines = null, string $reference = '#ORDER-1', ?string $dueDate = '2027-01-30'): DocumentInput
{
    return new DocumentInput(41, 301, $reference, $lines ?? [
        new LineInput(900, 'Taxed', 3, '8.13008', 23, 82),
        new LineInput(901, 'Exempt', 1, '10', 0, exemptionReason: 'M07', summary: 'Note'),
    ], $dueDate, 11);
}

/**
 * A row as Moloni ON returns it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function onRow(array $overrides = []): array
{
    return [
        'documentId' => 7001, 'documentTypeId' => 1, 'documentSetId' => 41, 'documentSetName' => '2026', 'number' => 8,
        'date' => '2026-12-31T10:00:00.000Z', 'status' => 1, 'nullified' => false, 'ourReference' => '#ORDER-1', 'entityVat' => '509999999', 'entityNumber' => 'GR26-C1',
        'documentCalculationsMode' => 1, 'totalValue' => 40.01, 'reconciledValue' => 10, 'remainingReconciledValue' => 30.01, 'customerId' => 301,
        ...$overrides,
    ];
}

/** @return array<string, mixed> */
function onPayload(string $operation): array
{
    expect(FakeOn::sent($operation))->toHaveCount(1);

    return FakeOn::sent($operation)[0]['data'];
}

it('creates an invoice closed, dated now, in mode 1, with the taxes of every line', function () {
    Carbon::setTestNow('2026-12-31 10:00:00.123');
    FakeOn::answers(['invoiceCreate' => FakeOn::node(['documentId' => 7001])]);

    expect(FakeOn::client()->createInvoice(onDocument()))->toBe(7001)
        ->and(FakeOn::sent('invoiceCreate')[0]['companyId'])->toBe(FakeOn::COMPANY)
        ->and(onPayload('invoiceCreate'))->toEqual([
            'documentSetId' => 41,
            'customerId' => 301,
            'ourReference' => '#ORDER-1',
            'notes' => '',
            'expirationDate' => '2027-01-30',
            'maturityDateId' => 11,
            'products' => [
                ['productId' => 900, 'ordering' => 1, 'name' => 'Taxed', 'summary' => '', 'qty' => 3, 'price' => 8.13008, 'taxes' => [['taxId' => 82, 'ordering' => 1, 'cumulative' => false]]],
                ['productId' => 901, 'ordering' => 2, 'name' => 'Exempt', 'summary' => 'Note', 'qty' => 1, 'price' => 10, 'taxes' => [], 'exemptionReason' => 'M07'],
            ],
            'relatedWith' => [],
            'date' => '2026-12-31T10:00:00.123Z',
            'status' => 1,
            'documentCalculationsMode' => 1,
        ]);
});

it('dates documents in UTC whatever the timezone of the application', function () {
    config(['app.timezone' => 'Europe/Lisbon']);
    date_default_timezone_set('Europe/Lisbon');
    Carbon::setTestNow(new DateTimeImmutable('2026-07-01T00:30:00+01:00'));
    FakeOn::answers(['proFormaInvoiceCreate' => FakeOn::node(['documentId' => 7001])]);

    FakeOn::client()->createProforma(onDocument());
    date_default_timezone_set('UTC');

    expect(onPayload('proFormaInvoiceCreate')['date'])->toBe('2026-06-30T23:30:00.000Z');
});

it('asks a create for the id only, so no other field can take it away', function () {
    FakeOn::answers(['invoiceCreate' => FakeOn::node(['documentId' => 7001])]);

    FakeOn::client()->createInvoice(onDocument());

    Http::assertSent(fn (Request $request) => str_ends_with(FakeOn::body($request)['query'], '{ errors { field msg code } data { documentId } } }'));
});

it('converts a pro-forma for the total of the lines taken from it', function () {
    FakeOn::answers(['invoiceCreate' => FakeOn::node(['documentId' => 7002])]);

    FakeOn::client()->createInvoice(onDocument([
        new LineInput(900, 'A', 12, '34.27900', 13, 82, originDocumentId: 7001, originLineId: 51),
        new LineInput(900, 'B', 1, '10', 23, 83),
    ]));

    $payload = onPayload('invoiceCreate');

    expect($payload['relatedWith'])->toBe([['relatedDocumentId' => 7001, 'value' => 464.82]])
        ->and($payload['products'][0])->toMatchArray(['relatedDocumentId' => 7001, 'relatedDocumentProductId' => 51])
        ->and($payload['products'][1])->not->toHaveKey('relatedDocumentId');
});

it('creates an invoice-receipt only when the payment is its total', function () {
    Carbon::setTestNow('2026-12-31 10:00:00');
    FakeOn::answers(['invoiceReceiptCreate' => FakeOn::node(['documentId' => 7001])]);
    $input = onDocument(dueDate: null);
    $total = $input->amounts()->totalCents();

    expect(fn () => FakeOn::client()->createInvoiceReceipt($input, new PaymentInput(22, $total - 1)))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();

    FakeOn::client()->createInvoiceReceipt($input, new PaymentInput(22, $total));

    expect($total)->toBe(4000)
        ->and(onPayload('invoiceReceiptCreate')['payments'])->toEqual([['paymentMethodId' => 22, 'value' => 40, 'date' => '2026-12-31T10:00:00.000Z']])
        ->and(onPayload('invoiceReceiptCreate'))->not->toHaveKey('expirationDate');
});

it('creates a receipt for what it settles', function () {
    Carbon::setTestNow('2026-12-31 10:00:00');
    FakeOn::answers(['receiptCreate' => FakeOn::node(['documentId' => 7003])]);

    FakeOn::client()->createReceipt(new ReceiptInput(41, 301, '#R-1', [7001 => 1230, 7002 => 7], new PaymentInput(22, 1237)));

    expect(onPayload('receiptCreate'))->toEqual([
        'documentSetId' => 41, 'customerId' => 301, 'ourReference' => '#R-1', 'notes' => '',
        'totalValue' => 12.37,
        'relatedWith' => [['relatedDocumentId' => 7001, 'value' => 12.3], ['relatedDocumentId' => 7002, 'value' => 0.07]],
        'payments' => [['paymentMethodId' => 22, 'value' => 12.37, 'date' => '2026-12-31T10:00:00.000Z']],
        'date' => '2026-12-31T10:00:00.000Z', 'status' => 1, 'documentCalculationsMode' => 1,
    ]);
});

it('refuses a receipt whose payment is not what it settles', function (array $settled, int $paid) {
    expect(fn () => new ReceiptInput(41, 301, '#R-1', $settled, new PaymentInput(22, $paid)))->toThrow(InvalidArgumentException::class);
})->with([[[7001 => 500], 700], [[], 0], [[7001 => 500, 7002 => 0], 500], [[7001 => 700, 7002 => -200], 500]]);

it('credits the total of the credit note, whatever the origin still owes', function () {
    FakeOn::answers(['creditNoteCreate' => FakeOn::node(['documentId' => 7004])]);

    FakeOn::client()->createCreditNote(onDocument([new LineInput(900, 'A', 12, '34.27900', 13, 82, originDocumentId: 7001, originLineId: 51)]));

    expect(onPayload('creditNoteCreate')['relatedWith'])->toBe([['relatedDocumentId' => 7001, 'value' => 464.82]])
        ->and(onPayload('creditNoteCreate'))->not->toHaveKeys(['expirationDate', 'maturityDateId']);
});

it('sends nothing for a document it would lose or get wrong', function (Closure $create) {
    FakeOn::answers([]);

    expect(fn () => $create(FakeOn::client()))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
})->with([
    'reference Moloni ON would cut' => [fn (OnClient $client) => $client->createInvoice(onDocument(reference: str_repeat('x', 251)))],
    'search it would answer with nothing' => [fn (OnClient $client) => $client->findByReference(str_repeat('x', 251))],
    'no reference' => [fn (OnClient $client) => $client->createInvoice(onDocument(reference: ' '))],
    'invoice without a due date' => [fn (OnClient $client) => $client->createInvoice(onDocument(dueDate: null))],
    'credited line without its origin' => [fn (OnClient $client) => $client->createCreditNote(onDocument())],
    'credit of nothing' => [fn (OnClient $client) => $client->createCreditNote(onDocument([new LineInput(900, 'A', 1, '0', 23, 82, originDocumentId: 7001, originLineId: 51)]))],
    'nullify without a reason' => [fn (OnClient $client) => $client->nullify(DocumentType::Invoice, 7001, ' ')],
]);

it('is unknown when a create answers without a usable id', function (mixed $id) {
    FakeOn::answers(['invoiceCreate' => FakeOn::node(['documentId' => $id], [['field' => 'x', 'msg' => 'x']])]);

    expect(catchMoloniException(fn () => FakeOn::client()->createInvoice(onDocument()))->type)->toBe(FailureType::Unknown)
        ->and(FakeOn::sent('invoiceCreate'))->toHaveCount(1);
})->with([[null], [0], ['']]);

it('finds only the exact reference, of any type and state', function () {
    FakeOn::answers(['documents' => FakeOn::pages([
        onRow(['documentId' => 1]),
        onRow(['documentId' => 2, 'ourReference' => '#order-1']),
        onRow(['documentId' => 3, 'ourReference' => '#ÓRDER-1']),
        onRow(['documentId' => 4, 'documentTypeId' => 2, 'nullified' => true]),
        onRow(['documentId' => 5, 'documentTypeId' => 20, 'status' => 0, 'number' => null]),
    ])]);

    $found = FakeOn::client()->findByReference('#ORDER-1');

    expect(array_map(fn (DocumentHeader $document) => [$document->id, $document->type, $document->isClosed, $document->isNullified], $found))->toBe([
        [1, DocumentType::Invoice, true, false],
        [4, DocumentType::Receipt, true, true],
        [5, null, false, false],
    ])->and(FakeOn::sent('documents')[0])->toMatchArray(['companyId' => FakeOn::COMPANY, 'reference' => '#ORDER-1']);
});

it('finds a reference on a later page', function () {
    $rows = array_map(fn (int $id) => onRow(['documentId' => $id, 'ourReference' => '#order-1']), range(1, 60));
    $rows[] = onRow(['documentId' => 61]);
    FakeOn::answers(['documents' => FakeOn::pages($rows)]);

    expect(array_column(FakeOn::client()->findByReference('#ORDER-1'), 'id'))->toBe([61]);
});

it('throws on a found document it cannot read instead of leaving it out', function (array $broken) {
    FakeOn::answers(['documents' => FakeOn::pages([onRow($broken)])]);

    expect(catchMoloniException(fn () => FakeOn::client()->findByReference('#ORDER-1'))->type)->toBe(FailureType::Transient);
})->with([[['totalValue' => null]], [['status' => null]], [['nullified' => null]], [['totalValue' => '12,30']]]);

it('ignores an unreadable document of another reference', function () {
    FakeOn::answers(['documents' => FakeOn::pages([onRow(['documentId' => 1, 'ourReference' => '#order-1', 'nullified' => null]), onRow(['documentId' => 2])])]);

    expect(array_column(FakeOn::client()->findByReference('#ORDER-1'), 'id'))->toBe([2]);
});

it('numbers the lines in sequence whatever their keys', function () {
    FakeOn::answers(['invoiceCreate' => FakeOn::node(['documentId' => 7001])]);
    $line = new LineInput(900, 'A', 1, '1', 23, 82);

    FakeOn::client()->createInvoice(onDocument([3 => $line, 7 => $line]));

    expect(array_column(onPayload('invoiceCreate')['products'], 'ordering'))->toBe([1, 2]);
});

it('reads a document with its lines and relations', function () {
    FakeOn::answers(['invoice' => FakeOn::node(onRow([
        'expirationDate' => '2027-01-30', 'grossValue' => 34.39, 'taxesValue' => 5.62,
        'products' => [[
            'documentProductId' => 51, 'productId' => 900, 'name' => 'Taxed', 'summary' => null, 'ordering' => 1, 'qty' => 0.333, 'price' => 8.1, 'discount' => 0,
            'exemptionReason' => null, 'relatedDocumentId' => 6000, 'relatedDocumentProductId' => 40, 'taxes' => [['taxId' => 82, 'value' => 23]],
        ]],
        'relatedWith' => [['value' => 40.01, 'appliedValue' => 40.01, 'relatedDocument' => ['documentId' => 6000, 'documentTypeId' => 13, 'status' => 1, 'nullified' => false]]],
        'relatedIn' => [['value' => 10, 'appliedValue' => 0, 'mainDocument' => ['documentId' => 8000, 'documentTypeId' => 3, 'status' => 0, 'nullified' => true]]],
    ]))]);

    $document = FakeOn::client()->document(DocumentType::Invoice, 7001);

    expect($document->header->totalCents)->toBe(4001)
        ->and([$document->header->customerNumber, $document->dueDate])->toBe(['GR26-C1', '2027-01-30'])
        ->and($document->header->settledCents)->toBe(1000)
        ->and($document->header->outstandingCents)->toBe(3001)
        ->and([$document->netCents, $document->taxCents])->toBe([3439, 562])
        ->and($document->lines[0]->unitNetPrice)->toBe('8.10000')
        ->and($document->lines[0]->quantity)->toBe(0.333)
        ->and($document->lines[0]->taxes)->toEqual([new LineTax(82, 23)])
        ->and($document->lines[0]->originLineId)->toBe(40)
        ->and($document->origins)->toEqual([new DocumentRelation(6000, 13, DocumentType::Proforma, true, false, 4001, 4001)])
        ->and($document->dependants)->toEqual([new DocumentRelation(8000, 3, DocumentType::CreditNote, false, true, 1000, 0)]);
});

it('reads a receipt without asking for lines', function () {
    FakeOn::answers(['receipt' => FakeOn::node(onRow(['documentTypeId' => 2, 'relatedWith' => [], 'relatedIn' => []]))]);

    $document = FakeOn::client()->document(DocumentType::Receipt, 7001);

    expect($document->netCents)->toBeNull()->and($document->lines)->toBe([]);
    Http::assertSent(fn (Request $request) => ! str_contains(FakeOn::body($request)['query'], 'products'));
});

it('refuses a document that does not exist or is another one', function (mixed $data, FailureType $type) {
    FakeOn::answers(['invoice' => FakeOn::node($data)]);

    expect(catchMoloniException(fn () => FakeOn::client()->document(DocumentType::Invoice, 7001))->type)->toBe($type);
})->with([
    [null, FailureType::Validation],
    [onRow(['documentId' => 7002]), FailureType::Transient],
    [onRow(['documentTypeId' => 2]), FailureType::Transient],
]);

it('takes a document as nullified only when Moloni ON says so', function (array $node, ?FailureType $type) {
    FakeOn::answers(['invoiceNullify' => $node]);
    $nullify = fn () => FakeOn::client()->nullify(DocumentType::Invoice, 7001, 'Mistake');

    $type === null ? $nullify() : expect(catchMoloniException($nullify)->type)->toBe($type);

    expect(FakeOn::sent('invoiceNullify'))->toBe([['companyId' => FakeOn::COMPANY, 'documentId' => 7001, 'reason' => 'Mistake']]);
})->with([
    'nullified' => [['errors' => [], 'data' => ['documentId' => 7001, 'nullified' => true]], null],
    'not nullified' => [['errors' => [], 'data' => ['documentId' => 7001, 'nullified' => false]], FailureType::Unknown],
    'another document' => [['errors' => [], 'data' => ['documentId' => 7002, 'nullified' => true]], FailureType::Unknown],
    'refused' => [['errors' => [['field' => 'status', 'msg' => 'x']], 'data' => null], FailureType::Validation],
]);

describe('pdf', function () {
    beforeEach(fn () => Sleep::fake());

    /** @return array<string, mixed> */
    function onPdfToken(string $path = '/privateassets/file/a-1.pdf', string $token = 'header.pay-load.sign_ature'): array
    {
        return FakeOn::node(['token' => $token, 'path' => $path]);
    }

    function onPdf(): string
    {
        return FakeOn::client()->pdf(DocumentType::Invoice, 7001);
    }

    it('queues the PDF, waits for it and downloads it from the media host without the key', function () {
        $attempts = 0;
        FakeOn::answers([
            'invoiceGetPDF' => true,
            'invoiceGetPDFToken' => function () use (&$attempts) {
                return ++$attempts < 3 ? FakeOn::node(null, [['field' => '*', 'msg' => "The pdf isn't ready yet.", 'code' => null]]) : onPdfToken();
            },
        ]);
        Http::fake(['mediaapi.moloni.org/*' => Http::response('%PDF-1.7 body', 200, ['Content-Type' => 'application/pdf'])]);

        expect(onPdf())->toBe('%PDF-1.7 body');
        Sleep::assertSleptTimes(3);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://mediaapi.moloni.org/privateassets/file/a-1.pdf?jwt=header.pay-load.sign_ature'
            && ! $request->hasHeader('Authorization'));
    });

    it('gives up when the PDF never gets ready', function () {
        FakeOn::answers(['invoiceGetPDF' => true, 'invoiceGetPDFToken' => FakeOn::node(null, [['field' => '*', 'msg' => 'Not ready', 'code' => null]])]);

        expect(catchMoloniException(onPdf(...))->type)->toBe(FailureType::Transient)
            ->and(FakeOn::sent('invoiceGetPDFToken'))->toHaveCount(15);
    });

    it('stops at once when there is no such PDF', function (array $answers, FailureType $type) {
        FakeOn::answers($answers);

        expect(catchMoloniException(onPdf(...))->type)->toBe($type)
            ->and(count(FakeOn::sent('invoiceGetPDFToken')))->toBeLessThan(2);
    })->with([
        'not queued' => [['invoiceGetPDF' => false], FailureType::Validation],
        'unknown document' => [['invoiceGetPDF' => true, 'invoiceGetPDFToken' => ['data' => null, 'errors' => [['field' => 'documentId', 'msg' => 'x', 'code' => null]]]], FailureType::Validation],
        'another company' => [['invoiceGetPDF' => true, 'invoiceGetPDFToken' => ['data' => null, 'errors' => [['field' => '*', 'msg' => 'x', 'code' => 'NO_ACCESS_COMPANY']]]], FailureType::Authentication],
    ]);

    it('downloads nothing from a path that could leave the media host', function (string $path) {
        FakeOn::answers(['invoiceGetPDF' => true, 'invoiceGetPDFToken' => onPdfToken($path)]);
        Http::fake(['*' => Http::response('%PDF-')]);

        expect(catchMoloniException(onPdf(...))->type)->toBe(FailureType::Validation);
        Http::assertSentCount(2);
    })->with(['@evil.test/a.pdf', '.evil.test/a.pdf', '//evil.test/a.pdf', '/a/../b.pdf', '/a.pdf?x=1', "/a.pdf\n", '']);

    it('refuses anything but a PDF of a reasonable size, without telling the token', function (Closure $response, FailureType $type) {
        FakeOn::answers(['invoiceGetPDF' => true, 'invoiceGetPDFToken' => onPdfToken()]);
        Http::fake(['mediaapi.moloni.org/*' => $response]);

        $e = catchMoloniException(onPdf(...));

        expect($e->type)->toBe($type)->and($e->getMessage())->not->toContain('pay-load')->and($e->getPrevious())->toBeNull();
    })->with([
        'page' => [fn () => Http::response('<html>'), FailureType::Transient],
        'expired token' => [fn () => Http::response('%PDF-', 401), FailureType::Transient],
        'redirect' => [fn () => Http::response('', 302, ['Location' => 'https://evil.test']), FailureType::Transient],
        'announced as too large' => [fn () => Http::response('%PDF-', 200, ['Content-Length' => (string) (OnClient::MAX_PDF_BYTES + 1)]), FailureType::Validation],
        'too large' => [fn () => Http::response('%PDF-'.str_repeat('x', OnClient::MAX_PDF_BYTES)), FailureType::Validation],
        'no connection' => [fn () => throw new RuntimeException('header.pay-load.sign_ature'), FailureType::Transient],
    ]);

    it('keeps the token out of a stray request', function () {
        FakeOn::answers(['invoiceGetPDF' => true, 'invoiceGetPDFToken' => onPdfToken()]);

        expect(catchStrayRequest(onPdf(...))->getMessage())->not->toContain('pay-load');
    });
});

it('matches customers and products exactly, ignoring case where Moloni ON does', function () {
    $customer = fn (int $id, ?string $vat, string $number) => ['customerId' => $id, 'number' => $number, 'name' => 'Acme', 'vat' => $vat, 'email' => null, 'address' => null, 'zipCode' => null, 'city' => null, 'countryId' => 1, 'languageId' => 1];
    FakeOn::answers([
        'customers' => FakeOn::pages([$customer(1, '509999999', 'GR26-C1'), $customer(2, 'PT509999999', 'GR26-Ç1'), $customer(3, null, 'gr26-c1')]),
        'products' => FakeOn::pages([['productId' => 5, 'reference' => 'sku-1', 'name' => 'A'], ['productId' => 6, 'reference' => 'SKU-1B', 'name' => 'B']]),
    ]);

    expect(array_column(FakeOn::client()->customersByVat('509999999'), 'id'))->toBe([1])
        ->and(array_column(FakeOn::client()->customersByNumber('GR26-C1'), 'id'))->toBe([1, 3])
        ->and(FakeOn::client()->productsByReference('SKU-1'))->toEqual([new Product(5, 'sku-1', 'A')]);
});

it('creates and updates customers, leaving out what is not given', function () {
    FakeOn::answers(['customerCreate' => FakeOn::node(['customerId' => 301]), 'customerUpdate' => FakeOn::node(['customerId' => 301])]);
    $input = new CustomerInput('GR26-C1', 'Acme', 1, 1, city: 'Lisboa');

    expect(FakeOn::client()->createCustomer($input))->toBe(301)
        ->and(onPayload('customerCreate'))->toBe(['number' => 'GR26-C1', 'name' => 'Acme', 'countryId' => 1, 'languageId' => 1, 'city' => 'Lisboa']);

    FakeOn::client()->updateCustomer(301, $input);

    expect(onPayload('customerUpdate')['customerId'])->toBe(301)
        ->and(catchMoloniException(fn () => FakeOn::client()->updateCustomer(302, $input))->type)->toBe(FailureType::Unknown)
        ->and(fn () => new CustomerInput(str_repeat('x', 31), 'Acme', 1, 1))->toThrow(InvalidArgumentException::class);
});

it('creates a service with its tax or exemption', function () {
    FakeOn::answers(['productCreate' => FakeOn::node(['productId' => 5])]);

    FakeOn::client()->createProduct(new ProductInput('SKU-1', 'A', '9.99', 31, 32, exemptionReason: 'M07'));

    expect(onPayload('productCreate'))->toMatchArray(['type' => 2, 'price' => 9.99, 'taxes' => [], 'exemptionReason' => 'M07'])
        ->and(fn () => new ProductInput('SKU-1', 'A', '9.99', 31, 32))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ProductInput('SKU-1', 'A', '9.99', 31, 32, exemptionReason: ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ProductInput('SKU-1', 'A', '12,50', 31, 32, 82))->toThrow(InvalidArgumentException::class);
});

it('returns every tax of the rate and zone, and only those', function () {
    $tax = fn (int $id, float $rate, string $zone) => ['taxId' => $id, 'name' => 'IVA', 'value' => $rate, 'fiscalZone' => $zone, 'type' => 1, 'isDefault' => false];
    FakeOn::answers(['taxes' => FakeOn::pages([$tax(1, 23, 'pt'), $tax(2, 23.5, 'pt'), $tax(3, 23, 'es'), $tax(4, 23, 'pt')])]);

    expect(array_column(FakeOn::client()->taxes('PT', 23), 'id'))->toBe([1, 4])
        ->and(array_column(FakeOn::client()->taxes('PT'), 'id'))->toBe([1, 2, 4])
        ->and(FakeOn::sent('taxes')[0]['value'])->toBe('pt');
});

it('needs a configured company for everything but the global lists', function () {
    FakeOn::answers(['companies' => FakeOn::pages([['companyId' => 9, 'name' => 'Acme', 'vat' => '1', 'countryId' => 1]])]);
    $client = new OnClient(app(OnConnector::class), fn () => null);

    expect($client->companies())->toHaveCount(1)
        ->and(catchMoloniException(fn () => $client->createInvoice(onDocument()))->type)->toBe(FailureType::Validation)
        ->and(FakeOn::sent('invoiceCreate'))->toBe([]);
});
