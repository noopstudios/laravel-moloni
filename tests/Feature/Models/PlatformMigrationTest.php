<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Tests\Concurrency;

afterEach(function () {
    // The rollback after each test restores the old index, which these rows cannot satisfy.
    InvoiceDocument::query()->delete();
    Concurrency::tearDown();
});

/**
 * Adds the platform to a table that already has documents, on the default connection.
 */
function platformMigrateExistingRows(): void
{
    $path = __DIR__.'/../../../database/migrations/2026_12_31_000001_add_platform_to_invoice_documents_table.php';
    /** @var callable(): void $down */
    $down = [require $path, 'down'];
    /** @var callable(): void $up */
    $up = [require $path, 'up'];
    $down();

    foreach ([[5, 7001], [6, 7001], [5, null], [5, null], [null, null]] as $index => [$companyId, $documentId]) {
        DB::table('invoice_documents')->insert([
            'type' => 'invoice',
            'operation_key' => "invoice:order:{$index}:1",
            'status' => $documentId === null ? 'failed' : 'issued',
            'reference' => "#ORDER-{$index}",
            'expected_total_cents' => 12300,
            'company_id' => $companyId,
            'document_id' => $documentId,
        ]);
    }

    $up();
}

dataset('platform servers', ['the default database' => [null], ...array_combine(Concurrency::DRIVERS, array_map(fn (string $driver) => [$driver], Concurrency::DRIVERS))]);

it('keeps existing documents as classic and scopes their uniqueness by platform', function (?string $driver) {
    if ($driver !== null) {
        Concurrency::setUp($driver);
    }

    platformMigrateExistingRows();

    expect(InvoiceDocument::query()->pluck('platform')->all())->toBe(array_fill(0, 5, 'classic'));

    $other = InvoiceDocument::factory()->issued()->create(['platform' => 'on', 'company_id' => 5, 'document_id' => 7001]);

    expect($other->fresh()?->platform)->toBe('on')
        ->and(fn () => InvoiceDocument::factory()->issued()->create(['company_id' => 5, 'document_id' => 7001]))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => InvoiceDocument::factory()->issued()->create(['platform' => 'on', 'company_id' => 5, 'document_id' => 7001]))->toThrow(UniqueConstraintViolationException::class);
})->with('platform servers');
