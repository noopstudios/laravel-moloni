<?php

/*
 * Locking reads on real MySQL/InnoDB and PostgreSQL, which SQLite compiles away: which reads take
 * row locks, and which must, to see a row another transaction committed while the host
 * transaction was open. See tests/Concurrency.php for the variables; the tests are skipped
 * without them.
 */

use Illuminate\Database\Events\QueryExecuted;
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
use Noop\Moloni\Events\DocumentVoided;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\Tests\Concurrency;
use Noop\Moloni\Tests\Fixtures\Order;

use function Pest\Laravel\travelTo;

function lockingSetUp(string $driver): void
{
    Concurrency::setUp($driver);
    Http::preventStrayRequests();
    Queue::fake();
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43, 'credit_note' => 44, 'proforma' => 45]]);
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    Event::fake([DocumentIssued::class, DocumentFailed::class, DocumentVoided::class]);
}

afterEach(fn () => Concurrency::tearDown());

/**
 * Runs $call on the host connection T2 inside a transaction whose snapshot was taken before
 * $meanwhile committed on T1; the host transaction is rolled back afterwards.
 *
 * @template T
 *
 * @param  Closure(): T  $call
 * @return T
 */
function lockingInStaleTransaction(Closure $meanwhile, Closure $call): mixed
{
    // T2 (the host's transaction) starts and reads: REPEATABLE READ fixes its snapshot here.
    $t2 = DB::connection('t2');
    $t2->beginTransaction();
    $t2->table('invoice_documents')->count();

    $meanwhile();

    DB::setDefaultConnection('t2');

    try {
        return $call();
    } finally {
        $t2->rollBack();
        DB::setDefaultConnection('t1');
    }
}

it('reads the dependants of a document it cancels without locking them', function (string $driver) {
    lockingSetUp($driver);
    Http::fake(['*/grant/*' => moloniGrant(), '*/documents/documentCancel/*' => ['valid' => 1]]);
    $invoice = InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 5, 'document_id' => 8001]);
    // A failed receipt on it: read by the join, rejected by the status filter.
    $receipt = InvoiceDocument::factory()->create(['type' => DocumentType::Receipt, 'status' => DocumentStatus::Failed, 'company_id' => 5]);
    InvoiceDocumentLink::create(['document_id' => $receipt->id, 'associated_document_id' => $invoice->id, 'amount_cents' => 100]);
    $joins = [];
    DB::connection('t1')->listen(function (QueryExecuted $query) use (&$joins) {
        if (str_contains($query->sql, 'invoice_document_links')) {
            $joins[] = $query->sql;
        }
    });

    Moloni::cancel($invoice, 'Order cancelled');

    expect($invoice->status)->toBe(DocumentStatus::Voided)
        ->and($joins)->not->toBeEmpty()
        ->and(array_filter($joins, fn (string $sql) => str_contains(strtolower($sql), 'for update')))->toBe([]);
})->with(Concurrency::DRIVERS);

it('returns the invoice another transaction was inserting, and leaves the host transaction usable', function (string $driver) {
    Concurrency::requireFork();
    lockingSetUp($driver);
    $order = Order::create(['customer_vat' => '509999999']);
    // The other call inserts the invoice and holds its transaction open a little, uncommitted.
    [$wait, $ready] = Concurrency::fork(function (Closure $ready) use ($order): string {
        InvoiceDocument::created(function () use ($ready) {
            $ready();
            usleep(1_000_000);
        });

        return (string) Moloni::invoice($order)->id;
    });
    expect($ready())->toBeTrue();
    $again = null;

    $waited = Concurrency::timed(function () use ($order, &$again) {
        DB::transaction(function () use ($order, &$again) {
            // The plain read misses the uncommitted row, so the insert waits on the unique key and
            // then fails: on PostgreSQL only a savepoint keeps the host transaction alive after that.
            $again = Moloni::invoice($order);
            Order::create(['customer_vat' => '508888888']);
        });
    });

    expect($again?->id)->toBe((int) $wait())
        ->and($waited)->toBeGreaterThan(0.5)
        ->and(InvoiceDocument::count())->toBe(1)
        ->and(Order::where('customer_vat', '508888888')->exists())->toBeTrue();
    Queue::assertNothingPushed();
})->with(Concurrency::DRIVERS);

/*
 * The tests below show reads that must lock to see past MySQL's REPEATABLE READ snapshot, taken at
 * the host transaction's first read. PostgreSQL at READ COMMITTED takes a snapshot per statement,
 * so there they would pass without exercising any lock: MySQL only.
 */

it('returns the invoice another transaction committed after the host transaction took its snapshot', function () {
    lockingSetUp('mysql');
    $order = Order::create(['customer_vat' => '509999999']);
    $first = null;

    $again = lockingInStaleTransaction(
        function () use ($order, &$first) {
            $first = Moloni::invoice($order);
        },
        fn () => Moloni::invoice($order),
    );

    expect($again->id)->toBe($first?->id)
        ->and(InvoiceDocument::count())->toBe(1);
});

it('returns the pro-forma another transaction committed under the same key after the host transaction took its snapshot', function () {
    lockingSetUp('mysql');
    $order = Order::create(['customer_vat' => '509999999']);
    $first = null;

    $again = lockingInStaleTransaction(
        function () use ($order, &$first) {
            $first = Moloni::proforma($order, 'quote-1');
        },
        fn () => Moloni::proforma($order, 'quote-1'),
    );

    expect($again->id)->toBe($first?->id)
        ->and(InvoiceDocument::count())->toBe(1);
});

it('refuses to reissue an invoice paid by a receipt committed after the host transaction took its snapshot', function () {
    lockingSetUp('mysql');
    $order = Order::create(['customer_vat' => '509999999']);
    $invoice = InvoiceDocument::factory()->invoice()->issued()->create([
        'invoiceable_type' => $order->getMorphClass(), 'invoiceable_id' => $order->id,
        'company_id' => 5, 'document_id' => 8001, 'document_number' => 'GR/8001',
        'expected_total_cents' => 12300, 'customer_id' => 301, 'customer_vat' => '509999999',
    ]);

    $e = lockingInStaleTransaction(
        fn () => Moloni::receipt(Order::create(), [[$invoice, 12300]], new PaymentData('transfer', Carbon::now(), 12300)),
        fn () => catchMoloniException(fn () => Moloni::reissue($invoice)),
    );

    expect($e->getMessage())->toContain('Cannot reissue GR/8001')
        ->and($invoice->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(InvoiceDocument::where('type', DocumentType::Invoice)->count())->toBe(1);
});
