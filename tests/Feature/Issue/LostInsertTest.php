<?php

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Tests\Fixtures\Order;

use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

beforeEach(function () {
    Http::preventStrayRequests();
    useIssueSettings();
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    Queue::fake();
    fakeMoloniIssuing();
});

/** A platform whose lookups may miss a document for five minutes after its insert. */
function liSlowPlatform(): void
{
    app()->bind(Platform::class, fn () => new class extends ClassicPlatform
    {
        public function absenceProvenAfterSeconds(): int
        {
            return 300;
        }
    });
}

/** An invoice whose insert was sent now, with an uncertain outcome. */
function liUncertain(DocumentStatus $status = DocumentStatus::Unknown): InvoiceDocument
{
    $document = Moloni::invoice(Order::create(['customer_vat' => '509999999']));
    $document->fill(['status' => $status, 'insert_sent_at' => now(), 'attempts' => 1, 'error_type' => 'unknown', 'error_message' => 'Lost.'])->save();

    return $document;
}

function liInserts(): int
{
    return count(moloniRequests('invoices/insert'));
}

it('does not send a lost document again until its absence is proven', function (DocumentStatus $status) {
    liSlowPlatform();
    $document = liUncertain($status);
    travel(20)->seconds();

    runIssueJob($document)->assertReleased(delay: 280);

    $document->refresh();
    expect($document->status)->toBe($status)
        ->and($document->attempts)->toBe(1)
        ->and($document->error_message)->toBe('Lost.')
        ->and(liInserts())->toBe(0);

    travel(280)->seconds();
    runIssueJob($document)->assertNotReleased();

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(liInserts())->toBe(1);
})->with([DocumentStatus::Unknown, DocumentStatus::Issuing]);

it('does not send the reissue of a lost document until the absence of the lost one is proven', function () {
    liSlowPlatform();
    $lost = liUncertain();
    travel(10)->seconds();
    $new = Moloni::reissue($lost);

    runIssueJob($new)->assertReleased(delay: 290);

    $new->refresh();
    expect($new->status)->toBe(DocumentStatus::Pending)
        ->and($new->attempts)->toBe(0)
        ->and(liInserts())->toBe(0);

    travel(290)->seconds();
    runIssueJob($new);

    expect($new->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(liInserts())->toBe(1);
});

it('never fails a lost document, which would free its invoiceable, before its absence is proven', function () {
    liSlowPlatform();
    $document = liUncertain();
    useMoloniSettings(['maturity_dates' => []]);

    runIssueJob($document)->assertReleased(delay: 300);

    expect($document->fresh()?->status)->toBe(DocumentStatus::Unknown);
});

it('adopts a lost document as soon as it is found', function () {
    liSlowPlatform();
    $document = liUncertain();
    Http::swap(new Factory);
    fakeMoloniIssuing(['*/invoices/getAll/*' => [moloniDocumentRow(['document_set_id' => 41])]]);

    runIssueJob($document)->assertNotReleased();

    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Issued)
        ->and($document->document_id)->toBe(7001)
        ->and(liInserts())->toBe(0);
});

it('does not wait after a refused insert, which issued nothing', function () {
    liSlowPlatform();
    $document = liUncertain(DocumentStatus::Failed);
    Moloni::retry($document);

    runIssueJob($document)->assertNotReleased();

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(liInserts())->toBe(1);
});

it('does not wait on classic, which shows a document at once', function () {
    $document = liUncertain();

    runIssueJob($document)->assertNotReleased();

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued)
        ->and(liInserts())->toBe(1);
});
