<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Noop\Moloni\Catalog\MoloniProducts;
use Noop\Moloni\Data\CatalogProduct;
use Noop\Moloni\Enums\FailureType;

beforeEach(function () {
    useFakeMoloniCredentials();
    Http::preventStrayRequests();
    useMoloniSettings(['company_id' => 5, 'default_unit_id' => 61]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function moloniProduct(array $overrides = []): array
{
    return [
        'product_id' => 301, 'company_id' => 5, 'category_id' => 51, 'reference' => 'SMS', 'name' => 'Envio de SMS',
        'price' => 0.025, 'exemption_reason' => '',
        'taxes' => [['tax_id' => 82, 'value' => 0.00575, 'tax' => ['tax_id' => 82, 'type' => 1, 'value' => 23]]],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $endpoints
 */
function fakeMoloniProducts(array $endpoints): void
{
    Http::fake([
        '*/grant/*' => moloniGrant(),
        '*/taxes/getAll/*' => [['tax_id' => 82, 'type' => 1, 'saft_type' => 1, 'value' => 23, 'fiscal_zone' => 'PT', 'active_by_default' => 1]],
        '*/taxExemptions/getAll/*' => [['code' => 'M07', 'at_code' => 'M07']],
        ...$endpoints,
    ]);
}

function sentTo(string $endpoint): int
{
    return Http::recorded(fn (Request $request) => str_contains($request->url(), "/{$endpoint}/"))->count();
}

it('reads a product of the company by its id', function () {
    fakeMoloniProducts(['*/products/getOne/*' => moloniProduct()]);

    $product = app(MoloniProducts::class)->find(301);

    expect($product)->toEqual(new CatalogProduct(301, 'SMS', 'Envio de SMS', '0.025', 23.0, null, 51));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/products/getOne/')
        && $request['product_id'] === 301 && $request['company_id'] === 5);
});

it('finds no product when Moloni answers with none, another one or one of another company', function (array $answer) {
    fakeMoloniProducts(['*/products/getOne/*' => Http::response($answer)]);

    expect(app(MoloniProducts::class)->find(301))->toBeNull();
})->with([
    'none' => [[]],
    'another product' => [['product_id' => 302, 'company_id' => 5, 'reference' => 'X', 'name' => 'X', 'price' => 1, 'taxes' => []]],
    'another company' => [['product_id' => 301, 'company_id' => 6, 'reference' => 'X', 'name' => 'X', 'price' => 1, 'taxes' => []]],
    'no company' => [['product_id' => 301, 'reference' => 'X', 'name' => 'X', 'price' => 1, 'taxes' => []]],
]);

it('reads the VAT and the price as Moloni holds them', function (array $row, ?string $price, ?float $rate, ?string $exemption) {
    fakeMoloniProducts(['*/products/getOne/*' => moloniProduct($row)]);

    $product = app(MoloniProducts::class)->find(301);

    expect($product?->unitNetPrice)->toBe($price)
        ->and($product?->taxRate)->toBe($rate)
        ->and($product?->exemptionReason)->toBe($exemption);
})->with([
    'no tax' => [['taxes' => [], 'exemption_reason' => 'M07', 'price' => '120.00000'], '120', 0.0, 'M07'],
    'five decimals' => [['price' => 8.13008], '8.13008', 23.0, null],
    'a small float' => [['price' => 0.00001], '0.00001', 23.0, null],
    'a free product' => [['price' => 0], '0', 23.0, null],
    'two taxes' => [['taxes' => [['tax' => ['type' => 1, 'value' => 23]], ['tax' => ['type' => 1, 'value' => 5]]]], '0.025', null, null],
    'a fixed amount' => [['taxes' => [['tax' => ['type' => 2, 'value' => 3]]]], '0.025', null, null],
    'no price' => [['price' => null], null, 23.0, null],
]);

it('searches products, leaving out the empty row of a search without results', function () {
    fakeMoloniProducts(['*/products/getBySearch/*' => Http::sequence()
        ->push([moloniProduct(), moloniProduct(['product_id' => 305, 'reference' => 'SMS-2'])])
        ->push([[]])]);
    $products = app(MoloniProducts::class);

    expect(array_map(fn ($product) => $product->id, $products->search(' sms ')))->toBe([301, 305])
        ->and($products->search('nothing'))->toBe([])
        ->and($products->search('  '))->toBe([]);

    expect(sentTo('products/getBySearch'))->toBe(2);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/products/getBySearch/') && $request['search'] === 'sms' && $request['company_id'] === 5);
});

it('creates a service product in the category given', function () {
    fakeMoloniProducts(['*/products/getByReference/*' => Http::response([]), '*/products/insert/*' => ['valid' => 1, 'product_id' => 401]]);

    $product = app(MoloniProducts::class)->createService(' SMS ', 'Envio de SMS', '0.0250', 23, 77);

    expect($product->id)->toBe(401)
        ->and($product->reference)->toBe('SMS')
        ->and($product->unitNetPrice)->toBe('0.025')
        ->and($product->taxRate)->toBe(23.0)
        ->and($product->categoryId)->toBe(77);
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/products/insert/') && $request->data() === [
        'category_id' => 77, 'type' => 2, 'name' => 'Envio de SMS', 'reference' => 'SMS', 'price' => 0.025, 'unit_id' => 61, 'has_stock' => 0,
        'taxes' => [['tax_id' => 82, 'value' => 23.0, 'order' => 1, 'cumulative' => 0]],
        'company_id' => 5,
    ]);
});

it('creates a product without VAT with its exemption', function () {
    fakeMoloniProducts(['*/products/getByReference/*' => Http::response([]), '*/products/insert/*' => ['valid' => 1, 'product_id' => 401]]);

    expect(app(MoloniProducts::class)->createService('FORM', 'Formação', '100', 0, 77, 'M07'))
        ->toEqual(new CatalogProduct(401, 'FORM', 'Formação', '100', 0.0, 'M07', 77));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/products/insert/')
        && $request['exemption_reason'] === 'M07' && ! isset($request['taxes']));
});

it('refuses a reference Moloni already has, without creating anything', function () {
    fakeMoloniProducts(['*/products/getByReference/*' => [moloniProduct(['reference' => 'sms '])]]);

    $e = catchMoloniException(fn () => app(MoloniProducts::class)->createService('SMS', 'Envio de SMS', '0.025', 23, 77));

    expect($e->type)->toBe(FailureType::Validation)
        ->and($e->getMessage())->toContain('SMS')
        ->and(sentTo('products/insert'))->toBe(0);
});

it('finds the product created when the answer to its insert is lost', function () {
    fakeMoloniProducts([
        '*/products/getByReference/*' => Http::sequence()->push([])->push([moloniProduct(['product_id' => 401])]),
        '*/products/insert/*' => Http::response('', 502),
    ]);

    expect(app(MoloniProducts::class)->createService('SMS', 'Envio de SMS', '0.025', 23, 77)->id)->toBe(401)
        ->and(sentTo('products/insert'))->toBe(1);
});

it('is Unknown when a lost insert cannot be found', function () {
    fakeMoloniProducts(['*/products/getByReference/*' => Http::response([]), '*/products/insert/*' => Http::response('', 502)]);

    expect(catchMoloniException(fn () => app(MoloniProducts::class)->createService('SMS', 'Envio de SMS', '0.025', 23, 77))->type)->toBe(FailureType::Unknown)
        ->and(sentTo('products/insert'))->toBe(1);
});

it('creates nothing without a default unit, or with an exemption that does not go with the VAT', function (array $settings, float $rate, ?string $exemption) {
    useMoloniSettings($settings);
    fakeMoloniProducts(['*/products/getByReference/*' => Http::response([])]);

    expect(catchMoloniException(fn () => app(MoloniProducts::class)->createService('SMS', 'Envio de SMS', '0.025', $rate, 77, $exemption))->type)->toBe(FailureType::Validation)
        ->and(sentTo('products/insert'))->toBe(0);
})->with([
    'no unit' => [['default_unit_id' => null], 23.0, null],
    'taxed with an exemption' => [[], 23.0, 'M07'],
    'no VAT nor exemption' => [[], 0.0, null],
    'an unknown exemption' => [[], 0.0, 'M99'],
]);

it('refuses everything without a company, or on Moloni ON', function (array $settings, string $platform) {
    useMoloniSettings($settings);
    config(['moloni.platform' => $platform]);
    Http::fake();
    $products = app(MoloniProducts::class);

    foreach ([
        fn () => $products->find(1),
        fn () => $products->findByReference('SMS'),
        fn () => $products->search('sms'),
        fn () => $products->createService('SMS', 'SMS', '1', 23, 77),
    ] as $call) {
        expect(catchMoloniException($call)->type)->toBe(FailureType::Validation);
    }

    Http::assertNothingSent();
})->with([
    'no company' => [['company_id' => null], 'classic'],
    'Moloni ON' => [[], 'on'],
]);
