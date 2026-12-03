<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Noop\Moloni\Actions\RequestCreditNote;
use Noop\Moloni\Data\CreditLine;
use Noop\Moloni\Data\KnownDocument;
use Noop\Moloni\Data\PaymentData;
use Noop\Moloni\Enums\DocumentStatus;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Events\DocumentFailed;
use Noop\Moloni\Events\DocumentIssued;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Facades\Moloni;
use Noop\Moloni\Models\InvoiceDocument;
use Noop\Moloni\Models\InvoiceDocumentLink;
use Noop\Moloni\Tests\Fixtures\Order;

use function Pest\Laravel\travelTo;

beforeEach(function () {
    Http::preventStrayRequests();
    useIssueSettings(['document_sets' => ['invoice' => 41, 'invoice_receipt' => 42, 'receipt' => 43, 'credit_note' => 44]]);
    travelTo(Carbon::parse('2026-05-04 10:00:00'));
    Event::fake([DocumentIssued::class, DocumentFailed::class]);
});

/**
 * An invoice issued outside the package, as documents/getOne returns it: "Support" 2 × 5.00,
 * "Consulting" 3 × 8.13008 and "Exempt" 1 × 5.00 (M07), totalling 47.30, in that order.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function adoptInvoiceRow(int $id = 8001, array $overrides = []): array
{
    $tax = ['tax_id' => 82, 'value' => 23, 'order' => 1, 'cumulative' => 0];

    return moloniDocumentRow([
        'document_id' => $id,
        'company_id' => 5,
        'document_type_id' => 1,
        'document_set_id' => 41,
        'document_set_name' => 'FT',
        'number' => $id - 8000,
        'date' => '2026-04-20T00:00:00+0000',
        'expiration_date' => '2026-05-20T00:00:00+0000',
        'our_reference' => "#LEGACY-{$id}",
        'entity_number' => 'C1',
        'entity_name' => 'Acme Lda',
        'gross_value' => 39.39,
        'net_value' => 47.3,
        'reconciled_value' => 0,
        'reverse_associated_documents' => [],
        'products' => [
            ['document_product_id' => $id * 10 + 1, 'product_id' => 900, 'name' => 'Support', 'qty' => 2, 'price' => 5, 'discount' => 0, 'exemption_reason' => '', 'taxes' => [$tax]],
            ['document_product_id' => $id * 10 + 2, 'product_id' => 901, 'name' => 'Consulting', 'qty' => 3, 'price' => 8.13008, 'discount' => 0, 'exemption_reason' => '', 'taxes' => [$tax]],
            ['document_product_id' => $id * 10 + 3, 'product_id' => 902, 'name' => 'Exempt', 'qty' => 1, 'price' => 5, 'discount' => 0, 'exemption_reason' => 'M07', 'taxes' => []],
        ],
        ...$overrides,
    ]);
}

/**
 * A receipt or credit note of customer 301, without our_reference.
 *
 * @param  list<array{0: int, 1: float}>  $associated  Moloni id, value.
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function adoptSettlingRow(int $id, int $typeId, array $associated, array $overrides = []): array
{
    return moloniDocumentRow([
        'document_id' => $id,
        'company_id' => 5,
        'document_type_id' => $typeId,
        'document_set_id' => $typeId === 2 ? 43 : 44,
        'document_set_name' => $typeId === 2 ? 'RC' : 'NC',
        'number' => $id % 100,
        'date' => '2026-04-25T00:00:00+0000',
        'our_reference' => '',
        'net_value' => array_sum(array_column($associated, 1)),
        'associated_documents' => array_map(fn (array $entry) => ['associated_id' => $entry[0], 'value' => $entry[1]], $associated),
        ...$overrides,
    ]);
}

/**
 * Moloni answering documents/getOne with the given rows, by id, and inserting credit notes
 * 9501, 9502, … (read back as NC/1 for $creditTotal).
 *
 * @param  array<int, array<string, mixed>|Closure(): array<string, mixed>>  $rows
 */
function adoptFake(array $rows, float $creditTotal = 0): void
{
    $nextId = 9501;

    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/creditNotes/insert/*' => function () use (&$nextId) {
            return Http::response(['valid' => 1, 'document_id' => $nextId++]);
        },
        '*/documents/getAll/*' => Http::response([]),
        '*/documents/getOne/*' => function (Request $request) use ($rows, $creditTotal) {
            $id = (int) $request['document_id'];
            $row = $rows[$id] ?? null;

            return Http::response($id >= 9500
                ? moloniDocumentRow(['document_id' => $id, 'document_type_id' => 3, 'document_set_id' => 44, 'document_set_name' => 'NC', 'number' => 1, 'our_reference' => '', 'net_value' => $creditTotal])
                : ($row instanceof Closure ? $row() : $row ?? []));
        },
    ]);
}

function adoptOrder(): Order
{
    return Order::create(['customer_vat' => '509999999']);
}

/**
 * @param  list<array{0: InvoiceDocument, 1: int}>  $allocations
 */
function adoptKnown(DocumentType $type, int $documentId, int $totalCents, array $allocations = [], ?Order $order = null): InvoiceDocument
{
    return Moloni::adoptKnown(new KnownDocument($type, $documentId, 777, "#KNOWN-{$documentId}", "K/{$documentId}", $totalCents, '509999999', Carbon::parse('2026-04-20'), $allocations), $order);
}

it('adopts an invoice with its request rebuilt in Moloni order, and credits its lines later', function () {
    adoptFake([8001 => adoptInvoiceRow()], creditTotal: 10.0);
    $order = adoptOrder();

    $invoice = Moloni::adopt(DocumentType::Invoice, 8001, $order);

    expect($invoice->fresh()?->getAttributes())->toMatchArray([
        'type' => 'invoice',
        'status' => 'issued',
        'operation_key' => 'adopt:5:8001',
        'active_key' => $order->getMorphClass().':'.$order->id.':invoice',
        'company_id' => 5,
        'document_set_id' => 41,
        'document_id' => 8001,
        'document_number' => 'FT/1',
        'reference' => '#LEGACY-8001',
        'expected_total_cents' => 4730,
        'customer_id' => 301,
        'customer_number' => 'C1',
        'customer_vat' => '509999999',
        'attempts' => 0,
    ])
        ->and($invoice->issued_at?->toDateString())->toBe('2026-04-20')
        ->and($invoice->insert_sent_at?->toDateString())->toBe('2026-04-20')
        ->and($invoice->due_at?->toDateString())->toBe('2026-05-20')
        ->and(array_column($invoice->payload['invoice']['lines'] ?? [], 'name'))->toBe(['Support', 'Consulting', 'Exempt'])
        ->and($invoice->payload['invoice']['lines'][1] ?? null)->toMatchArray(['quantity' => 3.0, 'unitNetPrice' => '8.13008', 'taxRate' => 23.0, 'productId' => 901])
        ->and($invoice->payload['invoice']['lines'][2] ?? null)->toMatchArray(['taxRate' => 0.0, 'exemptionReason' => 'M07'])
        ->and($invoice->payload['due_in_days'] ?? null)->toBe(30)
        ->and($invoice->payload['adopted'] ?? null)->toBe(['source' => 'moloni', 'creditable' => true, 'reconciled_cents' => 0, 'reverse_document_ids' => []]);
    // Hosts email documents on DocumentIssued: an adopted one was sent long ago.
    Event::assertNotDispatched(DocumentIssued::class);

    $credit = Moloni::creditNote($invoice, [new CreditLine(1, 1)], reason: 'Returned')->fresh();

    expect($credit?->status)->toBe(DocumentStatus::Issued)
        ->and(moloniRequests('creditNotes/insert')[0]->data())->toMatchArray([
            'customer_id' => 301,
            'our_reference' => '#LEGACY-8001/NC1',
            'notes' => 'Returned',
            'products' => [['product_id' => 901, 'name' => 'Consulting', 'qty' => 1.0, 'price' => 8.13008, 'related_id' => 80012, 'taxes' => [['tax_id' => 82, 'value' => 23.0, 'order' => 1, 'cumulative' => 0]]]],
            'associated_documents' => [['associated_id' => 8001, 'value' => 10.0]],
        ]);
});

it('returns the same row when adopted again, without reading Moloni', function () {
    adoptFake([8001 => adoptInvoiceRow()]);
    $order = adoptOrder();

    $first = Moloni::adopt(DocumentType::Invoice, 8001, $order);
    $again = Moloni::adopt(DocumentType::Invoice, 8001, $order);

    expect($again->is($first))->toBeTrue()
        ->and(InvoiceDocument::query()->count())->toBe(1)
        ->and(moloniRequests('documents/getOne'))->toHaveCount(1);

    $otherOrder = catchMoloniException(fn () => Moloni::adopt(DocumentType::Invoice, 8001, adoptOrder()));
    $otherType = catchMoloniException(fn () => Moloni::adopt(DocumentType::InvoiceReceipt, 8001, $order));
    $noOrder = catchMoloniException(fn () => Moloni::adopt(DocumentType::Invoice, 8001));

    expect([$otherOrder->type, $otherType->type, $noOrder->type])->toBe([FailureType::Validation, FailureType::Validation, FailureType::Validation])
        ->and($otherOrder->getMessage())->toContain('already in the package')
        ->and(InvoiceDocument::query()->count())->toBe(1);
});

it('returns the row a concurrent adoption inserted first', function () {
    $order = adoptOrder();
    $winner = null;
    adoptFake([8001 => function () use ($order, &$winner) {
        // The other adoption commits between this one's first read and its insert.
        $winner ??= InvoiceDocument::factory()->issued()->create([
            'invoiceable_type' => $order->getMorphClass(),
            'invoiceable_id' => $order->id,
            'company_id' => 5,
            'document_id' => 8001,
        ]);

        return adoptInvoiceRow();
    }]);

    $adopted = Moloni::adopt(DocumentType::Invoice, 8001, $order);

    expect($adopted->is($winner))->toBeTrue()
        ->and(InvoiceDocument::query()->count())->toBe(1);
});

it('returns an existing row when it is issued or superseded, and refuses it otherwise', function (DocumentStatus $status, bool $returned) {
    adoptFake([]);
    $existing = InvoiceDocument::factory()->invoice()->create(['status' => $status, 'company_id' => 5, 'document_id' => 8001]);

    $call = fn () => Moloni::adopt(DocumentType::Invoice, 8001);

    if ($returned) {
        expect($call()->is($existing))->toBeTrue();
    } else {
        $e = catchMoloniException($call);

        expect($e->type)->toBe(FailureType::Validation)
            ->and($e->getMessage())->toBe('The Moloni document 8001 is already in the package, but not as an issued document.');
    }

    expect(InvoiceDocument::query()->count())->toBe(1);
    Http::assertNothingSent();
})->with([
    'issued' => [DocumentStatus::Issued, true],
    'superseded' => [DocumentStatus::Superseded, true],
    'voided' => [DocumentStatus::Voided, false],
    'unknown' => [DocumentStatus::Unknown, false],
]);

it('refuses to adopt beside a request of the package for the same reference that has no Moloni id yet', function (DocumentStatus $status) {
    adoptFake([8001 => adoptInvoiceRow()]);
    $order = adoptOrder();
    InvoiceDocument::factory()->invoice()->create([
        'invoiceable_type' => $order->getMorphClass(),
        'invoiceable_id' => $order->id,
        'status' => $status,
        'company_id' => 5,
        'reference' => '#LEGACY-8001',
    ]);

    $withoutOwner = catchMoloniException(fn () => Moloni::adopt(DocumentType::Invoice, 8001));
    $withOwner = catchMoloniException(fn () => Moloni::adopt(DocumentType::Invoice, 8001, $order));

    expect([$withoutOwner->type, $withOwner->type])->toBe([FailureType::Validation, FailureType::Validation])
        ->and($withoutOwner->getMessage())->toBe('A request for #LEGACY-8001 in the package has not been confirmed yet: reconcile it instead of adopting the document.')
        ->and($withOwner->getMessage())->toBe($withoutOwner->getMessage())
        ->and(InvoiceDocument::query()->count())->toBe(1);
})->with([
    'pending' => [DocumentStatus::Pending],
    'issuing' => [DocumentStatus::Issuing],
    'unknown' => [DocumentStatus::Unknown],
]);

it('refuses an invoice whose invoiceable already has another live document', function () {
    $order = adoptOrder();
    adoptFake([8001 => function () use ($order) {
        InvoiceDocument::query()->where('document_id', 7001)->exists() || InvoiceDocument::factory()->issued()->create([
            'invoiceable_type' => $order->getMorphClass(),
            'invoiceable_id' => $order->id,
            'company_id' => 5,
            'document_id' => 7001,
        ]);

        return adoptInvoiceRow();
    }]);

    $e = catchMoloniException(fn () => Moloni::adopt(DocumentType::Invoice, 8001, $order));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toBe('Another live document already exists for #LEGACY-8001.')
        ->and(InvoiceDocument::query()->where('document_id', 8001)->exists())->toBeFalse();
});

it('adopts a receipt with links to adopted invoices, and refuses one that settles too much or too early', function () {
    adoptFake([
        8001 => adoptInvoiceRow(8001, ['reconciled_value' => 47.3, 'reverse_associated_documents' => [['document_id' => 8101, 'value' => 47.3]]]),
        8002 => adoptInvoiceRow(8002),
        8101 => adoptSettlingRow(8101, 2, [[8001, 47.3], [8002, 10]]),
        8102 => adoptSettlingRow(8102, 2, [[8003, 5]]),
        8103 => adoptSettlingRow(8103, 2, [[8002, 37.31]]),
    ]);
    $first = Moloni::adopt(DocumentType::Invoice, 8001);
    $second = Moloni::adopt(DocumentType::Invoice, 8002);

    expect($first->adoptionGapCents())->toBe(4730);

    $owner = adoptOrder();
    $receipt = Moloni::adopt(DocumentType::Receipt, 8101, $owner);

    expect($receipt->type)->toBe(DocumentType::Receipt)
        ->and($receipt->reference)->toBe('RC/1')
        ->and($receipt->expected_total_cents)->toBe(5730)
        ->and($receipt->invoiceable?->is($owner))->toBeTrue()
        ->and($receipt->payload['allocations'] ?? null)->toBe([
            ['invoice_document_id' => $first->id, 'moloni_document_id' => 8001, 'amount_cents' => 4730],
            ['invoice_document_id' => $second->id, 'moloni_document_id' => 8002, 'amount_cents' => 1000],
        ])
        ->and($receipt->links()->orderBy('associated_document_id')->get()->map(fn (InvoiceDocumentLink $link) => [$link->associated_document_id, $link->amount_cents])->all())
        ->toBe([[$first->id, 4730], [$second->id, 1000]])
        ->and($first->outstandingCents())->toBe(0)
        ->and($second->outstandingCents())->toBe(3730)
        ->and($first->adoptionGapCents())->toBe(0)
        ->and($receipt->adoptionGapCents())->toBe(0);

    $early = catchMoloniException(fn () => Moloni::adopt(DocumentType::Receipt, 8102));
    $tooMuch = catchMoloniException(fn () => Moloni::adopt(DocumentType::Receipt, 8103));

    expect($early->getMessage())->toContain('adopt it first')
        ->and($tooMuch->getMessage())->toContain('more than the 37.30 it still owes')
        ->and(InvoiceDocument::query()->where('type', DocumentType::Receipt)->count())->toBe(1);
});

it('refuses to adopt a receipt while a receipt of the package on its invoices has no Moloni id yet', function () {
    Queue::fake();
    adoptFake([
        8001 => adoptInvoiceRow(),
        8101 => adoptSettlingRow(8101, 2, [[8001, 10.0]]),
    ]);
    $invoice = Moloni::adopt(DocumentType::Invoice, 8001);
    // Its response was lost: Moloni may have it as 8101, which reconciliation could not tell from an adopted one.
    $package = Moloni::receipt(adoptOrder(), [[$invoice, 1000]], new PaymentData('card', now(), 1000));
    $package->update(['status' => DocumentStatus::Unknown, 'insert_sent_at' => now()]);

    $e = catchMoloniException(fn () => Moloni::adopt(DocumentType::Receipt, 8101));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toBe('A receipt of the package on FT/1 has not been confirmed yet: reconcile it before adopting receipts.')
        ->and(InvoiceDocument::query()->where('type', DocumentType::Receipt)->count())->toBe(1);

    $package->update(['status' => DocumentStatus::Issued, 'document_id' => 8102]);

    expect(Moloni::adopt(DocumentType::Receipt, 8101)->status)->toBe(DocumentStatus::Issued);
});

it('counts an adopted credit note in what is left to credit', function () {
    adoptFake([
        8001 => adoptInvoiceRow(),
        // 2 of the 3 units of "Consulting" (20.00).
        8201 => adoptSettlingRow(8201, 3, [[8001, 20.0]], ['products' => [['related_id' => 80012, 'qty' => 2, 'name' => 'Consulting', 'price' => 8.13008]]]),
    ]);
    $order = adoptOrder();
    $invoice = Moloni::adopt(DocumentType::Invoice, 8001, $order);

    $credit = Moloni::adopt(DocumentType::CreditNote, 8201);

    expect($credit->invoiceable?->is($order))->toBeTrue()
        ->and($credit->payload['credit'] ?? null)->toEqual([
            'origin_document_id' => $invoice->id,
            'moloni_document_id' => 8001,
            'lines' => [['index' => 1, 'quantity' => 2.0]],
            'all' => false,
            'applied_cents' => 2000,
            'unmapped' => false,
        ])
        ->and($invoice->outstandingCents())->toBe(2730);

    expect(fn () => Moloni::creditNote($invoice, [new CreditLine(1, 2)]))
        ->toThrow(InvalidArgumentException::class, 'Line 1 of FT/1 can be credited by at most 1 more.');
});

it('adopts a credit note an invoice-receipt associates with 0, and lists it as unadopted until then', function () {
    adoptFake([
        8001 => adoptInvoiceRow(8001, [
            'document_type_id' => 27, 'document_set_id' => 42, 'document_set_name' => 'FR', 'reconciled_value' => 47.3,
            'reverse_associated_documents' => [['document_id' => 8201, 'value' => 0]],
        ]),
        // 2 of the 3 units of "Consulting": Moloni associates a credit note on an invoice-receipt with 0 (P22).
        8201 => adoptSettlingRow(8201, 3, [[8001, 0]], ['net_value' => 20.0, 'products' => [['related_id' => 80012, 'qty' => 2, 'name' => 'Consulting', 'price' => 8.13008]]]),
    ]);
    $receipt = Moloni::adopt(DocumentType::InvoiceReceipt, 8001, adoptOrder());

    // The gap cannot see it: it settles nothing.
    expect($receipt->adoptionGapCents())->toBe(0)
        ->and($receipt->unadoptedDependantIds())->toBe([8201]);

    $credit = Moloni::adopt(DocumentType::CreditNote, 8201);

    expect($credit->links()->sole()->amount_cents)->toBe(0)
        ->and($credit->payload['credit']['lines'] ?? null)->toEqual([['index' => 1, 'quantity' => 2.0]])
        ->and($credit->payload['credit']['unmapped'] ?? null)->toBeFalse()
        ->and($receipt->unadoptedDependantIds())->toBe([])
        ->and(fn () => Moloni::creditNote($receipt, [new CreditLine(1, 2)]))
        ->toThrow(InvalidArgumentException::class, 'Line 1 of FR/1 can be credited by at most 1 more.');
});

it('refuses a credit note on a reference whose adopted documents Moloni showed unadopted documents acting on', function () {
    adoptFake([
        8001 => adoptInvoiceRow(8001, ['reconciled_value' => 20.0, 'reverse_associated_documents' => [
            ['document_id' => 8201, 'value' => 20.0],
            // Cancelled: it can never be adopted, and acts on nothing.
            ['document_id' => 8202, 'value' => 5.0, 'reverse_associated_document' => ['document_id' => 8202, 'document_type_id' => 3, 'status' => 2]],
        ]]),
        // Numbered by the package before its rows were lost: a new credit note would be numbered NC1 too.
        8201 => adoptSettlingRow(8201, 3, [[8001, 20.0]], ['our_reference' => '#LEGACY-8001/NC1', 'products' => [['related_id' => 80012, 'qty' => 2, 'name' => 'Consulting', 'price' => 8.13008]]]),
    ], creditTotal: 10.0);
    $order = adoptOrder();
    $invoice = Moloni::adopt(DocumentType::Invoice, 8001, $order);
    // A reissue keeps the reference, and its credit notes are numbered across the documents sharing it.
    $invoice->update(['status' => DocumentStatus::Superseded]);
    $reissued = InvoiceDocument::factory()->issued()->create([
        'invoiceable_type' => $order->getMorphClass(),
        'invoiceable_id' => $order->id,
        'company_id' => 5,
        'reference' => '#LEGACY-8001',
        'payload' => ['invoice' => $invoice->payload['invoice'] ?? null],
    ]);

    $refused = array_map(fn (InvoiceDocument $origin) => catchMoloniException(fn () => Moloni::creditNote($origin, [new CreditLine(0, 1)])), [$invoice, $reissued]);

    expect(array_map(fn (MoloniException $e) => [$e->type, $e->getMessage()], $refused))->toBe(array_fill(0, 2, [
        FailureType::Validation,
        'Moloni has documents acting on #LEGACY-8001 that are not adopted yet: adopt them before issuing a credit note.',
    ]))
        ->and(app(RequestCreditNote::class)->hasCreditable($invoice))->toBeFalse()
        ->and(app(RequestCreditNote::class)->hasCreditable($reissued))->toBeFalse()
        ->and(InvoiceDocument::query()->where('type', DocumentType::CreditNote)->exists())->toBeFalse();

    Moloni::adopt(DocumentType::CreditNote, 8201);
    $credit = Moloni::creditNote($invoice, [new CreditLine(0, 1)]);

    expect($credit->reference)->toBe('#LEGACY-8001/NC2')
        ->and(app(RequestCreditNote::class)->hasCreditable($reissued))->toBeTrue()
        ->and(moloniRequests('creditNotes/insert'))->toHaveCount(1);
});

it('adopts a credit note whose lines it cannot match, and then credits nothing more on its origin', function () {
    adoptFake([
        8001 => adoptInvoiceRow(),
        8201 => adoptSettlingRow(8201, 3, [[8001, 10.0]], ['products' => [['related_id' => 99999, 'qty' => 1]]]),
    ]);
    $invoice = Moloni::adopt(DocumentType::Invoice, 8001);

    $credit = Moloni::adopt(DocumentType::CreditNote, 8201);

    expect($credit->payload['credit']['unmapped'] ?? null)->toBeTrue()
        ->and($credit->payload['credit']['lines'] ?? null)->toBe([])
        ->and($invoice->outstandingCents())->toBe(3730)
        ->and(app(RequestCreditNote::class)->hasCreditable($invoice))->toBeFalse()
        ->and(fn () => Moloni::creditNote($invoice, [new CreditLine(0, 1)]))
        ->toThrow(InvalidArgumentException::class, 'The document FT/1 has a credit note whose lines the package does not know; credit it in Moloni.');
});

it('reissues an adopted invoice-receipt only with a payment, which it has none of', function () {
    Queue::fake();
    adoptFake([8001 => adoptInvoiceRow(8001, ['document_type_id' => 27, 'document_set_id' => 42, 'reconciled_value' => 47.3])]);
    $receipt = Moloni::adopt(DocumentType::InvoiceReceipt, 8001, adoptOrder());

    // Paid by nature: Moloni's reconciled value is its own payment.
    expect($receipt->adoptionGapCents())->toBe(0)
        ->and($receipt->due_at)->toBeNull()
        ->and(fn () => Moloni::reissue($receipt))->toThrow(InvalidArgumentException::class, 'An invoice-receipt needs a payment.');

    $new = Moloni::reissue($receipt, new PaymentData('card', now(), 12300));

    expect($new->status)->toBe(DocumentStatus::Pending)
        ->and($receipt->fresh()?->status)->toBe(DocumentStatus::Superseded);
});

it('refuses a credit note that credits more than one document', function () {
    adoptFake([8201 => adoptSettlingRow(8201, 3, [[8001, 1.0], [8002, 1.0]])]);

    expect(catchMoloniException(fn () => Moloni::adopt(DocumentType::CreditNote, 8201))->getMessage())->toContain('credit exactly one')
        ->and(InvoiceDocument::query()->count())->toBe(0);
});

it('adopts an invoice it cannot rebuild as not creditable', function (array $overrides, string $reason) {
    adoptFake([8001 => adoptInvoiceRow(8001, $overrides)]);

    $invoice = Moloni::adopt(DocumentType::Invoice, 8001);

    expect($invoice->status)->toBe(DocumentStatus::Issued)
        ->and($invoice->payload)->not->toHaveKey('invoice')
        ->and($invoice->payload['adopted']['creditable'] ?? null)->toBeFalse()
        ->and($invoice->payload['adopted']['reason'] ?? null)->toBe($reason)
        ->and(fn () => Moloni::creditNote($invoice))
        ->toThrow(InvalidArgumentException::class, 'The document FT/1 was adopted with lines the package cannot credit; credit it in Moloni.');
})->with([
    'a line discount' => [['products' => [['document_product_id' => 1, 'product_id' => 900, 'name' => 'Support', 'qty' => 1, 'price' => 10, 'discount' => 10, 'taxes' => [['tax_id' => 82, 'value' => 23]]]]], 'line 0: has a discount'],
    'two taxes' => [['products' => [['document_product_id' => 1, 'product_id' => 900, 'name' => 'Support', 'qty' => 1, 'price' => 10, 'taxes' => [['tax_id' => 82, 'value' => 23], ['tax_id' => 83, 'value' => 5]]]]], 'line 0: more than one tax, or a cumulative one'],
    'a total Moloni computed otherwise' => [['net_value' => 47.31], 'its lines do not add up to its total'],
    'a document discount' => [['comercial_discount_value' => 1.5], 'has a comercial_discount_value'],
]);

it('refuses a document of another type, a draft, a cancelled one, or one of another company', function (array $overrides, string $message) {
    adoptFake([8001 => adoptInvoiceRow(8001, $overrides)]);

    $e = catchMoloniException(fn () => Moloni::adopt(DocumentType::Invoice, 8001));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toBe($message)
        ->and(InvoiceDocument::query()->count())->toBe(0);
})->with([
    'an invoice-receipt' => [['document_type_id' => 27], 'The Moloni document 8001 is not of the type Invoice.'],
    'a draft' => [['status' => 0], 'The Moloni document 8001 is a draft or cancelled, so it cannot be adopted.'],
    'a cancelled one' => [['status' => 2], 'The Moloni document 8001 is a draft or cancelled, so it cannot be adopted.'],
    'another company' => [['company_id' => 6], 'The Moloni document 8001 belongs to another Moloni company.'],
]);

it('adopts known documents without calling Moloni, and never acts on them in Moloni', function () {
    Queue::fake();
    $order = adoptOrder();

    $invoice = adoptKnown(DocumentType::Invoice, 501, 12300, order: $order);
    $receipt = adoptKnown(DocumentType::Receipt, 502, 2300, [[$invoice, 2300]]);
    $credit = adoptKnown(DocumentType::CreditNote, 503, 1000, [[$invoice, 1000]]);

    Http::assertNothingSent();
    Queue::assertNothingPushed();
    Event::assertNotDispatched(DocumentIssued::class);
    expect($invoice->company_id)->toBe(777)
        ->and($invoice->document_number)->toBe('K/501')
        ->and($invoice->issued_at?->toDateString())->toBe('2026-04-20')
        ->and($invoice->active_key)->not->toBeNull()
        ->and($invoice->payload)->toBe(['adopted' => ['source' => 'known', 'creditable' => false]])
        ->and($invoice->outstandingCents())->toBe(9000)
        ->and($credit->invoiceable?->is($order))->toBeTrue()
        ->and($credit->payload['credit']['unmapped'] ?? null)->toBeTrue()
        ->and($receipt->payload['allocations'][0]['amount_cents'] ?? null)->toBe(2300);

    $refusals = [
        'cancel' => fn () => Moloni::cancel($invoice, 'Wrong'),
        'pdfLink' => fn () => Moloni::pdfLink($invoice),
        'pdfBytes' => fn () => Moloni::pdfBytes($receipt),
        'creditNote' => fn () => Moloni::creditNote($invoice),
        'receipt' => fn () => Moloni::receipt($order, [[$invoice, 100]], new PaymentData('card', now(), 100)),
        'reissue' => fn () => Moloni::reissue($invoice, dueInDays: 0),
        'reconcile' => fn () => Moloni::reconcile($credit),
        'retry' => fn () => Moloni::retry($receipt),
    ];

    $refused = array_map(function (Closure $call) {
        $e = catchMoloniException($call);

        return $e->type === FailureType::Validation && str_contains($e->getMessage(), 'was adopted from what the application knew');
    }, $refusals);

    expect($refused)->toBe(array_fill_keys(array_keys($refusals), true));

    Http::assertNothingSent();
    expect(InvoiceDocument::query()->count())->toBe(3)
        ->and($invoice->fresh()?->status)->toBe(DocumentStatus::Issued);
});

it('returns the same known document when adopted again with the same values, and refuses another total', function () {
    $order = adoptOrder();
    $first = adoptKnown(DocumentType::Invoice, 501, 12300, order: $order);

    $again = adoptKnown(DocumentType::Invoice, 501, 12300, order: $order);
    $otherTotal = catchMoloniException(fn () => adoptKnown(DocumentType::Invoice, 501, 12301, order: $order));

    expect($again->is($first))->toBeTrue()
        ->and($otherTotal->type)->toBe(FailureType::Validation)
        ->and($otherTotal->getMessage())->toBe('The Moloni document 501 is already in the package with another total.')
        ->and(InvoiceDocument::query()->count())->toBe(1);
});

it('refuses to link a known document to one not adopted the same way', function () {
    $invoice = InvoiceDocument::factory()->invoice()->issued()->create(['company_id' => 777, 'document_id' => 501, 'document_number' => 'FT/1', 'expected_total_cents' => 12300]);

    $e = catchMoloniException(fn () => adoptKnown(DocumentType::Receipt, 502, 2300, [[$invoice, 2300]]));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toBe('#KNOWN-502 was adopted from what the application knew, so it can only settle or credit documents adopted the same way, and FT/1 was not.')
        ->and(InvoiceDocument::query()->count())->toBe(1);
});

it('refuses to link a document read from Moloni to a known one', function () {
    $known = adoptKnown(DocumentType::Invoice, 8001, 4730);
    $known->forceFill(['company_id' => 5])->save();
    adoptFake([8101 => adoptSettlingRow(8101, 2, [[8001, 10.0]])]);

    expect(catchMoloniException(fn () => Moloni::adopt(DocumentType::Receipt, 8101))->getMessage())
        ->toContain('was adopted from what the application knew');
});

it('lets fakes adopt, and never reuses an adopted id', function () {
    Queue::fake();
    $fake = Moloni::fake();
    adoptKnown(DocumentType::Invoice, 1000, 12300)->forceFill(['company_id' => 1])->save();

    // adopt() reads Moloni through the HTTP client, for the fake's company 1.
    adoptFake([8001 => adoptInvoiceRow(8001, ['company_id' => 1])]);
    $adopted = Moloni::adopt(DocumentType::Invoice, 8001);

    $invoice = Moloni::invoice(adoptOrder());

    expect($adopted->company_id)->toBe(1)
        ->and($adopted->payload['adopted']['creditable'] ?? null)->toBeTrue()
        ->and($invoice->document_id)->toBe(1001);
    $fake->assertIssuedCount(1);
});
