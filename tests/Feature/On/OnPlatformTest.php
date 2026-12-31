<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\CreditLine;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\CatalogList;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Settings\SettingsCheck;
use Noop\Moloni\Tests\Fixtures\FakeLedger;
use Noop\Moloni\Tests\Fixtures\On\FakeOn;
use Noop\Moloni\Tests\Fixtures\Order;
use Psr\Http\Message\RequestInterface;

use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

beforeEach(function () {
    app()->setLocale('en');
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    app()->instance(FakeLedger::class, FakeLedger::open('on'));
});

/** The company the test runs against. */
function opLedger(): FakeLedger
{
    return app(FakeLedger::class);
}

/**
 * Makes every order ask for these lines, for this customer.
 *
 * @param  list<InvoiceLine>|null  $lines
 */
function opAsk(?array $lines = null, ?CustomerData $customer = null, ?string $yourReference = null, ?string $notes = null): Order
{
    Order::$invoiceDataUsing = fn () => new InvoiceData(
        $customer ?? new CustomerData('ACME', '509999999', 'Acme Lda', null, null, null, null),
        $lines ?? [new InvoiceLine('Consulting', 1, '100', 23)],
        yourReference: $yourReference,
        notes: $notes,
    );

    return Order::create(['customer_vat' => '509999999']);
}

function opCustomer(?string $vat, string $key = 'ACME', ?string $name = 'Acme Lda', ?string $city = null): CustomerData
{
    return new CustomerData($key, $vat, $name, null, null, null, $city);
}

/** @return array<string, mixed> */
function opSent(string $operation): array
{
    $sent = FakeOn::sent($operation);

    return $sent === [] ? [] : end($sent)['data'];
}

it('sends the document closed, in mode 1, with its references, notes, tax and exemption', function () {
    Moloni::invoice(opAsk([new InvoiceLine('Taxed', 1.5, '10.12345', 23, summary: 'Note'), new InvoiceLine('Exempt', 1, '5', 0, 'M07')], yourReference: 'PO-7', notes: 'Thanks'), 30);

    expect(opSent('invoiceCreate'))->toMatchArray([
        'documentSetId' => 41,
        'ourReference' => '#ORDER-1',
        'yourReference' => 'PO-7',
        'notes' => 'Thanks',
        'expirationDate' => '2026-06-03',
        'maturityDateId' => 12,
        'status' => 1,
        'documentCalculationsMode' => 1,
        'date' => '2026-05-04T10:00:00.000Z',
    ])->and(opSent('invoiceCreate')['products'])->toMatchArray([
        ['productId' => 900, 'ordering' => 1, 'name' => 'Taxed', 'summary' => 'Note', 'qty' => 1.5, 'price' => 10.12345, 'taxes' => [['taxId' => 82, 'ordering' => 1, 'cumulative' => false]]],
        ['productId' => 900, 'ordering' => 2, 'name' => 'Exempt', 'summary' => '', 'qty' => 1, 'price' => 5, 'taxes' => [], 'exemptionReason' => 'M07'],
    ]);
});

it('sends again a document refused only for its date, which issued nothing', function () {
    Queue::fake();
    $document = Moloni::invoice(opAsk());
    opLedger()->refuseNextDate();

    expect(catchMoloniException(fn () => runIssueJob($document))->type)->toBe(FailureType::Transient);

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Pending)
        ->and($document->insert_sent_at)->toBeNull();

    travel(1)->minutes();
    runIssueJob($document)->assertNotReleased();

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(opLedger()->valid(DocumentType::Invoice))->toHaveCount(1);
});

it('fails a document refused for its date and something else, or for another date', function (array $fields) {
    opLedger()->onAnswer(['invoiceCreate' => FakeOn::node(null, array_values(array_map(fn (string $field) => ['field' => $field, 'msg' => 'Refused.', 'code' => null], $fields)))]);

    expect(Moloni::invoice(opAsk())->status)->toBe(DocumentStatus::Failed);
})->with([[['date', 'customerId']], [['payments']], [['expirationDate']]]);

it('refuses what Moloni ON would cut or miscount, before anything is recorded', function (InvoiceLine $line, ?string $yourReference, ?string $reference) {
    Order::$referenceUsing = $reference === null ? null : fn () => $reference;

    expect(catchMoloniException(fn () => Moloni::invoice(opAsk([$line], yourReference: $yourReference)))->type)->toBe(FailureType::Validation)
        ->and(InvoiceDocument::query()->count())->toBe(0)
        ->and(opLedger()->inserts)->toBe(0);
})->with([
    'quantity' => [new InvoiceLine('A', 1.0005, '10', 23), null, null],
    'line name' => [new InvoiceLine(str_repeat('ã', 251), 1, '10', 23), null, null],
    'product reference' => [new InvoiceLine('A', 1, '10', 23, reference: str_repeat('R', 51)), null, null],
    'customer reference' => [new InvoiceLine('A', 1, '10', 23), str_repeat('P', 251), null],
    'reference' => [new InvoiceLine('A', 1, '10', 23), null, str_repeat('O', 250)],
]);

it('accepts the longest texts and the smallest fraction', function () {
    Order::$referenceUsing = fn () => str_repeat('O', 249);

    expect(Moloni::invoice(opAsk([new InvoiceLine(str_repeat('ã', 250), 0.001, '1000', 23)], yourReference: str_repeat('P', 250)))->status)->toBe(DocumentStatus::Issued);
});

it('refuses a credit note whose reference or quantity Moloni ON would cut', function () {
    Order::$referenceUsing = fn () => str_repeat('O', 247);
    $invoice = Moloni::invoice(opAsk());

    expect(fn () => Moloni::creditNote($invoice))->toThrow(MoloniException::class, 'too long for Moloni ON');

    Order::$referenceUsing = null;
    $invoice = Moloni::invoice(opAsk());

    expect(fn () => Moloni::creditNote($invoice, [new CreditLine(0, 0.0005)]))->toThrow(MoloniException::class, 'decimals')
        ->and(InvoiceDocument::query()->where('type', DocumentType::CreditNote)->count())->toBe(0);
});

it('fails, never leaving unconfirmed, a document that cannot be built', function (array $settings) {
    Queue::fake();
    $document = Moloni::invoice(opAsk());
    useMoloniSettings($settings);

    runIssueJob($document);

    expect($document->fresh()?->status)->toBe(DocumentStatus::Failed)
        ->and($document->fresh()?->insert_sent_at)->toBeNull()
        ->and(opLedger()->inserts)->toBe(0);
})->with([[['default_product_id' => null]], [['maturity_dates' => []]], [['fiscal_zone' => 'PT-MA']], [['tax_overrides' => ['23' => 99]]]]);

it('takes a customer stored with the PT prefix for the same one', function (string $stored) {
    opLedger()->customers[390] = ['id' => 390, 'number' => 'OLD', 'name' => 'Acme Lda', 'vat' => $stored];

    $document = Moloni::invoice(opAsk(customer: opCustomer('PT 509999999')));

    expect($document->customer_id)->toBe(390)
        ->and($document->customer_number)->toBe('OLD')
        ->and($document->customer_vat)->toBe('509999999')
        ->and(opLedger()->customers)->toHaveCount(1)
        ->and(FakeOn::sent('customerUpdate'))->toBe([]);
})->with(['509999999', 'PT509999999']);

it('creates a customer without the PT prefix, and a final consumer without VAT number', function (?string $vat, ?string $sent, string $number) {
    Moloni::invoice(opAsk(customer: opCustomer($vat)));

    expect(opSent('customerCreate')['vat'] ?? null)->toBe($sent)
        ->and(opSent('customerCreate')['number'])->toBe($number);
})->with([
    ['PT509999999', '509999999', 'GR26-ACME'],
    ['999999990', null, 'GR26-ACMEF'],
    [null, null, 'GR26-ACMEF'],
]);

it('refuses a customer number that belongs to another tax number', function (?string $vat, ?string $stored, string $number) {
    opLedger()->customers[390] = ['id' => 390, 'number' => $number, 'name' => 'Other', 'vat' => $stored];

    expect(Moloni::invoice(opAsk(customer: opCustomer($vat)))->error_message)->toContain('different tax number')
        ->and(opLedger()->inserts)->toBe(0);
})->with([['509999999', '501111111', 'GR26-ACME'], ['509999999', null, 'gr26-acme'], [null, '509999999', 'GR26-ACMEF']]);

it('creates the anonymous customer once', function () {
    $first = Moloni::invoice(opAsk(customer: opCustomer(null, 'A', null)));
    $second = Moloni::invoice(opAsk(customer: opCustomer('999999990', 'B', null)));

    expect($first->customer_id)->toBe($second->customer_id)
        ->and(opLedger()->customers)->toHaveCount(1)
        ->and($first->customer_number)->toBe('CONSUMIDOR-FINAL');
});

it('updates only its own customer, and only what changed', function () {
    opLedger()->onAnswer(['customerUpdate' => FakeOn::node(['customerId' => 301])]);
    Moloni::invoice(opAsk());
    Moloni::invoice(opAsk());
    expect(FakeOn::sent('customerUpdate'))->toBe([]);

    Moloni::invoice(opAsk(customer: opCustomer('509999999', name: 'Acme SA', city: 'Porto')));

    expect(opSent('customerUpdate'))->toEqual(['customerId' => 301, 'number' => 'GR26-ACME', 'name' => 'Acme SA', 'city' => 'Porto', 'countryId' => 1, 'languageId' => 1]);
});

it('finds the customer another job created meanwhile', function (Closure $answer) {
    opLedger()->onAnswer(['customerCreate' => function () use ($answer) {
        opLedger()->customers[390] = ['id' => 390, 'number' => 'GR26-ACME', 'name' => 'Acme Lda', 'vat' => '509999999'];

        return $answer();
    }]);

    expect(Moloni::invoice(opAsk())->customer_id)->toBe(390);
})->with([
    'refused' => [fn () => FakeOn::node(null, [['field' => 'vat', 'msg' => 'Taken.', 'code' => null]])],
    'lost' => [fn () => Http::response('', 502)],
]);

it('creates a missing product once, as a service with the tax of the line', function () {
    useMoloniSettings(['default_category_id' => 7, 'default_unit_id' => 1]);
    $products = [];
    opLedger()->onAnswer([
        'products' => function (array $variables) use (&$products) {
            return FakeOn::pages($products)($variables);
        },
        'productCreate' => function (array $variables) use (&$products) {
            $products[] = ['productId' => 950, 'reference' => $variables['data']['reference'], 'name' => $variables['data']['name']];

            return FakeOn::node(['productId' => 950]);
        },
    ]);

    $document = Moloni::invoice(opAsk([new InvoiceLine('Plan', 1, '10', 23, reference: 'PLAN'), new InvoiceLine('Plan', 1, '10', 23, reference: ' plan ')]));

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and(FakeOn::sent('productCreate'))->toHaveCount(1)
        ->and(opSent('productCreate'))->toMatchArray(['reference' => 'PLAN', 'productCategoryId' => 7, 'measurementUnitId' => 1, 'taxes' => [['taxId' => 82, 'ordering' => 1, 'cumulative' => false]]])
        ->and(array_column(opSent('invoiceCreate')['products'], 'productId'))->toBe([950, 950]);
});

it('needs a choice between taxes of one rate only when none is the default', function (bool $isDefault, array $overrides, ?int $expected) {
    useMoloniSettings(['tax_overrides' => $overrides]);
    $tax = fn (int $id, bool $default) => ['taxId' => $id, 'name' => 'IVA', 'value' => 23, 'fiscalZone' => 'pt', 'type' => 1, 'isDefault' => $default];
    opLedger()->onAnswer(['taxes' => FakeOn::pages([$tax(81, false), $tax(82, $isDefault), ['value' => 6, ...$tax(83, false)], [...$tax(84, true), 'fiscalZone' => 'es']])]);

    $document = Moloni::invoice(opAsk());

    expect(opSent('invoiceCreate')['products'][0]['taxes'][0]['taxId'] ?? null)->toBe($expected)
        ->and($document->status)->toBe($expected === null ? DocumentStatus::Failed : DocumentStatus::Issued);
})->with([[true, [], 82], [false, [], null], [false, ['23' => 81], 81]]);

it('dates a receipt\'s payment when it was made, but not before the invoice', function (string $paidAt, ?string $sent) {
    $invoice = Moloni::invoice(opAsk());
    travelTo(Carbon::parse('2026-05-10 12:00:00'));

    Moloni::receipt(opAsk(), [[$invoice, 12300]], new PaymentData('card', Carbon::parse($paidAt), 12300, 'Ref 1'));

    expect(opSent('receiptCreate')['payments'])->toEqual([['paymentMethodId' => 21, 'value' => 123, 'notes' => 'Ref 1', 'date' => $sent]])
        ->and(opSent('receiptCreate')['date'])->toBe('2026-05-10T12:00:00.000Z')
        ->and(opSent('receiptCreate')['ourReference'])->toStartWith('#RC-');
})->with([
    'between' => ['2026-05-07 09:30:00', '2026-05-07T09:30:00.000Z'],
    'before the invoice' => ['2026-05-01 09:30:00', '2026-05-04T10:01:00.000Z'],
    'future' => ['2026-05-20 09:30:00', '2026-05-10T12:00:00.000Z'],
]);

it('waits to send a credit note while Moloni owes another amount than the package', function () {
    Queue::fake();
    $invoice = Moloni::invoice(opAsk());
    runIssueJob($invoice);
    $receipt = Moloni::receipt(opAsk(), [[$invoice->refresh(), 12000]], new PaymentData('card', now(), 12000));
    $credit = Moloni::creditNote($invoice);
    expect($credit->payload['credit']['applied_cents'] ?? null)->toBe(300);

    // The receipt has not reached Moloni, where the credit note would then take the whole debt.
    expect(catchMoloniException(fn () => runIssueJob($credit))->type)->toBe(FailureType::Transient)
        ->and($credit->fresh()?->status)->toBe(DocumentStatus::Pending)
        ->and(opLedger()->valid(DocumentType::CreditNote))->toBe([]);

    runIssueJob($receipt);
    runIssueJob($credit);

    expect($credit->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and($receipt->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(opLedger()->owed($invoice->document_id))->toBe(0)
        ->and($invoice->outstandingCents())->toBe(0);
});

it('does not credit or convert a document whose lines changed in Moloni', function (DocumentType $type, Closure $change) {
    $order = opAsk();
    $origin = $type === DocumentType::Proforma ? Moloni::proforma($order, 'q') : Moloni::invoice($order);
    $id = (int) $origin->document_id;
    $answer = opLedger();
    $row = null;
    $operation = $type === DocumentType::Proforma ? 'proFormaInvoice' : 'invoice';
    $real = (new ReflectionMethod($answer, 'onRow'))->invoke($answer, $answer->documents[$id]);
    $answer->onAnswer([$operation => FakeOn::node($change($real))]);

    $document = $type === DocumentType::Proforma ? Moloni::convert($origin) : Moloni::creditNote($origin);

    expect($document->status)->toBe(DocumentStatus::Failed)
        ->and($document->error_message)->toContain('no longer matches its lines')
        ->and($answer->inserts)->toBe(1);
})->with([DocumentType::Proforma, DocumentType::Invoice])->with([
    'name' => [fn (array $row) => data_set($row, 'products.0.name', 'Other')],
    'quantity' => [fn (array $row) => data_set($row, 'products.0.qty', 2)],
    'price' => [fn (array $row) => data_set($row, 'products.0.price', 99)],
    'discount' => [fn (array $row) => data_set($row, 'products.0.discount', 10)],
    'document discount' => [fn (array $row) => [...$row, 'globalDiscountValue' => 1]],
    'another calculation mode' => [fn (array $row) => [...$row, 'documentCalculationsMode' => 0]],
]);

it('looks for a receipt by its reference and takes it only with its own invoices and amounts', function (array $settles, DocumentStatus $status) {
    Queue::fake();
    $invoice = Moloni::invoice(opAsk());
    runIssueJob($invoice);
    $other = Moloni::invoice(opAsk());
    runIssueJob($other);
    $receipt = Moloni::receipt(opAsk(), [[$invoice->refresh(), 5000]], new PaymentData('card', now(), 5000));
    $receipt->fill(['status' => DocumentStatus::Unknown, 'insert_sent_at' => now()])->save();
    opLedger()->add(DocumentType::Receipt, $receipt->reference, 5000, (int) $invoice->customer_id, $settles);

    runIssueJob($receipt);

    expect($receipt->fresh()?->status)->toBe($status);
})->with([
    'the same' => [[7001 => 5000], DocumentStatus::Issued],
    'another invoice' => [[7002 => 5000], DocumentStatus::Unknown],
    'other amounts' => [[7001 => 4000, 7002 => 1000], DocumentStatus::Unknown],
]);

it('adopts what cannot be rebuilt as not creditable, with the reason', function (Closure $change, string $reason) {
    $invoice = Moloni::invoice(opAsk());
    $row = (new ReflectionMethod(opLedger(), 'onRow'))->invoke(opLedger(), opLedger()->documents[7001]);
    $invoice->delete();
    opLedger()->onAnswer(['invoice' => FakeOn::node($change($row))]);

    $adopted = Moloni::adopt(DocumentType::Invoice, 7001);

    expect($adopted->payload['adopted'] ?? null)->toMatchArray(['creditable' => false, 'reason' => $reason])
        ->and($adopted->expected_total_cents)->toBe(12300)
        ->and(fn () => Moloni::creditNote($adopted))->toThrow(InvalidArgumentException::class);
})->with([
    [fn (array $row) => [...$row, 'documentCalculationsMode' => 0], 'rounded in another calculation mode'],
    [fn (array $row) => [...$row, 'retentionsValue' => 5], 'has a retentionsValue'],
    [fn (array $row) => [...$row, 'currencyExchange' => ['currencyExchangeId' => 1]], 'has a currencyExchange'],
    [fn (array $row) => data_set($row, 'products.0.price', 99), 'its lines do not add up to its total'],
]);

it('reads the day of an adopted document in Portugal', function () {
    travelTo(Carbon::parse('2026-07-01 23:30:00'));
    Moloni::invoice(opAsk())->delete();

    // Half past midnight in Lisbon.
    expect(Moloni::adopt(DocumentType::Invoice, 7001)->issued_at?->timezone('Europe/Lisbon')->toDateString())->toBe('2026-07-02');
});

it('refuses to adopt a nullified document, or one of another type', function () {
    Moloni::invoice(opAsk())->delete();
    expect(fn () => Moloni::adopt(DocumentType::Receipt, 7001))->toThrow(MoloniException::class, 'Moloni has no document 7001.');

    opLedger()->documents[7001]['cancelled'] = true;
    expect(fn () => Moloni::adopt(DocumentType::Invoice, 7001))->toThrow(MoloniException::class, 'draft or cancelled');
});

it('counts a document as cancelled when Moloni shows it nullified after a lost answer', function () {
    $invoice = Moloni::invoice(opAsk());
    opLedger()->onAnswer(['invoiceNullify' => function () {
        opLedger()->documents[7001]['cancelled'] = true;

        return Http::response('', 502);
    }]);

    expect(Moloni::cancel($invoice, 'Wrong')->status)->toBe(DocumentStatus::Voided);
});

it('gives the bytes of the PDF, and no link', function () {
    Sleep::fake();
    $invoice = Moloni::invoice(opAsk());
    opLedger()->onAnswer(['invoiceGetPDF' => true, 'invoiceGetPDFToken' => FakeOn::node(['path' => '/a/b.pdf', 'token' => 'tok'])]);
    Http::fake(['mediaapi.moloni.org/*' => Http::response('%PDF-1.7 x')]);

    expect(Moloni::pdfBytes($invoice))->toBe('%PDF-1.7 x')
        ->and(catchMoloniException(fn () => Moloni::pdfLink($invoice))->getMessage())->toContain('pdfBytes');
});

it('reports what is wrong with the settings', function () {
    $lists = [
        'companies' => FakeOn::pages([['companyId' => 5, 'name' => 'Acme', 'vat' => '509999999', 'countryId' => 1]]),
        // Only invoices can use series 41.
        'documentSetsForDocument' => fn (array $variables) => FakeOn::node($variables['documentTypeId'] === 1 ? [['documentSetId' => 41, 'name' => 'A']] : [['documentSetId' => 42, 'name' => 'B']]),
        'paymentMethods' => FakeOn::pages([['paymentMethodId' => 21, 'name' => 'Card'], ['paymentMethodId' => 22, 'name' => 'Transfer']]),
        'maturityDates' => FakeOn::pages([['maturityDateId' => 11, 'name' => 'Now', 'days' => 0], ['maturityDateId' => 12, 'name' => '30', 'days' => 30]]),
        'measurementUnits' => FakeOn::pages([['measurementUnitId' => 1, 'name' => 'Unit']]),
        'productCategories' => FakeOn::pages([['productCategoryId' => 7, 'name' => 'Services']]),
        'product' => fn (array $variables) => FakeOn::node($variables['productId'] === 900 ? ['productId' => 900] : null),
    ];
    opLedger()->onAnswer($lists);
    useMoloniSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42], 'default_category_id' => 7, 'default_unit_id' => 1, 'exemption_reasons' => ['eu_business' => 'M07']]);

    expect(app(SettingsCheck::class)->readiness())->toBe([]);
    expect(Artisan::call('moloni:check'))->toBe(0);

    useMoloniSettings([
        'document_sets' => ['invoice' => 42, 'invoice_receipt' => 42, 'receipt' => 41],
        'payment_methods' => ['card' => 29],
        'default_product_id' => 901,
        'exemption_reasons' => ['eu_business' => 'M99'],
        'tax_overrides' => ['23' => 89],
        'fiscal_zone' => 'PT-MA',
    ]);

    expect(app(SettingsCheck::class)->problems())->toBe([
        'The invoice document set 42 does not exist in Moloni.',
        'The receipt document set 41 does not exist in Moloni.',
        'The card payment method 29 does not exist in Moloni.',
        'The tax 89 configured for 23% does not exist in Moloni.',
        'The fiscal zone PT-MA has no taxes in Moloni.',
        'The exemption reason M99 configured for eu_business does not exist in Moloni.',
        'The default product 901 does not exist in Moloni.',
    ])->and(app(Platform::class)->catalogOptions(CatalogList::DocumentSets))->toBe([42 => 'B', 41 => 'A'])
        ->and(app(Platform::class)->catalogOptions(CatalogList::Taxes))->toBe([82 => 'IVA — PT (23%)'])
        ->and(app(Platform::class)->catalogOptions(CatalogList::TaxExemptions))->toBe(['M07' => 'M07 — Isento']);

    config(['moloni.on.api_key' => null]);
    expect(app(SettingsCheck::class)->problems())->toBe(['Could not log in to Moloni: No Moloni ON API key is configured (moloni.on.api_key).']);
});

it('keeps the lists of each platform apart, and reads them again when flushed', function () {
    $platform = app(Platform::class);
    $platform->catalogOptions(CatalogList::Taxes);
    $platform->catalogOptions(CatalogList::Taxes);
    expect(FakeOn::sent('taxes'))->toHaveCount(1);

    $platform->flushCatalog();
    $platform->catalogOptions(CatalogList::Taxes);
    expect(FakeOn::sent('taxes'))->toHaveCount(2);
});

it('announces a document adopted after a lost answer', function () {
    Event::fake([DocumentIssued::class]);
    opLedger()->loseNextAnswer();
    Moloni::reconcile(Moloni::invoice(opAsk()));

    Event::assertDispatchedTimes(DocumentIssued::class, 1);
});

it('fails, never leaving unconfirmed, a credit note worth nothing', function () {
    $invoice = Moloni::invoice(opAsk([new InvoiceLine('Service', 1, '10', 23), new InvoiceLine('Gift', 1, '0', 23)]));

    $credit = Moloni::creditNote($invoice, [new CreditLine(1, 1)]);

    expect($credit->status)->toBe(DocumentStatus::Failed)
        ->and(opLedger()->inserts)->toBe(1);
});

it('flags a credit note that took another amount off the debt than was counted', function () {
    $invoice = Moloni::invoice(opAsk());
    $receipt = Moloni::receipt(opAsk(), [[$invoice, 12000]], new PaymentData('card', now(), 12000));
    // The receipt is nullified between the last check and the insert.
    Http::globalRequestMiddleware(function (RequestInterface $request) use ($receipt) {
        if (str_contains((string) $request->getBody(), 'creditNoteCreate')) {
            opLedger()->documents[(int) $receipt->document_id]['cancelled'] = true;
        }

        return $request;
    });

    $credit = Moloni::creditNote($invoice);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($credit->error_type)->toBe(IssueDocument::TOTAL_MISMATCH)
        ->and($credit->error_message)->toContain('123.00', '3.00');
});

it('never takes a customer whose number differs only in case for the same one', function () {
    $first = Moloni::invoice(opAsk(customer: opCustomer(null, 'aBc', 'Ana', 'Porto')));

    $second = Moloni::invoice(opAsk(customer: opCustomer(null, 'AbC', 'Rui', 'Faro')));

    expect($first->status)->toBe(DocumentStatus::Issued)
        ->and($second->status)->toBe(DocumentStatus::Failed)
        ->and($second->error_message)->toContain('GR26-AbCF already belongs')
        ->and(opLedger()->inserts)->toBe(1)
        ->and(FakeOn::sent('customerUpdate'))->toBe([]);
});

it('does not update a customer found by VAT number whose number differs in case', function () {
    opLedger()->customers[390] = ['id' => 390, 'number' => 'gr26-acme', 'name' => 'Old name', 'vat' => '509999999'];

    expect(Moloni::invoice(opAsk())->customer_id)->toBe(390)
        ->and(FakeOn::sent('customerUpdate'))->toBe([]);
});

it('flags a credit note found after a lost answer that took another amount off the debt', function (int $applied, ?string $error) {
    $invoice = Moloni::invoice(opAsk());
    opLedger()->loseNextAnswer();
    $credit = Moloni::creditNote($invoice);
    opLedger()->documents[7002]['settles'][7001]['applied'] = $applied;

    Moloni::reconcile($credit);

    expect($credit->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($credit->error_type)->toBe($error);
})->with([[12300, null], [300, IssueDocument::TOTAL_MISMATCH]]);

it('takes a document without VAT number for its own only with its customer number', function (string $number, DocumentStatus $status) {
    opLedger()->customers[390] = ['id' => 390, 'number' => $number, 'name' => 'Ana', 'vat' => null];
    opLedger()->add(DocumentType::Invoice, '#ORDER-1', 12300, 390);

    expect(Moloni::invoice(opAsk(customer: opCustomer(null)))->status)->toBe($status);
})->with([['GR26-ACMEF', DocumentStatus::Issued], ['GR26-OTHERF', DocumentStatus::Unknown]]);

it('finds a lost document without VAT number again in the next year', function () {
    travelTo(Carbon::parse('2026-12-31 22:00:00'));
    opLedger()->loseNextAnswer();
    $lost = Moloni::invoice(opAsk(customer: opCustomer(null)));
    travelTo(Carbon::parse('2027-01-01 10:00:00'));

    $reissued = Moloni::reissue($lost)->refresh();

    expect($reissued->status)->toBe(DocumentStatus::Issued)
        ->and($reissued->document_id)->toBe(7001)
        ->and(opLedger()->inserts)->toBe(1);
});

it('reads the companies again for another API key', function () {
    $platform = app(Platform::class);
    opLedger()->onAnswer(['companies' => FakeOn::pages([['companyId' => 5, 'name' => 'First', 'vat' => null, 'countryId' => 1]])]);
    expect($platform->catalogOptions(CatalogList::Companies))->toBe([5 => 'First']);

    opLedger()->onAnswer(['companies' => FakeOn::pages([['companyId' => 6, 'name' => 'Second', 'vat' => null, 'countryId' => 1]])]);
    config(['moloni.on.api_key' => 'apik:78:other-secret']);

    expect($platform->catalogOptions(CatalogList::Companies))->toBe([6 => 'Second']);
});
