<?php

/*
 * Two real transactions interleaved, on MySQL/InnoDB and PostgreSQL, which SQLite cannot show: a
 * receipt that waited for the invoice lock while another receipt took the money is refused; a
 * same-key call committed meanwhile is returned; gap-lock deadlocks between receipts on unrelated
 * invoices are retried at top level on MySQL and reach the caller inside a host transaction, and
 * do not happen on PostgreSQL; an adoption that waited for the invoice while another adopted the
 * same receipt returns that one. See tests/Concurrency.php for the variables; the tests are skipped
 * without them.
 */

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Tests\Concurrency;
use Noop\Moloni\Tests\Fixtures\Order;

use function Pest\Laravel\travelTo;

function rcSetUp(string $driver): void
{
    Concurrency::setUp($driver);
    Http::preventStrayRequests();
    Http::fake();
    Queue::fake();
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43]]);
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    Event::fake([DocumentIssued::class, DocumentFailed::class]);
}

afterEach(fn () => Concurrency::tearDown());

function rcInvoice(): InvoiceDocument
{
    return InvoiceDocument::factory()->invoice()->issued()->create([
        'company_id' => 5, 'document_id' => 8001, 'document_number' => 'GR/8001',
        'expected_total_cents' => 12300, 'customer_id' => 301, 'customer_vat' => '509999999',
    ]);
}

/**
 * @return array{0: InvoiceDocument, 1: InvoiceDocument} Two issued invoices without any link.
 */
function rcTwoInvoices(): array
{
    $invoice = fn (int $documentId, int $customerId) => InvoiceDocument::factory()->invoice()->issued()->create([
        'company_id' => 5, 'document_id' => $documentId, 'document_number' => 'GR/'.$documentId,
        'expected_total_cents' => 5000, 'customer_id' => $customerId, 'customer_vat' => '50999999'.$customerId % 10,
    ]);

    return [$invoice(8001, 301), $invoice(8002, 302)];
}

/**
 * Asserts no invoice is settled beyond its total by live receipts.
 */
function rcNoOverAllocation(): void
{
    foreach (InvoiceDocument::where('type', DocumentType::Invoice)->get() as $invoice) {
        expect(InvoiceDocument::outstandingCentsForUpdate([$invoice])[$invoice->id])->toBeGreaterThanOrEqual(0);
        $settled = DB::table('invoice_document_links as l')->join('invoice_documents as s', 's.id', '=', 'l.document_id')
            ->where('l.associated_document_id', $invoice->id)->where('s.type', 'receipt')
            ->whereIn('s.status', ['pending', 'issuing', 'issued', 'unknown'])->sum('l.amount_cents');
        expect((int) $settled)->toBeLessThanOrEqual($invoice->expected_total_cents);
    }
}

/**
 * The second client of the gap-lock tests: a transaction made heavier than the package's (so
 * InnoDB picks the package's as the victim), which locks $invoiceId and reads its settling links
 * with FOR UPDATE (gap locks on InnoDB, as the package does), signals, then inserts a link for it.
 *
 * @return Closure(Closure(): void): string
 */
function rcGapLocker(int $invoiceId): Closure
{
    return function (Closure $ready) use ($invoiceId): string {
        $db = DB::connection();
        $db->beginTransaction();
        $row = fn (int $i) => ['type' => 'receipt', 'operation_key' => "other:{$invoiceId}:{$i}", 'status' => 'failed', 'reference' => '#OTHER', 'currency' => 'EUR', 'expected_total_cents' => 1, 'attempts' => 0];

        for ($i = 0; $i < 20; $i++) {
            $db->table('invoice_documents')->insert($row($i));
        }

        $receiptId = $db->table('invoice_documents')->insertGetId($row(20));
        $db->table('invoice_documents')->where('id', $invoiceId)->lockForUpdate()->get(['id']);
        $db->table('invoice_document_links as l')->join('invoice_documents as s', 's.id', '=', 'l.document_id')
            ->where('l.associated_document_id', $invoiceId)->lockForUpdate()->get(['l.associated_document_id']);
        $ready();
        usleep(1_500_000);

        try {
            $db->table('invoice_document_links')->insert(['document_id' => $receiptId, 'associated_document_id' => $invoiceId, 'amount_cents' => 1]);
            $db->commit();

            return 'committed';
        } catch (QueryException $e) {
            return str_contains(strtolower($e->getMessage()), 'deadlock') ? 'deadlock' : 'error: '.$e->getMessage();
        }
    };
}

it('refuses a receipt for money another transaction committed while this one waited for the invoice', function (string $driver) {
    Concurrency::requireFork();
    rcSetUp($driver);
    $invoice = rcInvoice();
    $payment = new PaymentData('transfer', Carbon::now(), 12300);
    // The other call, with another key, holds the invoice lock a little before it takes the money.
    [$wait, $ready] = Concurrency::fork(function (Closure $ready) use ($invoice, $payment): string {
        InvoiceDocument::creating(function () use ($ready) {
            $ready();
            usleep(1_000_000);
        });

        return (string) Moloni::receipt(Order::create(), [[$invoice, 12300]], $payment)->id;
    });
    expect($ready())->toBeTrue();
    $refused = null;

    // Inside a host transaction that read the links before the other call committed them.
    $waited = Concurrency::timed(function () use ($invoice, $payment, &$refused) {
        try {
            DB::transaction(function () use ($invoice, $payment) {
                expect(DB::table('invoice_document_links')->count())->toBe(0);
                Moloni::receipt(Order::create(), [[$invoice, 12300]], $payment);
            });
        } catch (InvalidArgumentException $e) {
            $refused = $e;
        }
    });

    expect($refused?->getMessage())->toContain('still owes')
        ->and($waited)->toBeGreaterThan(0.5)
        ->and(InvoiceDocument::where('type', DocumentType::Receipt)->sole()->id)->toBe((int) $wait());
    Http::assertNothingSent();
    rcNoOverAllocation();
})->with(Concurrency::DRIVERS);

it('returns the receipt another transaction committed under the same key while this one waited', function (string $driver) {
    Concurrency::requireFork();
    rcSetUp($driver);
    $invoice = rcInvoice();
    $owner = Order::create();
    $payment = new PaymentData('transfer', Carbon::now(), 12300);
    $operationKey = InvoiceDocument::operationKey(DocumentType::Receipt, $owner, 'payment-1');
    $payload = json_encode(['payment' => $payment->toArray(), 'allocations' => [['invoice_document_id' => $invoice->id, 'moloni_document_id' => 8001, 'amount_cents' => 12300]]]);
    // The other call: records the same request under the key, and commits a little later.
    [$wait, $ready] = Concurrency::fork(function (Closure $ready) use ($operationKey, $payload, $invoice, $owner): string {
        $db = DB::connection();
        $db->beginTransaction();
        $receiptId = $db->table('invoice_documents')->insertGetId([
            'invoiceable_type' => $owner->getMorphClass(), 'invoiceable_id' => $owner->id, 'type' => 'receipt',
            'operation_key' => $operationKey, 'status' => 'pending', 'company_id' => 5, 'document_set_id' => 43,
            'reference' => '#RC-OTHER', 'currency' => 'EUR', 'expected_total_cents' => 12300, 'customer_id' => 301,
            'payload' => $payload, 'attempts' => 0,
        ]);
        $db->table('invoice_document_links')->insert(['document_id' => $receiptId, 'associated_document_id' => $invoice->id, 'amount_cents' => 12300]);
        $ready();
        usleep(1_000_000);
        $db->commit();

        return (string) $receiptId;
    });
    expect($ready())->toBeTrue();

    $receipt = Moloni::receipt($owner, [[$invoice, 12300]], $payment, 'payment-1');

    expect($receipt->id)->toBe((int) $wait())
        ->and(InvoiceDocument::where('type', DocumentType::Receipt)->count())->toBe(1);
    Queue::assertNothingPushed();
    rcNoOverAllocation();
})->with(Concurrency::DRIVERS);

it('returns the adopted receipt another transaction committed while this one waited for the invoice', function (string $driver) {
    Concurrency::requireFork();
    Concurrency::setUp($driver);
    Http::preventStrayRequests();
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/getOne/*' => Http::response(moloniDocumentRow([
            'document_id' => 8101, 'company_id' => 5, 'document_type_id' => 2, 'document_set_id' => 43, 'document_set_name' => 'RC',
            'number' => 1, 'date' => '2026-04-25T00:00:00+0000', 'our_reference' => '', 'net_value' => 123,
            'associated_documents' => [['associated_id' => 8001, 'value' => 123]],
        ])),
    ]);
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43]]);
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    $invoice = rcInvoice();
    // The other adoption holds the invoice lock a little before it commits the receipt.
    [$wait, $ready] = Concurrency::fork(function (Closure $ready): string {
        InvoiceDocument::creating(function () use ($ready) {
            $ready();
            usleep(1_000_000);
        });

        return (string) Moloni::adopt(DocumentType::Receipt, 8101)->id;
    });
    expect($ready())->toBeTrue();
    $adopted = null;

    $waited = Concurrency::timed(function () use (&$adopted) {
        $adopted = Moloni::adopt(DocumentType::Receipt, 8101);
    });

    expect($adopted?->id)->toBe((int) $wait())
        ->and($waited)->toBeGreaterThan(0.5)
        ->and(InvoiceDocument::where('type', DocumentType::Receipt)->count())->toBe(1)
        ->and($invoice->settledBy()->count())->toBe(1)
        ->and($invoice->outstandingCents())->toBe(0);
    rcNoOverAllocation();
})->with(Concurrency::DRIVERS);

it('does not deadlock with a receipt on an unrelated invoice on PostgreSQL, which takes no gap locks', function () {
    Concurrency::requireFork();
    rcSetUp('pgsql');
    [$a, $b] = rcTwoInvoices();
    $tries = 0;
    InvoiceDocument::creating(function (InvoiceDocument $document) use (&$tries) {
        $tries += $document->type === DocumentType::Receipt ? 1 : 0;
    });
    [$wait, $ready] = Concurrency::fork(rcGapLocker($a->id));
    expect($ready())->toBeTrue();

    $receipt = Moloni::receipt(Order::create(), [[$b, 5000]], new PaymentData('transfer', Carbon::now(), 5000));

    expect($wait())->toBe('committed')
        ->and($tries)->toBe(1)
        ->and($receipt->fresh()?->status)->toBe(DocumentStatus::Pending)
        ->and($receipt->links()->sole()->associated_document_id)->toBe($b->id);
    rcNoOverAllocation();
});

/*
 * MySQL only from here: what REPEATABLE READ snapshots and InnoDB gap locks do. PostgreSQL at READ
 * COMMITTED takes a snapshot per statement, so the snapshot tests would pass there without
 * exercising any lock, and it takes no gap locks, so it has no such deadlock (see above).
 */

it('refuses a receipt for money another transaction committed after this one took its snapshot', function () {
    rcSetUp('mysql');
    $invoice = rcInvoice();
    $payment = new PaymentData('transfer', Carbon::now(), 12300);
    $owner = Order::create();

    // T2 (the host's transaction) starts and reads: REPEATABLE READ fixes its snapshot here.
    $t2 = DB::connection('t2');
    $t2->beginTransaction();
    expect($t2->table('invoice_document_links')->count())->toBe(0);

    // T1 commits a pending receipt for the whole invoice.
    $first = Moloni::receipt($owner, [[$invoice, 12300]], $payment);

    // T2 asks for the same money inside its transaction.
    DB::setDefaultConnection('t2');

    try {
        expect(fn () => Moloni::receipt($owner, [[$invoice, 12300]], $payment))
            ->toThrow(InvalidArgumentException::class, 'still owes');
    } finally {
        $t2->rollBack();
        DB::setDefaultConnection('t1');
    }

    expect(InvoiceDocument::where('type', DocumentType::Receipt)->sole()->is($first))->toBeTrue()
        ->and($first->status)->toBe(DocumentStatus::Pending);
    Http::assertNothingSent();
});

it('refuses to retry a failed receipt for money another transaction committed after this one took its snapshot', function () {
    rcSetUp('mysql');
    $invoice = rcInvoice();
    $failed = Moloni::receipt(Order::create(), [[$invoice, 12300]], new PaymentData('transfer', Carbon::now(), 12300));
    $failed->fill(['status' => DocumentStatus::Failed])->save();

    $t2 = DB::connection('t2');
    $t2->beginTransaction();
    expect($t2->table('invoice_document_links')->count())->toBe(1);

    // T1 commits another pending receipt for the same money.
    Moloni::receipt(Order::create(), [[$invoice, 12300]], new PaymentData('transfer', Carbon::now(), 12300));

    DB::setDefaultConnection('t2');

    try {
        expect(catchMoloniException(fn () => Moloni::retry($failed))->getMessage())->toContain('still owe');
    } finally {
        $t2->rollBack();
        DB::setDefaultConnection('t1');
    }

    expect($failed->fresh()?->status)->toBe(DocumentStatus::Failed);
});

it('retries its own transaction when receipts on unrelated invoices deadlock on gap locks', function () {
    Concurrency::requireFork();
    rcSetUp('mysql');
    [$a, $b] = rcTwoInvoices();
    $tries = 0;
    InvoiceDocument::creating(function (InvoiceDocument $document) use (&$tries) {
        $tries += $document->type === DocumentType::Receipt ? 1 : 0;
    });
    [$wait, $ready] = Concurrency::fork(rcGapLocker($a->id));
    expect($ready())->toBeTrue();

    $receipt = Moloni::receipt(Order::create(), [[$b, 5000]], new PaymentData('transfer', Carbon::now(), 5000));

    $other = $wait();
    // InnoDB rolls back the lighter transaction, the package's, which retries it once the other committed.
    expect($other)->toBe('committed')
        ->and($tries)->toBe(2)
        ->and($receipt->fresh()?->status)->toBe(DocumentStatus::Pending)
        ->and($receipt->links()->sole()->associated_document_id)->toBe($b->id);
    rcNoOverAllocation();
});

it('lets the deadlock reach the caller inside a host transaction, without a receipt', function () {
    Concurrency::requireFork();
    rcSetUp('mysql');
    [$a, $b] = rcTwoInvoices();
    [$wait, $ready] = Concurrency::fork(rcGapLocker($a->id));
    expect($ready())->toBeTrue();
    $caught = null;

    try {
        DB::transaction(fn () => Moloni::receipt(Order::create(), [[$b, 5000]], new PaymentData('transfer', Carbon::now(), 5000)));
    } catch (DeadlockException|QueryException $e) {
        $caught = $e;
    }

    // Not retried inside the host transaction, which the database already rolled back.
    expect($wait())->toBe('committed')
        ->and($caught)->toBeInstanceOf(DeadlockException::class)
        ->and($caught?->getMessage())->toContain('Deadlock')
        ->and(InvoiceDocument::where('type', DocumentType::Receipt)->where('status', 'pending')->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
    rcNoOverAllocation();
});
