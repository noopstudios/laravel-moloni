<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\CreditLine;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Jobs\IssueDocument;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\On\OnPlatform;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Tests\Fixtures\FakeLedger;
use Noop\Moloni\Tests\Fixtures\Order;

use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

// What must hold whatever the platform, where a mistake costs money.

beforeEach(function () {
    app()->setLocale('en');
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
});

/** An order of 123.00 with VAT: two lines, 50.00 × 1 and 25.00 × 2. */
function psOrder(string $vat = '509999999', string $key = 'ACME'): Order
{
    Order::$invoiceDataUsing = fn (Order $order) => new InvoiceData(
        new CustomerData($key, $order->customer_vat === '' ? null : $order->customer_vat, 'Acme Lda', null, null, null, null),
        [new InvoiceLine('Consulting', 1, '50', 23), new InvoiceLine('Support', 2, '25', 23)],
    );

    return Order::create(['customer_vat' => $vat]);
}

function psPayment(int $cents): PaymentData
{
    return new PaymentData('card', Carbon::now(), $cents);
}

/** The seconds the job was released for; null when it was not. */
function psReleasedFor(IssueDocument $job): ?int
{
    return $job->job instanceof FakeJob && $job->job->isReleased() ? (int) $job->job->releaseDelay : null;
}

/** Runs the document's job until it is settled, waiting for what it is released for. */
function psRun(InvoiceDocument $document): InvoiceDocument
{
    for ($run = 1; $run <= 3; $run++) {
        $delay = psReleasedFor(runIssueJob($document));

        if ($delay === null) {
            break;
        }

        travel($delay)->seconds();
    }

    return $document->refresh();
}

it('issues an invoice once, however many times it is asked for', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $order = psOrder();

    $document = Moloni::invoice($order, 30);
    Moloni::invoice($order, 30);

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->platform)->toBe($platform)
        ->and($document->expected_total_cents)->toBe(12300)
        ->and($document->error_type)->toBeNull()
        ->and($document->document_number)->toBe('S/1')
        ->and($document->due_at?->toDateString())->toBe('2026-06-03')
        ->and($ledger->inserts)->toBe(1)
        ->and($ledger->owed($document->document_id))->toBe(12300)
        ->and($document->outstandingCents())->toBe(12300);
})->with(FakeLedger::platforms());

it('issues an invoice-receipt that owes nothing', function (string $platform) {
    $ledger = FakeLedger::open($platform);

    $document = Moloni::invoiceReceipt(psOrder(), psPayment(12300));

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->error_type)->toBeNull()
        ->and($ledger->valid(DocumentType::InvoiceReceipt)[0]['total'])->toBe(12300);
})->with(FakeLedger::platforms());

it('expects the total the platform computes', function (string $platform, int $total) {
    $ledger = FakeLedger::open($platform);
    $order = psOrder();
    // 0.014 + 23% is 0.01722: classic rounds 0.01 and 0.00, Moloni ON the whole line to 0.02.
    Order::$invoiceDataUsing = fn () => new InvoiceData(
        new CustomerData('ACME', '509999999', 'Acme Lda', null, null, null, null),
        [new InvoiceLine('A', 1, '0.014', 23), new InvoiceLine('B', 1, '0.014', 23), new InvoiceLine('C', 1, '0.11', 23), new InvoiceLine('D', 3, '8.13008', 23)],
    );

    $document = Moloni::invoice($order);

    expect($document->expected_total_cents)->toBe($total)
        ->and($document->error_type)->toBeNull()
        ->and($ledger->documents[(int) $document->document_id]['total'])->toBe($total);
})->with(['classic' => ['classic', 3016], 'on' => ['on', 3018]]);

it('adopts the document whose answer was lost, never sending it twice', function (string $platform, DocumentType $type) {
    $ledger = FakeLedger::open($platform);
    $invoice = $type === DocumentType::Receipt || $type === DocumentType::CreditNote ? Moloni::invoice(psOrder()) : null;
    $sent = $ledger->inserts;
    $ledger->loseNextAnswer();

    $document = match ($type) {
        DocumentType::Proforma => Moloni::proforma(psOrder(), 'quote-1'),
        DocumentType::Invoice => Moloni::invoice(psOrder()),
        DocumentType::InvoiceReceipt => Moloni::invoiceReceipt(psOrder(), psPayment(12300)),
        DocumentType::Receipt => Moloni::receipt(psOrder(), [[$invoice, 5000]], psPayment(5000)),
        DocumentType::CreditNote => Moloni::creditNote($invoice, [new CreditLine(1, 1)]),
    };

    expect($document->status)->toBe(DocumentStatus::Unknown)
        ->and($document->error_type)->toBe(FailureType::Unknown->value);

    Moloni::reconcile($document);

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->document_id)->toBe($ledger->valid($type)[0]['id'])
        ->and($ledger->inserts)->toBe($sent + 1)
        ->and($ledger->valid($type))->toHaveCount(1);
})->with(FakeLedger::platforms())->with(DocumentType::cases());

it('sends again a document that never arrived, once', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextRequest();
    $document = Moloni::invoice(psOrder());
    expect($document->status)->toBe(DocumentStatus::Unknown);

    Queue::fake();
    Moloni::reconcile($document);
    psRun($document);

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->inserts)->toBe(2)
        ->and($ledger->valid(DocumentType::Invoice))->toHaveCount(1);
})->with(FakeLedger::platforms());

it('does not duplicate an insert that lands after its answer was given up on', function (string $platform, bool $reissue) {
    $ledger = FakeLedger::open($platform);
    $ledger->delayNextInsert();
    $order = psOrder();
    $document = Moloni::invoice($order);
    Queue::fake();
    travel(20)->seconds();
    $reissue ? $document = Moloni::reissue($document) : Moloni::reconcile($document);

    $delay = psReleasedFor(runIssueJob($document));
    expect($ledger->inserts)->toBe(1)
        ->and($delay)->toBe(280);

    $ledger->land();
    travel((int) $delay)->seconds();
    psRun($document);

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->inserts)->toBe(1)
        ->and($ledger->valid(DocumentType::Invoice))->toHaveCount(1);
    // Classic shows, or refuses, a document as soon as its insert ends, so it never waits.
})->with(['on' => ['on']])->with(['reconciled' => [false], 'reissued' => [true]]);

it('settles an invoice in parts, never beyond what it owes', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $order = psOrder();
    $invoice = Moloni::invoice($order);

    Moloni::receipt($order, [[$invoice, 5000]], psPayment(5000), 'pay-1');
    Moloni::receipt($order, [[$invoice, 5000]], psPayment(5000), 'pay-1');

    expect($invoice->outstandingCents())->toBe(7300)
        ->and($ledger->owed($invoice->document_id))->toBe(7300)
        ->and($ledger->valid(DocumentType::Receipt))->toHaveCount(1)
        ->and(fn () => Moloni::receipt(psOrder(), [[$invoice, 7301]], psPayment(7301)))->toThrow(InvalidArgumentException::class);

    Moloni::receipt(psOrder(), [[$invoice, 7300]], psPayment(7300));

    expect($invoice->outstandingCents())->toBe(0)
        ->and($ledger->owed($invoice->document_id))->toBe(0);
})->with(FakeLedger::platforms());

it('settles several invoices of one customer with one receipt', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $first = Moloni::invoice(psOrder());
    $second = Moloni::invoice(psOrder());

    $receipt = Moloni::receipt(psOrder(), [[$first, 12300], [$second, 2300]], psPayment(14600));

    expect($receipt->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->customers)->toHaveCount(1)
        ->and([$ledger->owed($first->document_id), $ledger->owed($second->document_id)])->toBe([0, 10000])
        ->and([$first->outstandingCents(), $second->outstandingCents()])->toBe([0, 10000])
        ->and(InvoiceDocument::query()->openForVat('PT 509 999 999')->pluck('id')->all())->toBe([$second->id]);
})->with(FakeLedger::platforms());

it('credits an invoice for what it still owes', function (string $platform, int $paid, int $owed) {
    $ledger = FakeLedger::open($platform);
    $invoice = Moloni::invoice(psOrder());
    $receipt = $paid > 0 ? Moloni::receipt(psOrder(), [[$invoice, $paid]], psPayment($paid)) : null;

    // One of the two units of "Support": 25.00 + VAT.
    $credit = Moloni::creditNote($invoice, [new CreditLine(1, 1)]);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($credit->error_type)->toBeNull()
        ->and($credit->expected_total_cents)->toBe(3075)
        ->and($ledger->valid(DocumentType::CreditNote)[0]['total'])->toBe(3075)
        ->and($invoice->outstandingCents())->toBe($owed)
        ->and($ledger->owed($invoice->document_id))->toBe($owed);

    if ($receipt !== null) {
        // Money given back: the debt returns, less what the credit note took.
        Moloni::cancel($receipt, 'Returned');

        expect($ledger->owed($invoice->document_id))->toBe($invoice->outstandingCents())
            ->and($invoice->outstandingCents())->toBe($owed + $paid);
    }
})->with(FakeLedger::platforms())->with([
    'unpaid' => [0, 9225],
    'paid in part' => [5000, 4225],
    'almost paid' => [12000, 0],
    'paid' => [12300, 0],
]);

it('credits an invoice-receipt whole, once', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $document = Moloni::invoiceReceipt(psOrder(), psPayment(12300));

    $credit = Moloni::creditNote($document);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->valid(DocumentType::CreditNote)[0]['total'])->toBe(12300)
        ->and(fn () => Moloni::creditNote($document))->toThrow(InvalidArgumentException::class);
})->with(FakeLedger::platforms());

it('converts a pro-forma once', function (string $platform, bool $paid) {
    $ledger = FakeLedger::open($platform);
    $proforma = Moloni::proforma(psOrder(), 'quote-1');

    $document = Moloni::convert($proforma, $paid ? psPayment(12300) : null);
    Moloni::convert($proforma, $paid ? psPayment(12300) : null);

    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->error_type)->toBeNull()
        ->and($ledger->inserts)->toBe(2)
        ->and($ledger->owed($proforma->document_id))->toBe(0);
})->with(FakeLedger::platforms())->with(['invoice' => [false], 'invoice-receipt' => [true]]);

it('cancels a document only while nothing depends on it, also in Moloni', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $invoice = Moloni::invoice(psOrder());
    $ledger->add(DocumentType::Receipt, 'outside', 1000, (int) $invoice->customer_id, [(int) $invoice->document_id => 1000]);

    expect(fn () => Moloni::cancel($invoice, 'Wrong'))->toThrow(MoloniException::class, 'Moloni refused to cancel S/1');

    $ledger->documents[7002]['cancelled'] = true;
    Moloni::cancel($invoice, 'Wrong');

    expect($invoice->status)->toBe(DocumentStatus::Voided)
        ->and($ledger->valid(DocumentType::Invoice))->toBe([]);
})->with(FakeLedger::platforms());

it('adopts an invoice and its receipt and credit note with the debt Moloni shows', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $issued = Moloni::invoice(psOrder());
    Moloni::receipt(psOrder(), [[$issued, 5000]], psPayment(5000));
    Moloni::creditNote($issued, [new CreditLine(1, 1)]);
    // The rows are lost; Moloni has the documents.
    InvoiceDocumentLink::query()->delete();
    InvoiceDocument::query()->delete();

    $invoice = Moloni::adopt(DocumentType::Invoice, 7001, psOrder());
    expect($invoice->adoptionGapCents())->toBe(8075)
        ->and($invoice->unadoptedDependantIds())->toBe([7002, 7003]);

    Moloni::adopt(DocumentType::Receipt, 7002);
    Moloni::adopt(DocumentType::CreditNote, 7003);

    expect($invoice->issued_at?->timezone('Europe/Lisbon')->toDateString())->toBe('2026-05-04')
        ->and($invoice->expected_total_cents)->toBe(12300)
        ->and($invoice->adoptionGapCents())->toBe(0)
        ->and($invoice->unadoptedDependantIds())->toBe([])
        ->and($invoice->outstandingCents())->toBe($ledger->owed(7001))->toBe(4225);

    $credit = Moloni::creditNote($invoice);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($credit->expected_total_cents)->toBe(9225)
        ->and($invoice->outstandingCents())->toBe($ledger->owed(7001))->toBe(0);
})->with(FakeLedger::platforms());

it('does not take another document with the reference for a lost one', function (string $platform, string $vat, int $total) {
    $ledger = FakeLedger::open($platform);
    $ledger->customers[390] = ['id' => 390, 'number' => 'OTHER', 'name' => 'Other', 'vat' => $vat];
    $ledger->add(DocumentType::Invoice, '#ORDER-1', $total, 390);

    $document = Moloni::invoice(psOrder());

    expect($document->status)->toBe(DocumentStatus::Unknown)
        ->and($document->error_type)->toBe('ambiguous_reconciliation')
        ->and($ledger->inserts)->toBe(0);
})->with(FakeLedger::platforms())->with([
    'another customer' => ['501111111', 12300],
    'another total' => ['509999999', 12299],
]);

it('never merges final consumers, nor settles their invoices together', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $first = Moloni::invoice(psOrder('', 'ANA'));
    $second = Moloni::invoice(psOrder('999999990', 'RUI'));

    expect($first->customer_id)->not->toBe($second->customer_id)
        ->and($first->customer_vat)->toBeNull()
        ->and($second->customer_vat)->toBeNull()
        ->and($ledger->customers)->toHaveCount(2)
        ->and(fn () => Moloni::receipt(psOrder(), [[$first, 100], [$second, 100]], psPayment(200)))->toThrow(InvalidArgumentException::class)
        ->and(InvoiceDocument::query()->openForVat('999999990')->count())->toBe(0);
})->with(FakeLedger::platforms());

it('never acts on the documents of the other platform', function (string $platform) {
    FakeLedger::open($platform);
    $invoice = Moloni::invoice(psOrder());
    $lost = Moloni::invoice(psOrder());
    $lost->fill(['status' => DocumentStatus::Unknown, 'document_id' => null])->save();
    config(['moloni.platform' => $platform === 'on' ? 'classic' : 'on']);

    foreach ([
        fn () => Moloni::receipt(psOrder(), [[$invoice, 100]], psPayment(100)),
        fn () => Moloni::creditNote($invoice),
        fn () => Moloni::cancel($invoice, 'Wrong'),
        fn () => Moloni::reissue($invoice),
        fn () => Moloni::pdfBytes($invoice),
        fn () => Moloni::reconcile($lost),
    ] as $act) {
        expect($act)->toThrow(MoloniException::class, 'belongs to another Moloni platform');
    }

    runIssueJob($lost);

    expect($lost->fresh()?->status)->toBe(DocumentStatus::Unknown)
        ->and($lost->fresh()?->error_type)->toBe(IssueDocument::PLATFORM_CHANGED)
        ->and(InvoiceDocument::query()->openForVat('509999999')->count())->toBe(0);
})->with(FakeLedger::platforms());

it('does not reissue a lost document once its company, document set or reference was changed', function (string $platform, string $changed) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextAnswer();
    $document = Moloni::invoice(psOrder());

    match ($changed) {
        'company' => useMoloniSettings(['company_id' => 6]),
        'document set' => useMoloniSettings(['document_sets' => [...app(MoloniSettings::class)->document_sets, 'invoice' => 45]]),
        'reference' => Order::$referenceUsing = fn () => 'RENUMBERED',
        default => null,
    };

    expect(fn () => Moloni::reissue($document))->toThrow(MoloniException::class, 'before reissuing it')
        ->and($document->refresh()->status)->toBe(DocumentStatus::Unknown);

    useMoloniSettings(['company_id' => 5]);
    Moloni::reconcile($document);

    expect($document->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->inserts)->toBe(1);
})->with(FakeLedger::platforms())->with(['company', 'document set', 'reference']);

/** Runs the document's job until it gives up, as a worker does. */
function psGiveUp(InvoiceDocument $document): InvoiceDocument
{
    for ($run = 1; $run <= 3; $run++) {
        try {
            runIssueJob($document);
        } catch (MoloniException $e) {
            if ($run === 3) {
                (new IssueDocument($document))->failed($e);
            }
        }
    }

    return $document->refresh();
}

it('keeps the place of a lost document while its reissue cannot look for it', function (string $platform, int $status) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextAnswer();
    $order = psOrder();
    $lost = Moloni::invoice($order);
    Queue::fake();
    $new = Moloni::reissue($lost);
    $ledger->lookupStatus = $status;

    expect(psGiveUp($new)->status)->toBe(DocumentStatus::Unknown);

    // Another reference would not find the lost document: no second invoice may be asked for.
    Order::$referenceUsing = fn () => 'RENUMBERED';
    expect(Moloni::invoice($order)->is($new))->toBeTrue();

    $ledger->lookupStatus = null;
    travel(300)->seconds();
    Moloni::reconcile($new);
    psRun($new);

    expect($new->status)->toBe(DocumentStatus::Issued)
        ->and($new->document_id)->toBe($ledger->valid(DocumentType::Invoice)[0]['id'])
        ->and($ledger->inserts)->toBe(1);
})->with(FakeLedger::platforms())->with([401, 503]);

it('keeps the place of a lost document when its reissue runs for another company', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextAnswer();
    $lost = Moloni::invoice(psOrder());
    Queue::fake();
    $new = Moloni::reissue($lost);
    useMoloniSettings(['company_id' => 6]);

    runIssueJob($new);

    expect($new->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and($new->error_type)->toBe(IssueDocument::COMPANY_CHANGED);
})->with(FakeLedger::platforms());

it('still fails a document that was never sent when it cannot look for it', function (string $platform, int $status) {
    $ledger = FakeLedger::open($platform);
    Queue::fake();
    $document = Moloni::invoice(psOrder());
    $ledger->lookupStatus = $status;

    expect(psGiveUp($document)->status)->toBe(DocumentStatus::Failed);
})->with(FakeLedger::platforms())->with([401, 503]);

it('looks again for a lost document on a sync queue once the wait is over', function () {
    $ledger = FakeLedger::open('on');
    $ledger->loseNextRequest();
    $document = Moloni::invoice(psOrder());

    // Too early: nothing is sent, and no worker comes back for it.
    Moloni::reconcile($document);
    expect($document->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and($ledger->inserts)->toBe(1);

    travel(300)->seconds();
    Moloni::reconcile($document);

    expect($document->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->inserts)->toBe(2);
});

it('keeps one job per document while it waits on a real queue', function () {
    $ledger = FakeLedger::open('on');
    $ledger->loseNextRequest();
    $document = Moloni::invoice(psOrder());
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    config(['moloni.queue_connection' => 'database']);

    Moloni::reconcile($document);
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    Moloni::reconcile($document);

    expect(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('jobs')->value('available_at'))->toBe(now()->addSeconds(300)->getTimestamp());

    travel(300)->seconds();
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

    expect($document->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->inserts)->toBe(2)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('tells the reference it sends', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $order = psOrder();
    $document = Moloni::invoice($order);

    expect(Moloni::referenceFor($order))->toBe('#ORDER-'.$order->id)
        ->and($document->reference)->toBe(Moloni::referenceFor($order))
        ->and($ledger->documents[(int) $document->document_id]['reference'])->toBe(Moloni::referenceFor($order));
})->with(FakeLedger::platforms());

it('takes a credit note only when it credits the expected document', function (string $platform, bool $same) {
    $ledger = FakeLedger::open($platform);
    $invoice = Moloni::invoice(psOrder());
    $other = Moloni::invoice(psOrder());
    $ledger->loseNextAnswer();
    $credit = Moloni::creditNote($invoice);

    if (! $same) {
        $ledger->documents[7003]['settles'] = [(int) $other->document_id => ['value' => 12300, 'applied' => 12300]];
    }

    Moloni::reconcile($credit);

    expect($credit->refresh()->status)->toBe($same ? DocumentStatus::Issued : DocumentStatus::Unknown)
        ->and($credit->document_id)->toBe($same ? 7003 : null)
        ->and($ledger->inserts)->toBe(3);
})->with(FakeLedger::platforms())->with(['its own' => [true], 'of another invoice' => [false]]);

/** An order of 12.30 whose customer has no data at all: Moloni's generic final consumer. */
function psAnonymousOrder(FakeLedger $ledger, string $key): Order
{
    // Classic has it from the start; Moloni ON creates it when it is needed.
    if (config('moloni.platform') === 'classic') {
        $ledger->customers[399] = ['id' => 399, 'number' => '9999', 'name' => 'Consumidor final', 'vat' => '999999990'];
    }

    Order::$invoiceDataUsing = fn () => new InvoiceData(
        new CustomerData($key, null, null, null, null, null, null),
        [new InvoiceLine('Coffee', 1, '10', 23)],
    );

    return Order::create(['customer_vat' => '']);
}

it('does not take the lost document of another order for its own', function (string $platform, bool $generic) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $order = fn (string $key) => $generic ? psAnonymousOrder($ledger, $key) : psOrder();
    $ledger->loseNextAnswer();
    $first = Moloni::invoice($order('ANA'));

    $second = Moloni::invoice($order('RUI'));

    expect($second->status)->toBe(DocumentStatus::Unknown)
        ->and($second->error_type)->toBe('ambiguous_reconciliation')
        ->and($second->document_id)->toBeNull()
        ->and($ledger->inserts)->toBe(1);

    // Never sent, the second one does not stop the first one from finding its document.
    Moloni::reconcile($first);
    Moloni::reconcile($second);

    expect($first->refresh()->document_id)->toBe(7001)
        ->and($second->refresh()->document_id)->toBe(7002)
        ->and($ledger->inserts)->toBe(2);
})->with(FakeLedger::platforms())->with(['the generic customer' => [true], 'one customer' => [false]]);

it('does not take the document another order is still issuing', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->loseNextAnswer();
    $first = Moloni::invoice(psOrder());
    $first->fill(['status' => DocumentStatus::Issuing])->save();

    $second = Moloni::invoice(psOrder());

    expect($second->status)->toBe(DocumentStatus::Unknown)
        ->and($second->document_id)->toBeNull()
        ->and($ledger->inserts)->toBe(1);
})->with(FakeLedger::platforms());

it('does not take the document a superseded one of another order may have left', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->loseNextAnswer();
    $lost = Moloni::invoice(psAnonymousOrder($ledger, 'ANA'));
    travel(1)->seconds();
    Queue::fake();
    $reissue = Moloni::reissue($lost);
    $second = Moloni::invoice(psAnonymousOrder($ledger, 'RUI'));

    runIssueJob($second);
    expect($second->refresh()->status)->toBe(DocumentStatus::Unknown);

    // Its own reissue finds it, and from then on the superseded one stops nobody.
    runIssueJob($reissue);
    expect($reissue->refresh()->document_id)->toBe(7001);
    $ledger->loseNextAnswer();
    runIssueJob($second);
    runIssueJob($second);

    expect($second->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($second->document_id)->toBe(7002)
        ->and($ledger->inserts)->toBe(2);
})->with(FakeLedger::platforms());

it('takes its lost document while another customer with the reference has one unresolved', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->loseNextRequest();
    Moloni::invoice(psOrder('', 'ANA'));
    $ledger->loseNextAnswer();
    $second = Moloni::invoice(psOrder('', 'RUI'));

    Moloni::reconcile($second);

    expect($second->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($second->document_id)->toBe(7001);
})->with(FakeLedger::platforms());

it('settles an invoice recovered by its reissue', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextAnswer();
    $order = psOrder();
    $lost = Moloni::invoice($order);
    // Another key: the reissue does not know the Moloni customer of the lost one.
    psOrder(key: 'RENAMED');

    $invoice = Moloni::reissue($lost);

    expect($invoice->document_id)->toBe(7001)
        ->and($invoice->customer_id)->toBe($ledger->documents[7001]['customer'])
        ->and($invoice->customer_number)->toBe('GR26-ACME');

    Moloni::receipt($order, [[$invoice, 12300]], psPayment(12300));
    $credit = Moloni::creditNote($invoice);

    expect($credit->status)->toBe(DocumentStatus::Issued)
        ->and($ledger->owed(7001))->toBe(0);
})->with(FakeLedger::platforms());

it('fails a document that was never sent whatever another order with its reference lost', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->loseNextAnswer();
    $lost = Moloni::invoice(psOrder());
    Queue::fake();
    Moloni::reissue($lost);
    $other = Moloni::invoice(psOrder());
    useMoloniSettings(['company_id' => 6]);

    runIssueJob($other);

    expect($other->refresh()->status)->toBe(DocumentStatus::Failed)
        ->and($other->error_type)->toBe(IssueDocument::COMPANY_CHANGED);
})->with(FakeLedger::platforms());

it('does not reissue an unconfirmed document whose Moloni id is known, which reconciling finishes', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $document = Moloni::invoice(psOrder());
    // The worker died after saving the id; the job ran again while another company was configured.
    $document->fill(['status' => DocumentStatus::Issuing, 'document_number' => null, 'issued_at' => null])->save();
    useMoloniSettings(['company_id' => 6]);
    runIssueJob($document);
    expect($document->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and($document->document_id)->toBe(7001);
    useMoloniSettings(['company_id' => 5]);
    Order::$referenceUsing = fn () => 'RENUMBERED';

    expect(fn () => Moloni::reissue($document))->toThrow(MoloniException::class, 'before reissuing it')
        ->and($document->refresh()->status)->toBe(DocumentStatus::Unknown);

    Moloni::reconcile($document);

    expect($document->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($document->document_number)->toBe('S/1')
        ->and($ledger->inserts)->toBe(1);
})->with(FakeLedger::platforms());

it('finds the lost document of a final consumer whose number was built in another year', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextAnswer();
    $lost = Moloni::invoice(psOrder('', 'ANA'));
    // The customer was resolved just before midnight on 31 December, and the document sent after it.
    $ledger->documents[7001]['date'] = '2027-01-01T00:00:01.000Z';

    $new = Moloni::reissue($lost);

    expect($new->status)->toBe(DocumentStatus::Issued)
        ->and($new->document_id)->toBe(7001)
        ->and($ledger->inserts)->toBe(1);
})->with(FakeLedger::platforms());

it('resolves the customer again when the lost document never arrived', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextRequest();
    $lost = Moloni::invoice(psOrder('', 'ANA'));
    Queue::fake();
    $new = Moloni::reissue($lost);
    expect($lost->customer_id)->not->toBeNull()
        ->and($new->customer_id)->toBe($lost->customer_id)
        ->and($new->customer_number)->toBe('GR26-ANAF');
    // Without a creation date, the customer gets another number in another year.
    travelTo(Carbon::parse('2027-01-02 10:00:00'));

    psRun($new);

    expect($new->status)->toBe(DocumentStatus::Issued)
        ->and($new->customer_number)->toBe('GR27-ANAF')
        ->and($new->customer_id)->not->toBe($lost->customer_id)
        ->and($ledger->valid(DocumentType::Invoice)[0]['customer'])->toBe($new->customer_id);
})->with(FakeLedger::platforms());

it('does not give a reissue the Moloni customer of the lost document of someone else', function (string $platform, string $vat, string $key) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextAnswer();
    $order = psOrder('', 'ANA');
    $lost = Moloni::invoice($order);
    $order->update(['customer_vat' => $vat]);
    psOrder('', $key);

    $new = Moloni::reissue($lost);

    expect($new->customer_id)->toBeNull()
        ->and($new->status)->toBe(DocumentStatus::Unknown)
        ->and($ledger->inserts)->toBe(1);
})->with(FakeLedger::platforms())->with(['another key' => ['', 'RUI'], 'another VAT' => ['509999999', 'ANA']]);

it('does not take a document cancelled before the lost one was sent for its replacement', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $order = psOrder();
    $ledger->refuseNext();
    $retried = Moloni::invoice($order);
    expect($retried->status)->toBe(DocumentStatus::Failed);
    Moloni::cancel(Moloni::invoice($order), 'Wrong');
    travel(1)->minutes();
    $ledger->loseNextAnswer();
    Moloni::retry($retried);
    travel(1)->minutes();
    Queue::fake();
    $reissue = Moloni::reissue($retried);
    $other = Moloni::invoice(psOrder());

    runIssueJob($other);
    runIssueJob($reissue);

    expect($other->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and($reissue->refresh()->document_id)->toBe(7002)
        ->and($ledger->inserts)->toBe(3);
})->with(FakeLedger::platforms());

it('does not let a refused document that was retried block the lost one of another order', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->refuseNext();
    $refused = Moloni::invoice(psOrder());
    $ledger->loseNextAnswer();
    $lost = Moloni::invoice(psOrder());
    Moloni::retry($refused);
    expect($refused->refresh()->status)->toBe(DocumentStatus::Unknown);

    Moloni::reconcile($lost);
    Moloni::reconcile($refused);

    expect($lost->refresh()->document_id)->toBe(7001)
        ->and($refused->refresh()->document_id)->toBe(7002)
        ->and($ledger->inserts)->toBe(3);
})->with(FakeLedger::platforms());

it('stops protecting a lost document once its reissue proved it absent', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->loseNextRequest();
    $absent = Moloni::invoice(psOrder());
    Queue::fake();
    $reissue = Moloni::reissue($absent);
    travel(300)->seconds();
    $ledger->refuseNext();
    runIssueJob($reissue);
    expect($reissue->refresh()->status)->toBe(DocumentStatus::Failed);
    $other = Moloni::invoice(psOrder());
    $ledger->loseNextAnswer();
    runIssueJob($other);

    runIssueJob($other);

    expect($other->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($other->document_id)->toBe(7001);
})->with(FakeLedger::platforms());

it('does not block another order for one proven absent that could not be prepared', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $ledger->loseNextRequest();
    $absent = Moloni::invoice(psOrder());
    Queue::fake();
    travel(300)->seconds();
    app()->bind(Platform::class, fn () => $platform === 'on' ? new class extends OnPlatform
    {
        public function prepare(InvoiceDocument $document, CarbonImmutable $today): array
        {
            throw new MoloniException('Down.', FailureType::Transient);
        }
    } : new class extends ClassicPlatform
    {
        public function prepare(InvoiceDocument $document, CarbonImmutable $today): array
        {
            throw new MoloniException('Down.', FailureType::Transient);
        }
    });
    expect(fn () => runIssueJob($absent))->toThrow(MoloniException::class, 'Down.');
    app()->bind(Platform::class, fn () => $platform === 'on' ? new OnPlatform : new ClassicPlatform);
    $other = Moloni::invoice(psOrder());
    $ledger->loseNextAnswer();
    runIssueJob($other);
    // The absent one finds the document of the other order, and must not claim it.
    runIssueJob($absent);

    runIssueJob($other);

    expect($absent->refresh()->status)->toBe(DocumentStatus::Unknown)
        ->and($other->refresh()->document_id)->toBe(7001);
})->with(FakeLedger::platforms());

it('keeps protecting a lost document while its absence is not proven', function (string $platform, string $case) {
    $ledger = FakeLedger::open($platform);
    $case === 'waiting' ? $ledger->loseNextRequest() : $ledger->loseNextAnswer();
    $lost = Moloni::invoice(psOrder());
    Queue::fake();
    $reissue = Moloni::reissue($lost);

    if ($case === 'another document set') {
        // As 0.2 let it be reissued.
        $reissue->fill(['document_set_id' => 45])->save();
        travel(300)->seconds();
    } elseif ($case === 'unreadable') {
        travel(300)->seconds();
        $ledger->lookupStatus = 503;
    } elseif ($case === 'inconclusive') {
        travel(300)->seconds();
        $ledger->documents[7001]['total'] = 1;
    }

    psGiveUp($reissue);

    expect($lost->refresh()->insert_sent_at)->not->toBeNull();
})->with([
    'on, waiting' => ['on', 'waiting'],
    ...collect(['classic', 'on'])->crossJoin(['another document set', 'unreadable', 'inconclusive'])->mapWithKeys(fn (array $case) => [implode(', ', $case) => $case])->all(),
]);

it('asks the primary database who owns a document', function (string $platform, bool $lost) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    Queue::fake();
    $first = Moloni::invoice(psOrder());
    $second = Moloni::invoice(psOrder());
    // A replica that has not seen the first one being sent yet.
    $replica = tempnam(sys_get_temp_dir(), 'moloni');
    unlink($replica);
    DB::statement("VACUUM INTO '{$replica}'");
    $lost ? $ledger->loseNextAnswer() : null;
    runIssueJob($first);
    DB::connection()->setReadPdo(new PDO("sqlite:{$replica}"));

    runIssueJob($second);

    DB::connection()->setReadPdo(null);
    unlink($replica);
    expect($second->refresh()->status)->toBe($lost ? DocumentStatus::Unknown : DocumentStatus::Issued)
        ->and($second->document_id)->toBe($lost ? null : 7002);
})->with(FakeLedger::platforms())->with(['lost' => [true], 'recorded' => [false]])
    ->skip(fn () => DB::getDriverName() !== 'sqlite', 'Uses a copy of the SQLite database as the replica.');

it('tells references apart by case whatever the collation of the database', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    // As MySQL compares them.
    Schema::table('invoice_documents', fn (Blueprint $table) => $table->string('reference')->collation('nocase')->change());
    Order::$referenceUsing = fn () => 'abc';
    $ledger->loseNextRequest();
    Moloni::invoice(psOrder());
    Order::$referenceUsing = fn () => 'ABC';
    $ledger->loseNextAnswer();
    $document = Moloni::invoice(psOrder());

    Moloni::reconcile($document);

    expect($document->refresh()->document_id)->toBe(7001);
})->with(FakeLedger::platforms())->skip(fn () => DB::getDriverName() !== 'sqlite', 'The collation is named otherwise.');

it('takes a credit note of its document whatever another one with the reference credits', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    Order::$referenceUsing = fn () => 'SAME';
    $invoice = Moloni::invoice(psOrder());
    $other = Moloni::invoice(psOrder());
    $ledger->loseNextAnswer();
    $credit = Moloni::creditNote($invoice);
    $ledger->loseNextRequest();
    $rival = Moloni::creditNote($other);
    // Two requested at once can get the same number.
    $rival->fill(['reference' => $credit->reference])->save();

    Moloni::reconcile($credit);

    expect($credit->refresh()->status)->toBe(DocumentStatus::Issued)
        ->and($credit->document_id)->toBe(7003);
})->with(FakeLedger::platforms());

it('records the customer of the document it finds, not the one it expected', function (string $platform) {
    $ledger = FakeLedger::open($platform);
    $ledger->loseNextRequest();
    $order = psOrder();
    $lost = Moloni::invoice($order);
    $ledger->customers[390] = ['id' => 390, 'number' => 'OTHER', 'name' => 'Acme', 'vat' => '509999999'];
    $ledger->add(DocumentType::Invoice, $lost->reference, 12300, 390);

    $invoice = Moloni::reissue($lost);
    Moloni::receipt($order, [[$invoice, 12300]], psPayment(12300));

    expect($lost->customer_id)->toBe(301)
        ->and($invoice->customer_id)->toBe(390)
        ->and($invoice->customer_number)->toBe('OTHER')
        ->and($ledger->valid(DocumentType::Receipt)[0]['customer'])->toBe(390);
})->with(FakeLedger::platforms());
