<?php

use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Noop\Moloni\Data\CreditLine;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Filament\Actions\CancelDocumentAction;
use Noop\Moloni\Filament\Actions\ConvertProformaAction;
use Noop\Moloni\Filament\Actions\CreditNoteAction;
use Noop\Moloni\Filament\Actions\DownloadPdfAction;
use Noop\Moloni\Filament\Actions\ReconcileDocumentAction;
use Noop\Moloni\Filament\Actions\ReissueDocumentAction;
use Noop\Moloni\Filament\Actions\RetryDocumentAction;
use Noop\Moloni\Filament\Pages\ManageMoloniSettings;
use Noop\Moloni\Filament\Resources\InvoiceDocuments\InvoiceDocumentResource;
use Noop\Moloni\Filament\Resources\InvoiceDocuments\Pages\ListInvoiceDocuments;
use Noop\Moloni\Filament\Resources\InvoiceDocuments\Pages\ViewInvoiceDocument;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Tests\Fixtures\DocumentActionsComponent;
use Noop\Moloni\Tests\Fixtures\On\FakeOn;
use Noop\Moloni\Tests\Fixtures\Order;
use Noop\Moloni\Tests\Fixtures\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    actingAs(User::create(['name' => 'Ana', 'email' => 'ana@example.test', 'password' => 'secret']));
});

function grantMoloniPermission(): void
{
    Gate::define('manage moloni', fn () => true);
}

/**
 * An issued invoice for a new order (Moloni company 5, id 8001, number GR/8, total 123.00).
 *
 * @param  array<string, mixed>  $attributes
 */
function issuedInvoice(array $attributes = []): InvoiceDocument
{
    $order = Order::create(['customer_vat' => '509999999']);

    return InvoiceDocument::factory()->issued()->create([
        'invoiceable_type' => $order->getMorphClass(),
        'invoiceable_id' => $order->id,
        'company_id' => 5,
        'document_set_id' => 41,
        'document_id' => 8001,
        'document_number' => 'GR/8',
        'reference' => '#ORDER-'.$order->id,
        'customer_id' => 301,
        'customer_vat' => '509999999',
        'payload' => ['invoice' => (new InvoiceData(
            new CustomerData('C1', '509999999', 'Acme Lda', null, null, null, null),
            [new InvoiceLine('Consulting', 1, '100', 23)],
        ))->toArray(), 'due_in_days' => 0],
        ...$attributes,
    ]);
}

it('forbids the settings page and the resource without the permission', function () {
    $document = InvoiceDocument::factory()->issued()->create();

    get(ManageMoloniSettings::getUrl())->assertForbidden();
    get(InvoiceDocumentResource::getUrl('index'))->assertForbidden();
    get(InvoiceDocumentResource::getUrl('view', ['record' => $document]))->assertForbidden();

    grantMoloniPermission();
    get(InvoiceDocumentResource::getUrl('index'))->assertOk()->assertSee($document->reference);

    // An unset permission grants nothing, whatever the Gate says about the default name.
    config(['moloni.permissions.manage' => null]);
    get(InvoiceDocumentResource::getUrl('index'))->assertForbidden();

    Gate::define('administer moloni', fn () => true);
    config(['moloni.permissions.full_admin' => 'administer moloni']);
    get(InvoiceDocumentResource::getUrl('view', ['record' => $document]))->assertOk();
});

it('lists the documents read-only, filtered by type and status', function () {
    grantMoloniPermission();
    $invoice = issuedInvoice();
    $failed = InvoiceDocument::factory()->failed()->create(['error_message' => 'Rejected by Moloni.']);
    $proforma = InvoiceDocument::factory()->proforma()->issued()->create();

    Livewire::test(ListInvoiceDocuments::class)
        ->assertCanSeeTableRecords([$invoice, $failed, $proforma])
        ->assertSee('Rejected by Moloni.')
        ->filterTable('type', DocumentType::Proforma->value)
        ->assertCanSeeTableRecords([$proforma])
        ->assertCanNotSeeTableRecords([$invoice, $failed])
        ->resetTableFilters()
        ->filterTable('status', DocumentStatus::Failed->value)
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$invoice, $proforma]);

    expect(InvoiceDocumentResource::canCreate())->toBeFalse()
        ->and(InvoiceDocumentResource::canEdit($invoice))->toBeFalse()
        ->and(InvoiceDocumentResource::canDelete($invoice))->toBeFalse();
});

it('shows the type and status labels, the status colour and the filter options', function () {
    grantMoloniPermission();
    $proforma = InvoiceDocument::factory()->proforma()->unknown()->create();
    $invoiceReceipt = InvoiceDocument::factory()->failed()->create(['type' => DocumentType::InvoiceReceipt]);

    $list = Livewire::test(ListInvoiceDocuments::class)
        ->assertTableColumnFormattedStateSet('type', 'Pro forma invoice', $proforma)
        ->assertTableColumnFormattedStateSet('type', 'Invoice receipt', $invoiceReceipt)
        ->assertTableColumnFormattedStateSet('status', 'Awaiting confirmation', $proforma);

    $page = $list->instance();
    assert($page instanceof ListInvoiceDocuments);
    $status = $page->getTable()->getColumn('status');
    $typeFilter = $page->getTable()->getFilter('type');
    $statusFilter = $page->getTable()->getFilter('status');
    assert($status instanceof TextColumn && $typeFilter instanceof SelectFilter && $statusFilter instanceof SelectFilter);
    expect($status->record($proforma)->getColor(DocumentStatus::Unknown))->toBe('warning')
        ->and($status->record($invoiceReceipt)->getColor(DocumentStatus::Failed))->toBe('danger')
        ->and($typeFilter->getOptions())->toBe(collect(DocumentType::cases())->mapWithKeys(fn (DocumentType $type) => [$type->value => $type->getLabel()])->all())
        ->and($statusFilter->getOptions())->toBe(collect(DocumentStatus::cases())->mapWithKeys(fn (DocumentStatus $status) => [$status->value => $status->getLabel()])->all())
        ->and($typeFilter->getOptions()['proforma'] ?? null)->toBe('Pro forma invoice')
        ->and($statusFilter->getOptions()['unknown'] ?? null)->toBe('Awaiting confirmation');

    $view = Livewire::test(ViewInvoiceDocument::class, ['record' => $proforma->getKey()])
        ->assertSee('Pro forma invoice')
        ->assertSee('Awaiting confirmation');

    $page = $view->instance();
    assert($page instanceof ViewInvoiceDocument);
    $entry = function (string $name) use ($page): TextEntry {
        $entry = $page->getSchema('infolist')?->getComponent(fn ($component): bool => $component instanceof TextEntry && $component->getName() === $name);
        assert($entry instanceof TextEntry);

        return $entry;
    };
    expect($entry('type')->formatState(DocumentType::Proforma))->toBe('Pro forma invoice')
        ->and($entry('status')->formatState(DocumentStatus::Unknown))->toBe('Awaiting confirmation')
        ->and($entry('status')->getColor(DocumentStatus::Unknown))->toBe('warning');
});

it('shows retry only on failed documents and dispatches the job', function () {
    grantMoloniPermission();
    Queue::fake();
    $failed = InvoiceDocument::factory()->failed()->create();
    $issued = issuedInvoice();

    Livewire::test(ListInvoiceDocuments::class)
        ->assertActionHidden(TestAction::make('retry')->table($issued))
        ->callAction(TestAction::make('retry')->table($failed))
        ->assertNotified(__('The document was sent to Moloni again.'));

    expect($failed->fresh()?->status)->toBe(DocumentStatus::Pending);
    Queue::assertPushed(IssueDocument::class, 1);
});

it('shows what the manager refuses as a notification', function () {
    grantMoloniPermission();
    Queue::fake();
    $failed = InvoiceDocument::factory()->failed()->create();
    $lock = IssueDocument::lockFor($failed);
    $lock->get();

    Livewire::test(ListInvoiceDocuments::class)
        ->callAction(TestAction::make('retry')->table($failed))
        ->assertNotified(__('The document :reference is being processed; try again in a moment.', ['reference' => $failed->reference]));

    $lock->release();
    expect($failed->fresh()?->status)->toBe(DocumentStatus::Failed);
    Queue::assertNothingPushed();
});

it('shows each action only where the manager accepts it', function () {
    grantMoloniPermission();
    $invoice = issuedInvoice();
    $unknownInvoice = issuedInvoice(['status' => DocumentStatus::Unknown, 'document_id' => null, 'document_number' => null]);
    $unknownReceipt = InvoiceDocument::factory()->receipt()->unknown()->create();
    $proforma = InvoiceDocument::factory()->proforma()->issued()->create();
    $receipt = InvoiceDocument::factory()->receipt()->issued()->create();
    $pending = InvoiceDocument::factory()->create();
    // Reissued: still valid in Moloni, so it can be cancelled or credited there.
    $superseded = issuedInvoice(['status' => DocumentStatus::Superseded, 'document_id' => 8002]);
    // Reissued while unconfirmed: nothing of it is known in Moloni.
    $supersededUnknown = issuedInvoice(['status' => DocumentStatus::Superseded, 'document_id' => null, 'document_number' => null]);
    // Adopted with Moloni::adoptKnown(): read-only.
    $known = issuedInvoice(['document_id' => 8003, 'payload' => ['adopted' => ['source' => 'known', 'creditable' => false]]]);

    $visible = [
        'retry' => [],
        'reissue' => [$invoice, $unknownInvoice],
        'reconcile' => [$unknownInvoice, $unknownReceipt],
        'convert' => [$proforma],
        'creditNote' => [$invoice, $superseded],
        'cancel' => [$invoice, $proforma, $receipt, $superseded],
        'downloadPdf' => [$invoice, $proforma, $receipt],
    ];
    $all = [$invoice, $unknownInvoice, $unknownReceipt, $proforma, $receipt, $pending, $superseded, $supersededUnknown, $known];
    $component = Livewire::test(ListInvoiceDocuments::class);

    foreach ($visible as $name => $documents) {
        foreach ($all as $document) {
            in_array($document, $documents, true)
                ? $component->assertActionVisible(TestAction::make($name)->table($document))
                : $component->assertActionHidden(TestAction::make($name)->table($document));
        }
    }
});

it('hides the credit note action once live credit notes cover every line', function () {
    grantMoloniPermission();
    $fake = Moloni::fake();
    $invoice = issuedInvoice(['company_id' => 1, 'payload' => ['invoice' => (new InvoiceData(
        new CustomerData('C1', '509999999', 'Acme Lda', null, null, null, null),
        [new InvoiceLine('Consulting', 2, '100', 23)],
    ))->toArray(), 'due_in_days' => 0]]);

    $fake->creditNote($invoice, [new CreditLine(0, 1)]);
    Livewire::test(ListInvoiceDocuments::class)
        ->assertActionVisible(TestAction::make('creditNote')->table($invoice));

    $fake->creditNote($invoice);
    Livewire::test(ListInvoiceDocuments::class)
        ->assertActionHidden(TestAction::make('creditNote')->table($invoice));
});

it('requires a reason to reissue an issued document', function () {
    grantMoloniPermission();
    Moloni::fake();
    $document = Moloni::invoice(Order::create(['customer_vat' => '509999999']));

    Livewire::test(ViewInvoiceDocument::class, ['record' => $document->getKey()])
        ->callAction('reissue', ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued);

    Livewire::test(ViewInvoiceDocument::class, ['record' => $document->getKey()])
        ->callAction('reissue', ['reason' => 'Wrong billing address'])
        ->assertHasNoActionErrors()
        ->assertNotified(__('A new document was requested in place of this one.'));

    $old = $document->fresh();
    expect($old?->status)->toBe(DocumentStatus::Superseded)
        ->and($old?->payload['reissue']['reason'] ?? null)->toBe('Wrong billing address')
        ->and(InvoiceDocument::query()->where('status', DocumentStatus::Issued)->whereKeyNot($document->getKey())->count())->toBe(1);
});

it('reissues an unconfirmed document without a reason', function () {
    grantMoloniPermission();
    $fake = Moloni::fake();
    $document = $fake->failNext(FailureType::Unknown)->invoice(Order::create(['customer_vat' => '509999999']));

    Livewire::test(ViewInvoiceDocument::class, ['record' => $document->getKey()])
        ->assertActionVisible('reconcile')
        ->callAction('reissue')
        ->assertHasNoActionErrors();

    expect($document->fresh()?->status)->toBe(DocumentStatus::Superseded);
});

it('reconciles an unconfirmed document', function () {
    grantMoloniPermission();
    Queue::fake();
    $document = InvoiceDocument::factory()->receipt()->unknown()->create();

    Livewire::test(ViewInvoiceDocument::class, ['record' => $document->getKey()])
        ->callAction('reconcile')
        ->assertNotified(__('Moloni is being checked for this document again.'));

    Queue::assertPushed(IssueDocument::class, 1);
});

it('converts an issued pro-forma into an invoice-receipt paid in full', function () {
    grantMoloniPermission();
    $fake = Moloni::fake();
    $proforma = $fake->proforma(Order::create(['customer_vat' => '509999999']), 'quote-1');
    // The form offers the payment methods configured in the settings.
    MoloniSettings::fake(['payment_methods' => ['transfer' => 22]]);

    Livewire::test(ViewInvoiceDocument::class, ['record' => $proforma->getKey()])
        ->callAction('convert', ['type' => DocumentType::InvoiceReceipt->value, 'payment_method' => 'transfer'])
        ->assertHasNoActionErrors()
        ->assertNotified(__('The pro-forma is being converted.'));

    $fake->assertIssued(DocumentType::InvoiceReceipt, fn (InvoiceDocument $document) => $document->reference === $proforma->reference
        && data_get($document->payload, 'payment.method') === 'transfer'
        && data_get($document->payload, 'payment.amountCents') === $proforma->expected_total_cents);
});

it('records one credit note when the same form is submitted twice', function () {
    grantMoloniPermission();
    $fake = Moloni::fake();
    $document = $fake->invoice(Order::create(['customer_vat' => '509999999']));

    // The second form is opened before the first is submitted: once nothing is left the action is hidden.
    $second = Livewire::test(ViewInvoiceDocument::class, ['record' => $document->getKey()])->mountAction('creditNote');
    expect($second->instance()->mountedActions[0]['data']['idempotency_key'] ?? null)->toMatch('/^[0-9a-f-]{36}$/');

    Livewire::test(ViewInvoiceDocument::class, ['record' => $document->getKey()])
        ->callAction('creditNote', ['idempotency_key' => 'form-1', 'reason' => 'Returned goods'])
        ->assertHasNoActionErrors();
    $second->set('mountedActions.0.data.idempotency_key', 'form-1')->callMountedAction();

    expect(InvoiceDocument::query()->where('type', DocumentType::CreditNote)->sole()->payload['invoice']['notes'] ?? null)->toBe('Returned goods');
});

it('offers a full credit note when Moloni refuses the cancellation', function () {
    grantMoloniPermission();
    Queue::fake();
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'credit_note' => 44]]);
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/documentCancel/*' => ['valid' => 0, 'message' => [['code' => '10 associated_id', 'description' => 'The associated document is not valid.']]],
        '*/documents/getOne/*' => moloniDocumentRow(['document_id' => 8001, 'status' => 1]),
    ]);
    $document = issuedInvoice();

    $component = Livewire::test(ListInvoiceDocuments::class)
        ->callAction(TestAction::make('cancel')->table($document), ['reason' => 'Order cancelled'])
        ->assertNotified(__('Moloni refused to cancel :document: :reason', ['document' => 'GR/8', 'reason' => 'The associated document is not valid.']))
        ->assertActionMounted(TestAction::make('creditNote')->table($document));
    $key = $component->instance()->mountedActions[0]['data']['idempotency_key'] ?? null;
    expect($key)->toBeString()->toMatch('/^[0-9a-f-]{36}$/');

    $component->callMountedAction()
        ->assertNotified(__('A credit note was requested for this document.'));

    // The credit note was requested under the key generated when its form opened.
    $credit = InvoiceDocument::query()->where('type', DocumentType::CreditNote)->sole();
    expect(Moloni::creditNote($document, null, (string) $key)->is($credit))->toBeTrue()
        ->and(InvoiceDocument::query()->where('type', DocumentType::CreditNote)->count())->toBe(1)
        ->and($document->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and($credit->status)->toBe(DocumentStatus::Pending);
    Queue::assertPushed(IssueDocument::class, 1);
});

it('cancels a receipt from the table, then the invoice it settled', function () {
    grantMoloniPermission();
    useIssueSettings();
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/documentCancel/*' => ['valid' => 1],
    ]);
    $invoice = issuedInvoice();
    $receipt = InvoiceDocument::factory()->receipt()->issued()->create(['company_id' => 5, 'document_id' => 9001, 'document_number' => 'RG/1', 'expected_total_cents' => 12300]);
    InvoiceDocumentLink::create(['document_id' => $receipt->id, 'associated_document_id' => $invoice->id, 'amount_cents' => 12300]);

    // The invoice is refused while its receipt is live, without offering a credit note.
    Livewire::test(ListInvoiceDocuments::class)
        ->callAction(TestAction::make('cancel')->table($invoice), ['reason' => 'Order cancelled'])
        ->assertNotified(__('Cannot cancel :document while other documents depend on it: :dependants. Cancel them first or issue a credit note.', ['document' => 'GR/8', 'dependants' => DocumentType::Receipt->getLabel().' RG/1']))
        ->assertActionNotMounted(TestAction::make('creditNote')->table($invoice));
    expect($invoice->fresh()?->status)->toBe(DocumentStatus::Issued);

    Livewire::test(ListInvoiceDocuments::class)
        ->callAction(TestAction::make('cancel')->table($receipt), ['reason' => 'Paid by mistake'])
        ->assertHasNoActionErrors()
        ->assertNotified(__('The document was cancelled in Moloni.'))
        ->callAction(TestAction::make('cancel')->table($invoice), ['reason' => 'Order cancelled'])
        ->assertHasNoActionErrors()
        ->assertNotified(__('The document was cancelled in Moloni.'));

    expect($receipt->fresh()?->status)->toBe(DocumentStatus::Voided)
        ->and($invoice->fresh()?->status)->toBe(DocumentStatus::Voided)
        ->and(collect(moloniRequests('documents/documentCancel'))->map(fn (Request $request) => $request['document_id'])->all())->toBe([9001, 8001]);
});

it('offers no credit note when Moloni refuses to cancel a receipt', function () {
    grantMoloniPermission();
    useIssueSettings();
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/documentCancel/*' => ['valid' => 0, 'message' => [['code' => '1 document', 'description' => 'The document cannot be cancelled.']]],
        '*/documents/getOne/*' => moloniDocumentRow(['document_id' => 9001, 'status' => 1]),
    ]);
    $receipt = InvoiceDocument::factory()->receipt()->issued()->create(['company_id' => 5, 'document_id' => 9001, 'document_number' => 'RG/1']);

    Livewire::test(ListInvoiceDocuments::class)
        ->callAction(TestAction::make('cancel')->table($receipt), ['reason' => 'Paid by mistake'])
        ->assertNotified(__('Moloni refused to cancel :document: :reason', ['document' => 'RG/1', 'reason' => 'The document cannot be cancelled.']))
        ->assertActionNotMounted(TestAction::make('creditNote')->table($receipt));

    expect($receipt->fresh()?->status)->toBe(DocumentStatus::Issued);
});

it('offers a full credit note when Moloni refuses to cancel a superseded invoice', function () {
    grantMoloniPermission();
    Queue::fake();
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'credit_note' => 44]]);
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/documentCancel/*' => ['valid' => 0, 'message' => [['code' => '10 associated_id', 'description' => 'The associated document is not valid.']]],
        '*/documents/getOne/*' => moloniDocumentRow(['document_id' => 8001, 'status' => 1]),
    ]);
    $document = issuedInvoice(['status' => DocumentStatus::Superseded]);

    Livewire::test(ListInvoiceDocuments::class)
        ->callAction(TestAction::make('cancel')->table($document), ['reason' => 'Reissued by mistake'])
        ->assertActionMounted(TestAction::make('creditNote')->table($document))
        ->callMountedAction()
        ->assertNotified(__('A credit note was requested for this document.'));

    expect(InvoiceDocument::query()->where('type', DocumentType::CreditNote)->sole()->links()->sole()->associated_document_id)->toBe($document->id);
});

it('cancels an issued document outside any database transaction', function () {
    grantMoloniPermission();
    useIssueSettings();
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/documentCancel/*' => ['valid' => 1],
    ]);
    $document = issuedInvoice();
    // A host panel with ->databaseTransactions() wraps every action in one; cancel() refuses that.
    $restore = Action::configureUsing(fn (Action $action) => $action->databaseTransaction());

    try {
        expect(CancelDocumentAction::make()->hasDatabaseTransactions())->toBeFalse();

        Livewire::test(ListInvoiceDocuments::class)
            ->callAction(TestAction::make('cancel')->table($document), ['reason' => 'Order cancelled'])
            ->assertHasNoActionErrors()
            ->assertNotified(__('The document was cancelled in Moloni.'));
    } finally {
        $restore();
    }

    expect($document->fresh()?->status)->toBe(DocumentStatus::Voided);
});

it('links the download action to the panel route, opened in a new tab, without asking Moloni first', function () {
    grantMoloniPermission();
    Http::fake();
    $document = issuedInvoice();

    Livewire::test(ListInvoiceDocuments::class)
        ->assertActionHasUrl(TestAction::make('downloadPdf')->table($document), url("admin/moloni/documents/{$document->getKey()}/pdf"))
        ->assertActionShouldOpenUrlInNewTab(TestAction::make('downloadPdf')->table($document));

    Http::assertNothingSent();
});

it('redirects the PDF route to the link Moloni gives for that document at request time', function () {
    grantMoloniPermission();
    useIssueSettings();
    Http::preventStrayRequests();
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/getPDFLink/*' => fn (Request $request) => Http::response(['url' => 'https://moloni.example.test/pdf/'.$request['document_id']]),
    ]);
    issuedInvoice();
    $document = issuedInvoice(['document_id' => 8002, 'document_number' => 'GR/9']);

    get(route('filament.admin.moloni.documents.pdf', ['document' => $document]))
        ->assertRedirect('https://moloni.example.test/pdf/8002');

    expect(json_encode($document->fresh()?->toArray()))->not->toContain('moloni.example.test');
});

it('serves the bytes of the PDF where the platform gives no link', function () {
    grantMoloniPermission();
    useIssueSettings();
    config(['moloni.platform' => 'on']);
    FakeOn::answers(['invoiceGetPDF' => true, 'invoiceGetPDFToken' => FakeOn::node(['path' => '/a/b.pdf', 'token' => 'secret-token'])]);
    Http::fake(['mediaapi.moloni.org/*' => Http::response('%PDF-1.7 x')]);
    $document = issuedInvoice(['platform' => 'on']);

    $response = get(route('filament.admin.moloni.documents.pdf', ['document' => $document]))
        ->assertOk()
        ->assertContent('%PDF-1.7 x')
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and((string) $response->headers)->not->toContain('secret-token');
});

it('forbids the PDF route without the permission', function () {
    Http::fake();
    $document = issuedInvoice();

    get(route('filament.admin.moloni.documents.pdf', ['document' => $document]))->assertForbidden();

    Http::assertNothingSent();
});

it('hides the cancel action from a user without the permission outside the resource', function () {
    useIssueSettings();
    Http::fake();
    $document = issuedInvoice();

    // Mounting and submitting it by hand, as a crafted Livewire request would, does nothing.
    $component = Livewire::test(DocumentActionsComponent::class, ['document' => $document])
        ->assertActionHidden('cancel')
        ->call('mountAction', 'cancel')
        ->set('mountedActions.0.data.reason', 'Order cancelled')
        ->call('callMountedAction');

    expect($component->instance()->mountedActions[0] ?? null)->toBeNull()
        ->and($document->fresh()?->status)->toBe(DocumentStatus::Issued);
    Http::assertNothingSent();

    grantMoloniPermission();
    Livewire::test(DocumentActionsComponent::class, ['document' => $document])
        ->assertActionVisible('cancel');
});

it('keeps every action usable outside the resource', function () {
    foreach ([RetryDocumentAction::class, ReissueDocumentAction::class, ReconcileDocumentAction::class, ConvertProformaAction::class, CreditNoteAction::class, CancelDocumentAction::class, DownloadPdfAction::class] as $action) {
        expect($action::make())->toBeInstanceOf(Action::class)
            ->and($action::make()->hasDatabaseTransactions())->toBeFalse();
    }
});
