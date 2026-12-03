<?php

/*
 * Two real transactions interleaved, on MySQL/InnoDB and PostgreSQL, which SQLite cannot show: a
 * credit note that waited for its origin's lock while another credit note was recorded on it must
 * still see that one, so it neither credits a line twice nor takes the same "/NC{n}" reference.
 * See tests/Concurrency.php for the variables; the tests are skipped without them.
 */

use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Noop\Moloni\Data\CreditLine;
use Noop\Moloni\Data\CustomerData;
use Noop\Moloni\Data\InvoiceData;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Tests\Concurrency;

use function Pest\Laravel\travelTo;

function cncSetUp(string $driver): void
{
    Concurrency::setUp($driver);
    Http::preventStrayRequests();
    Http::fake();
    Queue::fake();
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43, 'credit_note' => 44]]);
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    Event::fake([DocumentIssued::class, DocumentFailed::class]);
}

afterEach(fn () => Concurrency::tearDown());

/**
 * An issued invoice or invoice-receipt (Moloni id 8001): 3 × "Consulting" at 10.00 and 2 ×
 * "Support" at 5.00, both at 23% (36.90 + 12.30 = 49.20).
 */
function cncOrigin(DocumentType $type = DocumentType::Invoice): InvoiceDocument
{
    return InvoiceDocument::factory()->issued()->create([
        'type' => $type, 'company_id' => 5, 'document_id' => 8001, 'document_number' => 'GR/8001', 'reference' => '#ORDER-1',
        'expected_total_cents' => 4920, 'customer_id' => 301, 'customer_vat' => '509999999',
        'payload' => ['invoice' => (new InvoiceData(
            new CustomerData('C1', '509999999', 'Acme Lda', null, null, null, null),
            [new InvoiceLine('Consulting', 3, '10', 23), new InvoiceLine('Support', 2, '5', 23)],
        ))->toArray(), 'payment' => null, 'due_in_days' => 0],
    ]);
}

/**
 * Starts the host's transaction on the second connection and reads: REPEATABLE READ fixes its
 * snapshot here, before the first connection commits anything else.
 */
function cncHostTransaction(int $links): Connection
{
    $t2 = DB::connection('t2');
    $t2->beginTransaction();
    expect($t2->table('invoice_document_links')->count())->toBe($links)
        ->and($t2->table('invoice_documents')->count())->toBe($links + 1);

    return $t2;
}

/**
 * Runs $credit in a forked second client, which holds the origin's lock a little while it records
 * its credit note. Returns what waits for the child and gives back the credit note's id.
 *
 * @param  Closure(): InvoiceDocument  $credit
 * @return Closure(): string
 */
function cncHoldingOrigin(Closure $credit): Closure
{
    [$wait, $ready] = Concurrency::fork(function (Closure $ready) use ($credit): string {
        InvoiceDocument::creating(function () use ($ready) {
            $ready();
            usleep(1_000_000);
        });

        return (string) $credit()->id;
    });
    expect($ready())->toBeTrue();

    return $wait;
}

/**
 * Runs $call inside a host transaction that read the links before the other client committed its
 * credit note; the host transaction is committed unless $call throws.
 */
function cncInHostTransaction(Closure $call): float
{
    return Concurrency::timed(fn () => DB::transaction(function () use ($call) {
        DB::table('invoice_document_links')->count();
        $call();
    }));
}

it('refuses to credit again what another transaction credited while this one waited for the origin', function (string $driver) {
    Concurrency::requireFork();
    cncSetUp($driver);
    $origin = cncOrigin();
    $wait = cncHoldingOrigin(fn () => Moloni::creditNote($origin));

    $waited = cncInHostTransaction(function () use ($origin) {
        expect(fn () => Moloni::creditNote($origin))->toThrow(InvalidArgumentException::class, 'Nothing is left');
    });

    expect($waited)->toBeGreaterThan(0.5)
        ->and(InvoiceDocument::where('type', DocumentType::CreditNote)->sole()->id)->toBe((int) $wait());
    Http::assertNothingSent();
})->with(Concurrency::DRIVERS);

it('numbers a credit note after the one another transaction recorded while this one waited for the origin', function (string $driver) {
    Concurrency::requireFork();
    cncSetUp($driver);
    $origin = cncOrigin();
    $wait = cncHoldingOrigin(fn () => Moloni::creditNote($origin, [new CreditLine(0, 3)]));
    $second = null;

    $waited = cncInHostTransaction(function () use ($origin, &$second) {
        $second = Moloni::creditNote($origin, [new CreditLine(1, 2)]);
    });

    $first = InvoiceDocument::findOrFail((int) $wait());
    expect($waited)->toBeGreaterThan(0.5)
        ->and($first->reference)->toBe('#ORDER-1/NC1')
        ->and($second?->reference)->toBe('#ORDER-1/NC2')
        // What the invoice still owed once the first credit note claimed its 36.90.
        ->and($second?->links()->sole()->amount_cents)->toBe(1230);
})->with(Concurrency::DRIVERS);

/*
 * MySQL only from here: credit notes requested inside a host transaction whose REPEATABLE READ
 * snapshot predates another credit note. PostgreSQL at READ COMMITTED takes a snapshot per
 * statement, so there these would pass without exercising any lock.
 */

it('refuses to credit again what another transaction credited after this one took its snapshot', function () {
    cncSetUp('mysql');
    $origin = cncOrigin();
    $t2 = cncHostTransaction(0);

    // T1 commits a credit note for everything.
    $first = Moloni::creditNote($origin);

    DB::setDefaultConnection('t2');

    try {
        expect(fn () => Moloni::creditNote($origin))->toThrow(InvalidArgumentException::class, 'Nothing is left')
            ->and(fn () => Moloni::creditNote($origin, [new CreditLine(1, 1)]))->toThrow(InvalidArgumentException::class, 'at most 0');
    } finally {
        $t2->rollBack();
        DB::setDefaultConnection('t1');
    }

    expect(InvoiceDocument::where('type', DocumentType::CreditNote)->sole()->is($first))->toBeTrue();
    Http::assertNothingSent();
});

it('numbers a credit note after the one another transaction committed after this one took its snapshot', function () {
    cncSetUp('mysql');
    $origin = cncOrigin();
    $t2 = cncHostTransaction(0);

    // T1 commits a credit note for the first line.
    $first = Moloni::creditNote($origin, [new CreditLine(0, 3)]);

    DB::setDefaultConnection('t2');

    try {
        $second = Moloni::creditNote($origin, [new CreditLine(1, 2)]);
        $reference = $second->reference;
        $claim = $second->links()->sole()->amount_cents;
    } finally {
        $t2->rollBack();
        DB::setDefaultConnection('t1');
    }

    expect($first->reference)->toBe('#ORDER-1/NC1')
        ->and($reference)->toBe('#ORDER-1/NC2')
        // What the invoice still owed once the first credit note claimed its 36.90.
        ->and($claim)->toBe(1230);
});

it('refuses to retry a failed credit note for lines another transaction credited after this one took its snapshot', function () {
    cncSetUp('mysql');
    // An invoice-receipt: nothing is open on it, so only the credited quantities can refuse the retry.
    $origin = cncOrigin(DocumentType::InvoiceReceipt);
    $failed = Moloni::creditNote($origin, [new CreditLine(0, 3)]);
    $failed->fill(['status' => DocumentStatus::Failed])->save();
    $t2 = cncHostTransaction(1);

    // T1 commits another credit note for the same line, which the failed one no longer holds.
    Moloni::creditNote($origin, [new CreditLine(0, 3)]);

    DB::setDefaultConnection('t2');

    try {
        expect(catchMoloniException(fn () => Moloni::retry($failed))->getMessage())->toContain('no longer fits')->toContain('at most 0');
    } finally {
        $t2->rollBack();
        DB::setDefaultConnection('t1');
    }

    expect($failed->fresh()?->status)->toBe(DocumentStatus::Failed);
});
