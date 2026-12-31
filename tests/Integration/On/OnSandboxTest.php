<?php

/*
 * The Moloni ON client, and the package on it, against the real API in a Moloni ON test company. Excluded from the
 * default run; run it with:
 *
 *     MOLONI_SANDBOX_ENV=/path/to/.env.sandbox vendor/bin/pest --group=sandbox tests/Integration/On
 *
 * MOLONI_ON_API_KEY and MOLONI_ON_SANDBOX_COMPANY_ID come from the environment or from that file
 * (default: .env.sandbox in the repository root, git-ignored). Without both, every test is skipped.
 *
 * Every run issues real, irreversible documents (about thirty) in that company, in the default
 * series, dated now, for a fictitious customer. Never use a company that communicates with the tax
 * authority.
 */

use Dotenv\Dotenv;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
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
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\On\Data\Company;
use Noop\Moloni\On\Data\Country;
use Noop\Moloni\On\Data\CustomerInput;
use Noop\Moloni\On\Data\DocumentInput;
use Noop\Moloni\On\Data\DocumentLine;
use Noop\Moloni\On\Data\LineInput;
use Noop\Moloni\On\Data\MaturityDate;
use Noop\Moloni\On\Data\PaymentInput;
use Noop\Moloni\On\Data\ProductInput;
use Noop\Moloni\On\Data\ReceiptInput;
use Noop\Moloni\On\OnClient;
use Noop\Moloni\On\OnConnector;
use Noop\Moloni\On\OnCustomers;
use Noop\Moloni\On\OnDocumentType;
use Noop\Moloni\Settings\SettingsCheck;
use Noop\Moloni\Tests\Fixtures\Order;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

const ON_SANDBOX_CUSTOMER = 'SBX-DOCS';

const ON_SANDBOX_PRODUCT = 'SBX-SERVICE';

beforeEach(function () {
    $companyId = onSandboxCompanyId();
    config(['moloni.on.api_key' => onSandboxValue('MOLONI_ON_API_KEY')]);

    // Last line of defence: no mutation leaves for another company.
    Event::listen(RequestSending::class, function (RequestSending $event) use ($companyId) {
        if ($event->request->url() !== OnConnector::URL) {
            return;
        }

        $body = json_decode($event->request->body(), true, flags: JSON_THROW_ON_ERROR);

        if (! str_starts_with($body['query'], 'query') && ($body['variables']['companyId'] ?? null) !== $companyId) {
            throw new RuntimeException('Blocked a Moloni ON mutation for another company.');
        }
    });
});

function onSandboxValue(string $name): string
{
    $value = getenv($name);

    // phpunit.xml.dist pins credentials to "(null)", so that no ordinary test finds them.
    if (! is_string($value) || in_array($value, ['', '(null)'], true)) {
        $path = getenv('MOLONI_SANDBOX_ENV') ?: dirname(__DIR__, 3).'/.env.sandbox';
        $value = is_file($path) ? (Dotenv::parse((string) file_get_contents($path))[$name] ?? null) : null;
    }

    return is_string($value) ? trim($value) : '';
}

function onSandboxCompanyId(): int
{
    $companyId = onSandboxValue('MOLONI_ON_SANDBOX_COMPANY_ID');

    if ($companyId === '' || onSandboxValue('MOLONI_ON_API_KEY') === '') {
        Assert::markTestSkipped('No Moloni ON test company (set MOLONI_ON_API_KEY and MOLONI_ON_SANDBOX_COMPANY_ID).');
    }

    return ctype_digit($companyId) ? (int) $companyId : Assert::fail('MOLONI_ON_SANDBOX_COMPANY_ID must be a positive integer.');
}

function onSandbox(): OnClient
{
    return new OnClient(new OnConnector, onSandboxCompanyId(...));
}

function onSandboxReference(): string
{
    return 'SBX-'.now()->format('ymdHis').'-'.Str::random(4);
}

function onSandboxCustomerId(): int
{
    return onSandbox()->customersByNumber(ON_SANDBOX_CUSTOMER)[0]->id
        ?? onSandbox()->createCustomer(new CustomerInput(ON_SANDBOX_CUSTOMER, 'Cliente de Teste', 1, 1, address: 'Rua de Teste 1', zipCode: '1000-001', city: 'Lisboa'));
}

function onSandboxProductId(): int
{
    return onSandbox()->productsByReference(ON_SANDBOX_PRODUCT)[0]->id
        ?? onSandbox()->createProduct(new ProductInput(ON_SANDBOX_PRODUCT, 'Serviço de teste', '10', onSandbox()->measurementUnits()[0]->id, onSandbox()->productCategories()[0]->id, onSandboxTaxId(23)));
}

function onSandboxTaxId(float $rate): int
{
    return onSandbox()->taxes('PT', $rate)[0]->id ?? Assert::fail("The test company has no PT tax of {$rate}%.");
}

function onSandboxPayment(int $cents): PaymentInput
{
    return new PaymentInput(onSandbox()->paymentMethods()[0]->id, $cents);
}

/**
 * The package as an application configured for the test company uses it. Every reference is new, so
 * no document of an earlier run is ever taken for one of this run.
 */
function onSandboxPackage(): void
{
    config(['moloni.platform' => 'on', 'moloni.prefix' => 'SBX', 'moloni.customer_updates' => 'own', 'moloni.queue_connection' => 'sync', 'app.timezone' => 'UTC']);
    $client = onSandbox();
    $dueToday = collect($client->maturityDates())->first(fn (MaturityDate $date) => $date->days === 0) ?? Assert::fail('The test company has no maturity date of 0 days.');

    useMoloniSettings([
        'company_id' => onSandboxCompanyId(),
        'document_sets' => array_map(fn (DocumentType $type) => $client->documentSets($type)[0]->id, array_column(DocumentType::cases(), null, 'value')),
        'payment_methods' => ['card' => $client->paymentMethods()[0]->id],
        'maturity_dates' => [0 => $dueToday->id],
        'default_category_id' => $client->productCategories()[0]->id,
        'default_unit_id' => $client->measurementUnits()[0]->id,
        'default_product_id' => null,
        // The test company may have several taxes of a rate.
        'tax_overrides' => ['23' => onSandboxTaxId(23), '13' => onSandboxTaxId(13)],
        'exemption_reasons' => ['eu_business' => 'M07'],
        'fiscal_zone' => 'PT',
    ]);

    $run = onSandboxReference();
    Order::$referenceUsing = fn (Order $order) => "{$run}-{$order->id}";
    Order::$invoiceDataUsing = fn () => new InvoiceData(
        new CustomerData('DOCS', null, 'Cliente de Teste', null, 'Rua de Teste 1', '1000-001', 'Lisboa'),
        [
            new InvoiceLine('Linha A', 12, '34.279', 13, reference: ON_SANDBOX_PRODUCT),
            new InvoiceLine('Linha B', 0.333, '8.13008', 23, reference: ON_SANDBOX_PRODUCT, summary: 'Resumo'),
            new InvoiceLine('Linha C', 1, '5.005', 0, 'M07', reference: ON_SANDBOX_PRODUCT),
        ],
    );
}

function onSandboxOrder(): Order
{
    return Order::create(['customer_vat' => '']);
}

function onSandboxPaid(int $cents): PaymentData
{
    return new PaymentData('card', now(), $cents, 'Teste');
}

/** What the document still owes in Moloni, in cents. */
function onSandboxOwed(InvoiceDocument $document): ?int
{
    return onSandbox()->document($document->type, (int) $document->document_id)->header->outstandingCents;
}

/**
 * @param  list<LineInput>|null  $lines  Default: lines whose classic total differs, and an exempt one.
 */
function onSandboxDocument(DocumentType $type, ?array $lines = null): DocumentInput
{
    $productId = onSandboxProductId();

    return new DocumentInput(
        onSandbox()->documentSets($type)[0]->id,
        onSandboxCustomerId(),
        onSandboxReference(),
        $lines ?? [
            new LineInput($productId, 'Linha A', 12, '34.279', 13, onSandboxTaxId(13)),
            new LineInput($productId, 'Linha B', 0.333, '8.13008', 23, onSandboxTaxId(23), summary: 'Resumo'),
            new LineInput($productId, 'Linha C', 1, '5.005', 0, exemptionReason: 'M07'),
        ],
        now()->addDays(30)->format('Y-m-d'),
        onSandbox()->maturityDates()[0]->id,
    );
}

/**
 * The lines that convert a pro-forma whole.
 *
 * @return list<LineInput>
 */
function onSandboxLinesFrom(int $proformaId): array
{
    return array_map(fn (DocumentLine $line) => new LineInput(
        $line->productId, $line->name, $line->quantity, $line->unitNetPrice, $line->taxes[0]->rate ?? 0.0, $line->taxes[0]->taxId ?? null,
        $line->taxes === [] ? $line->exemptionReason : null, $line->summary, $proformaId, $line->id,
    ), onSandbox()->document(DocumentType::Proforma, $proformaId)->lines);
}

it('reads the lists for the settings', function () {
    $client = onSandbox();

    expect(array_map(fn (Company $company) => $company->id, $client->companies()))->toContain(onSandboxCompanyId())
        ->and(count($client->countries()))->toBeGreaterThan(200)
        ->and(array_values(array_filter($client->countries(), fn (Country $country) => $country->iso === 'PT')))->toHaveCount(1)
        ->and(array_column($client->languages(), 'iso'))->toContain('PT')
        ->and(array_column($client->exemptionReasons('PT'), 'code'))->toContain('M07', 'M99')
        ->and(array_map(fn (MaturityDate $date) => $date->days, $client->maturityDates()))->toContain(0)
        ->and($client->paymentMethods())->not->toBeEmpty()
        ->and($client->measurementUnits())->not->toBeEmpty()
        ->and($client->productCategories())->not->toBeEmpty()
        ->and($client->taxes('PT', 23))->not->toBeEmpty();

    foreach (DocumentType::cases() as $type) {
        expect($client->documentSets($type))->not->toBeEmpty();
    }
});

it('creates, finds and updates a customer', function () {
    $number = 'SBX'.now()->format('ymdHis');
    // Nine digits starting with 0 are nobody's tax number.
    $vat = '0'.random_int(10000000, 99999999);
    $id = onSandbox()->createCustomer(new CustomerInput($number, 'Cliente Criado', 1, 1, $vat));

    onSandbox()->updateCustomer($id, new CustomerInput($number, 'Cliente Atualizado', 1, 1, $vat, city: 'Porto'));
    $found = onSandbox()->customersByVat($vat);

    expect($found)->toHaveCount(1)
        ->and([$found[0]->id, $found[0]->number, $found[0]->name, $found[0]->city])->toBe([$id, $number, 'Cliente Atualizado', 'Porto'])
        ->and(onSandbox()->customersByNumber(strtolower($number))[0]->id)->toBe($id)
        ->and(catchMoloniException(fn () => onSandbox()->createCustomer(new CustomerInput($number, 'Repetido', 1, 1)))->type)->toBe(FailureType::Validation);
});

it('issues an invoice, settles part of it, nullifies the receipt and fetches the PDF', function () {
    $client = onSandbox();
    $input = onSandboxDocument(DocumentType::Invoice);
    $id = $client->createInvoice($input);
    $found = $client->findByReference($input->reference);
    $document = $client->document(DocumentType::Invoice, $id);

    expect(array_column($found, 'id'))->toBe([$id])
        ->and($found[0])->toEqual($document->header)
        ->and([$document->header->customerNumber, $document->dueDate])->toBe([ON_SANDBOX_CUSTOMER, $input->dueDate])
        ->and($document->header->isClosed)->toBeTrue()
        ->and($document->header->calculationsMode)->toBe(1)
        ->and($document->header->totalCents)->toBe($input->amounts()->totalCents())
        ->and($document->netCents)->toBe($input->amounts()->netCents)
        ->and($document->taxCents)->toBe($input->amounts()->taxCents)
        ->and($client->findByReference(strtolower($input->reference)))->toBe([]);

    foreach ($input->lines as $index => $line) {
        $read = $document->lines[$index];

        expect([$read->name, $read->summary, $read->quantity, (float) $read->unitNetPrice, $read->exemptionReason])
            ->toBe([$line->name, $line->summary, $line->quantity, (float) $line->unitNetPrice, $line->exemptionReason])
            ->and($read->taxes[0]->taxId ?? null)->toBe($line->taxId);
    }

    $receipt = new ReceiptInput($client->documentSets(DocumentType::Receipt)[0]->id, $input->customerId, onSandboxReference(), [$id => 1000], onSandboxPayment(1000));
    $receiptId = $client->createReceipt($receipt);
    $settled = $client->document(DocumentType::Invoice, $id);

    expect(array_column($client->findByReference($receipt->reference), 'id'))->toBe([$receiptId])
        ->and($client->document(DocumentType::Receipt, $receiptId)->origins[0]->documentId)->toBe($id)
        ->and($settled->header->settledCents)->toBe(1000)
        ->and($settled->header->outstandingCents)->toBe($input->amounts()->totalCents() - 1000)
        ->and([$settled->dependants[0]->documentId, $settled->dependants[0]->appliedCents])->toBe([$receiptId, 1000])
        ->and(catchMoloniException(fn () => $client->nullify(DocumentType::Invoice, $id, 'Teste'))->type)->toBe(FailureType::Validation);

    $client->nullify(DocumentType::Receipt, $receiptId, 'Teste');

    expect($client->document(DocumentType::Receipt, $receiptId)->header->isNullified)->toBeTrue()
        ->and($client->document(DocumentType::Invoice, $id)->header->settledCents)->toBe(0)
        ->and(catchMoloniException(fn () => $client->nullify(DocumentType::Receipt, $receiptId, 'Teste'))->type)->toBe(FailureType::Validation)
        ->and($client->pdf(DocumentType::Invoice, $id))->toStartWith('%PDF-');
});

it('issues an invoice-receipt and credits part of it', function () {
    $client = onSandbox();
    $input = onSandboxDocument(DocumentType::InvoiceReceipt);
    $id = $client->createInvoiceReceipt($input, onSandboxPayment($input->amounts()->totalCents()));
    $origin = $client->document(DocumentType::InvoiceReceipt, $id);
    $line = $origin->lines[0];

    expect($origin->header->totalCents)->toBe($input->amounts()->totalCents());

    $credit = onSandboxDocument(DocumentType::CreditNote, [
        new LineInput($line->productId, $line->name, 5, $line->unitNetPrice, $line->taxes[0]->rate, $line->taxes[0]->taxId, originDocumentId: $id, originLineId: $line->id),
    ]);
    $creditId = $client->createCreditNote($credit);
    $note = $client->document(DocumentType::CreditNote, $creditId);

    expect($note->header->totalCents)->toBe($credit->amounts()->totalCents())
        ->and($note->origins[0]->valueCents)->toBe($credit->amounts()->totalCents())
        ->and($note->lines[0]->originLineId)->toBe($line->id)
        ->and(array_column($client->document(DocumentType::InvoiceReceipt, $id)->dependants, 'documentId'))->toBe([$creditId])
        // Five of the twelve units are credited: eight more are one too many.
        ->and(catchMoloniException(fn () => $client->createCreditNote(onSandboxDocument(DocumentType::CreditNote, [
            new LineInput($line->productId, $line->name, 8, $line->unitNetPrice, $line->taxes[0]->rate, $line->taxes[0]->taxId, originDocumentId: $id, originLineId: $line->id),
        ])))->type)->toBe(FailureType::Validation);
});

it('converts a pro-forma once', function () {
    $client = onSandbox();
    $id = $client->createProforma(onSandboxDocument(DocumentType::Proforma));
    $lines = onSandboxLinesFrom($id);
    $invoiceId = $client->createInvoice(onSandboxDocument(DocumentType::Invoice, $lines));

    expect($client->document(DocumentType::Invoice, $invoiceId)->origins[0]->documentId)->toBe($id)
        ->and($client->document(DocumentType::Proforma, $id)->header->outstandingCents)->toBe(0)
        ->and(catchMoloniException(fn () => $client->createInvoice(onSandboxDocument(DocumentType::Invoice, $lines)))->type)->toBe(FailureType::Validation);
});

it('converts a pro-forma to an invoice-receipt', function () {
    $client = onSandbox();
    $id = $client->createProforma(onSandboxDocument(DocumentType::Proforma));
    $input = onSandboxDocument(DocumentType::InvoiceReceipt, onSandboxLinesFrom($id));
    $receiptId = $client->createInvoiceReceipt($input, onSandboxPayment($input->amounts()->totalCents()));
    $document = $client->document(DocumentType::InvoiceReceipt, $receiptId);

    expect([$document->origins[0]->documentId, $document->origins[0]->valueCents])->toBe([$id, $input->amounts()->totalCents()])
        ->and($document->header->totalCents)->toBe($input->amounts()->totalCents())
        ->and($client->document(DocumentType::Proforma, $id)->header->outstandingCents)->toBe(0);
});

it('is refused as another type, an unknown document or a bad key', function () {
    expect(catchMoloniException(fn () => onSandbox()->document(DocumentType::Invoice, 1))->type)->toBe(FailureType::Validation)
        ->and(catchMoloniException(fn () => onSandbox()->nullify(DocumentType::Invoice, 1, 'Teste'))->type)->toBe(FailureType::Validation)
        ->and(catchMoloniException(fn () => onSandbox()->pdf(DocumentType::Invoice, 1))->type)->toBe(FailureType::Validation);

    config(['moloni.on.api_key' => 'apik:0:not-a-key']);

    expect(catchMoloniException(fn () => onSandbox()->companies())->type)->toBe(FailureType::Authentication);
});

it('offers valid settings to the package', function () {
    onSandboxPackage();

    expect(app(SettingsCheck::class)->readiness())->toBe([]);

    foreach (CatalogList::cases() as $list) {
        expect(app(Platform::class)->catalogOptions($list))->not->toBeEmpty();
    }
});

it('issues, settles in part, credits and cancels through the package', function () {
    onSandboxPackage();
    $invoice = Moloni::invoice(onSandboxOrder());
    $total = (int) $invoice->expected_total_cents;

    expect($invoice->status)->toBe(DocumentStatus::Issued)
        ->and($invoice->error_type)->toBeNull()
        ->and($invoice->document_number)->not->toBeNull()
        ->and(onSandboxOwed($invoice))->toBe($total);

    $receipt = Moloni::receipt(onSandboxOrder(), [[$invoice, 40000]], onSandboxPaid(40000));

    expect($receipt->status)->toBe(DocumentStatus::Issued)
        ->and($receipt->error_type)->toBeNull()
        ->and(onSandboxOwed($invoice))->toBe($invoice->outstandingCents())->toBe($total - 40000);

    // Worth more than what is left to pay.
    $credit = Moloni::creditNote($invoice, [new CreditLine(0, 5)]);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($credit->error_type)->toBeNull()
        ->and($credit->expected_total_cents)->toBe(19368)
        ->and(onSandboxOwed($invoice))->toBe($invoice->outstandingCents())->toBe(0);

    Moloni::cancel($receipt, 'Teste');

    expect($receipt->status)->toBe(DocumentStatus::Voided)
        ->and(onSandboxOwed($invoice))->toBe($invoice->outstandingCents())
        ->and(Moloni::pdfBytes($invoice))->toStartWith('%PDF-');
});

it('settles two invoices with one receipt through the package', function () {
    onSandboxPackage();
    // Not a final consumer; nine digits starting with 0 are nobody's tax number.
    Order::$invoiceDataUsing = fn () => new InvoiceData(
        new CustomerData('JOINT', '012345678', 'Empresa de Teste', null, null, null, null),
        [new InvoiceLine('Linha A', 3, '33.335', 23, reference: ON_SANDBOX_PRODUCT)],
    );
    $first = Moloni::invoice(onSandboxOrder());
    $second = Moloni::invoice(onSandboxOrder());

    $receipt = Moloni::receipt(onSandboxOrder(), [[$first, (int) $first->expected_total_cents], [$second, 1000]], onSandboxPaid($first->expected_total_cents + 1000));

    expect($receipt->status)->toBe(DocumentStatus::Issued)
        ->and($first->customer_id)->toBe($second->customer_id)
        ->and(onSandboxOwed($first))->toBe(0)
        ->and(onSandboxOwed($second))->toBe($second->outstandingCents())->toBe($second->expected_total_cents - 1000);
});

it('converts a pro-forma and credits the invoice-receipt whole through the package', function () {
    onSandboxPackage();
    $proforma = Moloni::proforma(onSandboxOrder(), 'quote');
    $receipt = Moloni::convert($proforma, onSandboxPaid((int) $proforma->expected_total_cents));
    $credit = Moloni::creditNote($receipt);

    foreach ([$proforma, $receipt, $credit] as $document) {
        expect($document->status)->toBe(DocumentStatus::Issued)
            ->and($document->error_type)->toBeNull();
    }

    expect($credit->expected_total_cents)->toBe($receipt->expected_total_cents)
        ->and(onSandboxOwed($proforma))->toBe(0);
});

it('finds the document whose answer was lost, through the package', function (DocumentType $type) {
    onSandboxPackage();
    $invoice = $type === DocumentType::Invoice ? null : Moloni::invoice(onSandboxOrder());
    $lost = false;
    // Moloni applies the insert; the application sees a gateway error.
    Http::globalResponseMiddleware(function (ResponseInterface $response) use (&$lost, $type) {
        $isInsert = str_contains((string) $response->getBody(), '"'.OnDocumentType::operation($type).'Create"');
        $response->getBody()->rewind();

        if ($lost || ! $isInsert) {
            return $response;
        }

        $lost = true;

        return new Response(502);
    });

    $document = match (true) {
        $invoice === null => Moloni::invoice(onSandboxOrder()),
        $type === DocumentType::CreditNote => Moloni::creditNote($invoice, [new CreditLine(0, 5)]),
        default => Moloni::receipt(onSandboxOrder(), [[$invoice, 1000]], onSandboxPaid(1000)),
    };
    expect($document->status)->toBe(DocumentStatus::Unknown)
        ->and($document->document_id)->toBeNull();

    Moloni::reconcile($document);
    $document->refresh();

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->error_type)->toBeNull()
        ->and(array_column(onSandbox()->findByReference($document->reference), 'id'))->toBe([$document->document_id]);
})->with([DocumentType::Invoice, DocumentType::Receipt, DocumentType::CreditNote]);

it('refuses a final consumer whose number differs only in case from another one', function () {
    onSandboxPackage();
    $key = 'c'.now()->format('ymdHis');
    $customer = fn (string $key) => new CustomerData($key, null, 'Cliente de Teste', null, null, null, null);
    $first = app(OnCustomers::class)->resolve($customer($key));

    expect(app(OnCustomers::class)->resolve($customer($key))->id)->toBe($first->id)
        ->and(catchMoloniException(fn () => app(OnCustomers::class)->resolve($customer(strtoupper($key))))->type)->toBe(FailureType::Validation);
});

it('adopts documents through the package and credits them', function () {
    onSandboxPackage();
    $issued = Moloni::invoice(onSandboxOrder());
    $receipt = Moloni::receipt(onSandboxOrder(), [[$issued, 1000]], onSandboxPaid(1000));
    [$invoiceId, $receiptId] = [(int) $issued->document_id, (int) $receipt->document_id];
    InvoiceDocumentLink::query()->delete();
    InvoiceDocument::query()->delete();

    $invoice = Moloni::adopt(DocumentType::Invoice, $invoiceId);
    expect($invoice->unadoptedDependantIds())->toBe([$receiptId]);
    Moloni::adopt(DocumentType::Receipt, $receiptId);

    expect($invoice->expected_total_cents)->toBe($issued->expected_total_cents)
        ->and($invoice->outstandingCents())->toBe(onSandboxOwed($invoice))
        ->and($invoice->adoptionGapCents())->toBe(0);

    $credit = Moloni::creditNote($invoice, [new CreditLine(1, 0.333)]);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($credit->error_type)->toBeNull()
        ->and(onSandboxOwed($invoice))->toBe($invoice->outstandingCents());
});

it('keeps the name of a line as it was sent, which credit notes compare', function () {
    onSandboxPackage();
    Order::$invoiceDataUsing = fn () => new InvoiceData(
        new CustomerData('DOCS', null, 'Cliente de Teste', null, 'Rua de Teste 1', '1000-001', 'Lisboa'),
        [new InvoiceLine("  Linha <b>&amp; \"ç\"</b>  à\tprova 🧾 ", 1, '10', 23, reference: ON_SANDBOX_PRODUCT)],
    );
    $credit = Moloni::creditNote(Moloni::invoice(onSandboxOrder()));

    expect($credit->error_message)->toBeNull()
        ->and($credit->status)->toBe(DocumentStatus::Issued);
});
