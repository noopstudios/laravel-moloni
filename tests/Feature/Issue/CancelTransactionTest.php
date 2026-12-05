<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Events\DocumentVoided;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;

// As a host app's tests run: every test wrapped in a transaction that is rolled back afterwards.
uses(DatabaseTransactions::class);

beforeEach(function () {
    Http::preventStrayRequests();
    useIssueSettings();
    Event::fake([DocumentVoided::class]);
});

function ctIssued(): InvoiceDocument
{
    return InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 5, 'document_id' => 8001]);
}

function ctFake(): void
{
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/documents/documentCancel/*' => ['valid' => 1],
    ]);
}

it('ignores the test wrapping transaction by default', function () {
    ctFake();
    $document = ctIssued();

    expect(config('moloni.allow_transactions_in_tests'))->toBeFalse()
        ->and(DB::transactionLevel())->toBe(1)
        ->and(Moloni::cancel($document, 'Order cancelled')->status)->toBe(DocumentStatus::Voided);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/documents/documentCancel/'));
});

it('refuses a transaction the application opened inside the wrapping one', function () {
    ctFake();
    $document = ctIssued();

    expect(fn () => DB::transaction(fn () => Moloni::cancel($document, 'Order cancelled')))->toThrow(LogicException::class)
        ->and($document->fresh()?->status)->toBe(DocumentStatus::Issued);
    Http::assertNothingSent();
});

it('cancels from an after-commit callback of an application transaction', function () {
    ctFake();
    $document = ctIssued();
    $cancelled = null;

    DB::transaction(function () use ($document, &$cancelled) {
        DB::afterCommit(function () use ($document, &$cancelled) {
            $cancelled = Moloni::cancel($document, 'Order cancelled');
        });

        expect($cancelled)->toBeNull();
    });

    expect($cancelled?->status)->toBe(DocumentStatus::Voided)
        ->and(DB::transactionLevel())->toBe(1);
});

it('allows any transaction in tests when allow_transactions_in_tests is true', function () {
    config(['moloni.allow_transactions_in_tests' => true]);
    ctFake();
    $document = ctIssued();

    expect(DB::transaction(fn () => Moloni::cancel($document, 'Order cancelled'))->status)->toBe(DocumentStatus::Voided);
});

it('counts every transaction outside tests, whatever the configuration', function (bool $allowed) {
    config(['moloni.allow_transactions_in_tests' => $allowed]);
    ctFake();
    $document = ctIssued();
    $environment = app()->environment();
    app()->instance('env', 'production');

    try {
        expect(app()->runningUnitTests())->toBeFalse()
            ->and(fn () => Moloni::cancel($document, 'Order cancelled'))->toThrow(LogicException::class);
    } finally {
        app()->instance('env', $environment);
    }

    expect($document->fresh()?->status)->toBe(DocumentStatus::Issued);
    Http::assertNothingSent();
})->with(['allowed' => true, 'not allowed' => false]);

it('applies the same rule to the fake', function () {
    Moloni::fake();
    $document = InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 77, 'document_id' => 5555]);

    expect(fn () => DB::transaction(fn () => Moloni::cancel($document, 'Order cancelled')))->toThrow(LogicException::class)
        ->and(Moloni::cancel($document, 'Order cancelled')->status)->toBe(DocumentStatus::Voided);
});
