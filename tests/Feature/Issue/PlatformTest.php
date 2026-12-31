<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Tests\Fixtures\Order;

beforeEach(function () {
    app()->setLocale('en');
    useIssueSettings(['document_sets' => ['proforma' => 40, 'invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43, 'credit_note' => 44]]);
    Http::preventStrayRequests();
});

// The rollback after each test restores the old unique index, which rows of two platforms cannot satisfy.
afterEach(fn () => InvoiceDocument::query()->delete());

/**
 * A document of another platform, with the company and ids a classic one could have.
 *
 * @param  array<string, mixed>  $attributes
 */
function platformOther(DocumentType $type = DocumentType::Invoice, array $attributes = []): InvoiceDocument
{
    $order = Order::create(['customer_vat' => '509999999']);

    return InvoiceDocument::factory()->for($order, 'invoiceable')->issued()->create([
        'platform' => 'on',
        'type' => $type,
        'company_id' => 5,
        'document_id' => 7001,
        'document_number' => 'ON/1',
        'customer_id' => 301,
        'customer_vat' => '509999999',
        'expected_total_cents' => 12300,
        'payload' => ['invoice' => $order->toInvoiceData()->toArray()],
        ...$attributes,
    ]);
}

it('issues through classic unless configured otherwise', function () {
    fakeMoloniIssuing();

    $document = Moloni::invoice(Order::create(['customer_vat' => '509999999']));

    expect(config('moloni.platform'))->toBe('classic')
        ->and(app(Platform::class))->toBeInstanceOf(ClassicPlatform::class)
        ->and($document->fresh()?->platform)->toBe('classic')
        ->and($document->status)->toBe(DocumentStatus::Issued);
});

it('uses classic with a configuration cached before the platform existed', function () {
    config(['moloni' => array_diff_key((array) config('moloni'), ['platform' => true])]);

    expect(app(Platform::class))->toBeInstanceOf(ClassicPlatform::class);
});

it('refuses a platform it does not support, recording nothing', function (mixed $platform) {
    config(['moloni.platform' => $platform]);

    $e = catchMoloniException(fn () => Moloni::invoice(Order::create(['customer_vat' => '509999999'])));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toContain('is not supported (moloni.platform)')
        ->and(InvoiceDocument::query()->count())->toBe(0);
})->with(['ON', 'Classic', '']);

it('refuses to act on a document of another platform, without calling Moloni', function (DocumentType $type, DocumentStatus $status, Closure $act) {
    Http::fake();
    $document = platformOther($type, ['status' => $status]);
    $before = $document->fresh()?->getAttributes();

    $e = catchMoloniException(fn () => $act($document));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toBe('The document ON/1 belongs to another Moloni platform (on), so the package cannot act on it.')
        ->and($document->fresh()?->getAttributes())->toBe($before)
        ->and(InvoiceDocument::query()->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'receipt' => [DocumentType::Invoice, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::receipt(Order::create(), [[$document, 1000]], new PaymentData('transfer', now(), 1000))],
    'credit note' => [DocumentType::Invoice, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::creditNote($document)],
    'cancel' => [DocumentType::Invoice, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::cancel($document, 'Wrong')],
    'PDF link' => [DocumentType::Invoice, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::pdfLink($document)],
    'PDF bytes' => [DocumentType::Invoice, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::pdfBytes($document)],
    'reissue' => [DocumentType::Invoice, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::reissue($document)],
    'convert' => [DocumentType::Proforma, DocumentStatus::Issued, fn (InvoiceDocument $document) => Moloni::convert($document)],
    'reconcile' => [DocumentType::Invoice, DocumentStatus::Unknown, fn (InvoiceDocument $document) => Moloni::reconcile($document)],
    'retry' => [DocumentType::Invoice, DocumentStatus::Failed, fn (InvoiceDocument $document) => Moloni::retry($document)],
]);

it('refuses to adopt a receipt settling a document of another platform', function () {
    $invoice = platformOther(attributes: ['payload' => ['adopted' => ['source' => 'known', 'creditable' => false]]]);

    expect(fn () => Moloni::adoptKnown(new KnownDocument(DocumentType::Receipt, 9001, 5, 'RC/1', 'RC/1', 1000, '509999999', Carbon::parse('2026-04-20'), [[$invoice, 1000]])))
        ->toThrow(MoloniException::class, 'belongs to another Moloni platform (on)');
});

it('never looks for, or sends, a queued document of another platform', function (DocumentStatus $status, DocumentStatus $expected) {
    Http::fake();
    $document = platformOther(attributes: ['status' => $status, 'document_id' => null, 'document_number' => null, 'issued_at' => null]);

    runIssueJob($document);

    expect($document->fresh()?->status)->toBe($expected)
        ->and($document->fresh()?->error_type)->toBe(IssueDocument::PLATFORM_CHANGED);
    Http::assertNothingSent();
})->with([
    'pending' => [DocumentStatus::Pending, DocumentStatus::Failed],
    'issuing' => [DocumentStatus::Issuing, DocumentStatus::Unknown],
    'unknown' => [DocumentStatus::Unknown, DocumentStatus::Unknown],
]);

it('only skips the read-back of a document of another platform', function () {
    Http::fake();
    $document = platformOther(attributes: ['error_type' => IssueDocument::READBACK_FAILED]);

    runIssueJob($document);

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and($document->fresh()?->error_type)->toBe(IssueDocument::READBACK_FAILED);
    Http::assertNothingSent();
});

it('adopts a document whose company and id another platform also has', function () {
    $other = platformOther();
    $known = new KnownDocument(DocumentType::Invoice, 7001, 5, '#LEGACY', 'GR/8', 12300, '509999999', Carbon::parse('2026-04-20'));

    $adopted = Moloni::adoptKnown($known);

    expect($adopted->id)->not->toBe($other->id)
        ->and($adopted->platform)->toBe('classic')
        ->and($adopted->operation_key)->toBe('adopt:5:7001')
        ->and(Moloni::adoptKnown($known)->id)->toBe($adopted->id);
});

it('reconciles with a document whose id is only recorded on another platform', function () {
    platformOther();
    $order = Order::create(['customer_vat' => '509999999']);
    fakeMoloniIssuing(['*/invoices/getAll/*' => [moloniDocumentRow(['document_set_id' => 41, 'our_reference' => '#ORDER-'.$order->id])]]);

    $document = Moloni::invoice($order);

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->document_id)->toBe(7001)
        ->and(moloniRequests('invoices/insert'))->toHaveCount(0);
});

it('lists a dependant recorded only on another platform as not adopted', function () {
    $invoice = InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 5, 'payload' => ['adopted' => ['source' => 'moloni', 'reverse_document_ids' => [7001]]]]);
    platformOther(DocumentType::Receipt);

    expect($invoice->unadoptedDependantIds())->toBe([7001]);
});

it('acts on a document loaded without its platform', function () {
    fakeMoloniIssuing(['*/documents/getPDFLink/*' => ['url' => 'https://www.moloni.pt/downloads/index.php?action=getDownload&h=abc&d=7001']]);
    $document = InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 5, 'document_id' => 7001]);
    $other = platformOther();
    $columns = ['id', 'status', 'reference', 'document_id', 'document_number', 'company_id', 'type'];

    expect(Moloni::pdfLink(InvoiceDocument::query()->select($columns)->findOrFail($document->id)))->toContain('d=7001')
        ->and(fn () => Moloni::pdfLink(InvoiceDocument::query()->select($columns)->findOrFail($other->id)))
        ->toThrow(MoloniException::class, 'belongs to another Moloni platform (on)');
});

it('leaves a queued document as it is until the platform migration has run', function (DocumentStatus $status) {
    Http::fake();
    Event::fake([DocumentFailed::class]);
    $document = InvoiceDocument::factory()->for(Order::create(), 'invoiceable')->create(['status' => $status, 'company_id' => 5]);
    /** @var callable(): void $down */
    $down = [require __DIR__.'/../../../database/migrations/2026_12_31_000001_add_platform_to_invoice_documents_table.php', 'down'];
    /** @var callable(): void $up */
    $up = [require __DIR__.'/../../../database/migrations/2026_12_31_000001_add_platform_to_invoice_documents_table.php', 'up'];
    $down();

    try {
        expect(fn () => runIssueJob($document))->toThrow(LogicException::class, 'run the migrations of laravel-moloni')
            ->and($document->fresh()?->status)->toBe($status)
            ->and($document->fresh()?->error_type)->toBeNull();
    } finally {
        $up();
    }

    Http::assertNothingSent();
    Event::assertNotDispatched(DocumentFailed::class);
})->with(['pending' => DocumentStatus::Pending, 'issuing' => DocumentStatus::Issuing]);

it('still reads the number and status of a document whose total is malformed', function () {
    fakeMoloniIssuing(['*/documents/getOne/*' => moloniDocumentRow(['status' => 2, 'net_value' => '123.00 '])]);

    $remote = app(Platform::class)->document(DocumentType::Invoice, 7001);

    expect($remote->number)->toBe('GR/8')
        ->and($remote->totalCents)->toBeNull()
        ->and($remote->cancelled)->toBeTrue();
});
