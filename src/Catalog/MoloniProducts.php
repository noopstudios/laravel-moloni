<?php

namespace Noop\Moloni\Catalog;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Data\CatalogProduct;
use Noop\Moloni\Data\InvoiceLine;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Http\MoloniConnector;
use Noop\Moloni\Resolvers\TaxResolver;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;

/**
 * The products of the configured company in classic Moloni, for an application that keeps its own
 * catalogue and sends each line's product id (InvoiceLine::$productId). Nothing is cached.
 *
 * Classic only: with Moloni ON configured every method is refused (Validation).
 */
class MoloniProducts
{
    /** The most products search() returns: one page of Moloni's. */
    private const SEARCH_LIMIT = 50;

    public function __construct(
        private readonly MoloniConnector $connector,
        private readonly MoloniSettings $settings,
        private readonly TaxResolver $taxes,
    ) {}

    /**
     * The product with the id, or null when the configured company has none. Moloni may answer an
     * unknown id with some other product, so the id and the company are checked here.
     *
     * @throws MoloniException
     */
    public function find(int $productId): ?CatalogProduct
    {
        $companyId = $this->companyId();
        $row = $this->connector->read('products/getOne', ['product_id' => $productId, 'company_id' => $companyId]);

        if ($this->id($row, 'product_id') !== $productId || $this->id($row, 'company_id') !== $companyId) {
            return null;
        }

        return $this->product($row);
    }

    /**
     * The product with exactly this reference, ignoring case and surrounding spaces as Moloni
     * does; among duplicates the oldest.
     *
     * @throws MoloniException
     */
    public function findByReference(string $reference): ?CatalogProduct
    {
        $reference = trim($reference);
        $rows = $this->connector->read('products/getByReference', ['reference' => $reference, 'exact' => 1, 'company_id' => $this->companyId()]);

        return collect($this->products($rows))
            ->filter(fn (CatalogProduct $product) => mb_strtolower($product->reference) === mb_strtolower($reference))
            ->sortBy('id')
            ->first();
    }

    /**
     * Products whose name or reference matches the term, as Moloni searches them (words by their
     * beginning, ignoring case and accents); the first 50. An empty term finds none.
     *
     * @return list<CatalogProduct>
     *
     * @throws MoloniException
     */
    public function search(string $term): array
    {
        $companyId = $this->companyId();
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        return $this->products($this->connector->read('products/getBySearch', [
            'search' => $term,
            'qty' => self::SEARCH_LIMIT,
            'offset' => 0,
            'company_id' => $companyId,
        ]));
    }

    /**
     * Creates a service product, without stock and with the default unit, in the category given.
     *
     * A reference Moloni already has is refused (Validation), never returned as if it was created:
     * use findByReference() to offer it. So after a failure the same call can be made again without
     * creating a second product. When the answer to the insert is lost, the product is looked for
     * once by its reference; if it is not found, or cannot be looked for, the failure is Unknown.
     *
     * @param  string  $unitNetPrice  Price without VAT, with at most 5 decimals.
     * @param  float  $taxRate  VAT percentage, e.g. 23; 0 requires an exemption reason.
     * @param  string|null  $exemptionReason  AT exemption code (e.g. M07) for a product without VAT.
     *
     * @throws InvalidArgumentException For an empty name or reference, or a malformed price or rate.
     * @throws MoloniException
     */
    public function createService(string $reference, string $name, string $unitNetPrice, float $taxRate, int $categoryId, ?string $exemptionReason = null): CatalogProduct
    {
        $this->companyId();
        $reference = trim($reference);

        if ($reference === '') {
            throw new InvalidArgumentException('A Moloni product needs a reference.');
        }

        $line = new InvoiceLine($name, 1, $unitNetPrice, $taxRate, $exemptionReason, $reference);

        if ($this->findByReference($reference) !== null) {
            throw new MoloniException(Message::get('Moloni already has a product with the reference :reference.', ['reference' => $reference]), FailureType::Validation);
        }

        $productId = $this->insert($line, $reference, $categoryId);

        return new CatalogProduct(
            $productId,
            $reference,
            $name,
            $this->decimal($unitNetPrice),
            $line->isZeroRated() ? 0.0 : $this->taxes->rateFor($taxRate),
            $line->isZeroRated() ? $exemptionReason : null,
            $categoryId,
        );
    }

    /**
     * Inserts the product of a line whose reference was just looked up and not found.
     *
     * @internal For createService() and ProductResolver.
     *
     * @throws MoloniException
     */
    public function insert(InvoiceLine $line, string $reference, int $categoryId): int
    {
        $unitId = $this->settings->default_unit_id
            ?? throw new MoloniException(Message::get('No default measurement unit is configured, so the product :reference cannot be created.', ['reference' => $reference]), FailureType::Validation);

        $this->taxes->assertExemption($line);
        $tax = $line->isZeroRated()
            ? ['exemption_reason' => $line->exemptionReason]
            : ['taxes' => [[
                'tax_id' => $this->taxes->taxIdFor($line->taxRate),
                'value' => $this->taxes->rateFor($line->taxRate),
                'order' => 1,
                'cumulative' => 0,
            ]]];

        try {
            $result = $this->connector->write('products/insert', [
                'category_id' => $categoryId,
                'type' => 2,
                'name' => $line->name,
                'reference' => $reference,
                'price' => (float) $line->unitNetPrice,
                'unit_id' => $unitId,
                'has_stock' => 0,
                ...$tax,
            ]);
        } catch (MoloniException $e) {
            if ($e->type !== FailureType::Unknown) {
                throw $e;
            }

            // The product may have been created: look once, never insert again blindly.
            return $this->findAfterLostInsert($reference) ?? throw $e;
        }

        if (! is_numeric($result['product_id'] ?? null)) {
            // Created, but the id is missing: look it up once.
            return $this->findAfterLostInsert($reference)
                ?? throw new MoloniException(Message::get('Moloni confirmed the product :reference without returning its id.', ['reference' => $reference]), FailureType::Unknown);
        }

        return (int) $result['product_id'];
    }

    private function findAfterLostInsert(string $reference): ?int
    {
        try {
            return $this->findByReference($reference)?->id;
        } catch (MoloniException) {
            return null;
        }
    }

    /**
     * The configured company, sent explicitly so the answer is checked against what was asked.
     *
     * @throws MoloniException
     */
    private function companyId(): int
    {
        if (app(Platform::class)->key() !== ClassicPlatform::KEY) {
            throw new MoloniException(Message::get('The product catalogue is only available on classic Moloni.'), FailureType::Validation);
        }

        return $this->settings->companyIdOrNull()
            ?? throw new MoloniException(Message::get('No Moloni company is configured.'), FailureType::Validation);
    }

    /**
     * Moloni answers a search without results with one empty row, left out here.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<CatalogProduct>
     */
    private function products(array $rows): array
    {
        $products = [];

        foreach ($rows as $row) {
            if (is_array($row) && $this->id($row, 'product_id') !== null) {
                $products[] = $this->product($row);
            }
        }

        return $products;
    }

    /**
     * @param  array<array-key, mixed>  $row  With a product_id.
     */
    private function product(array $row): CatalogProduct
    {
        $rate = $this->taxRate($row);
        $exemption = $this->text($row, 'exemption_reason');
        $price = $row['price'] ?? null;

        return new CatalogProduct(
            (int) $this->id($row, 'product_id'),
            $this->text($row, 'reference'),
            $this->text($row, 'name'),
            is_numeric($price) ? $this->decimal($price) : null,
            $rate,
            $rate === 0.0 && $exemption !== '' ? $exemption : null,
            $this->id($row, 'category_id'),
        );
    }

    /**
     * The rate is in the tax of each row of `taxes`; the row's own `value` is the amount.
     *
     * @param  array<array-key, mixed>  $row
     */
    private function taxRate(array $row): ?float
    {
        $taxes = array_values(array_filter(is_array($row['taxes'] ?? null) ? $row['taxes'] : [], is_array(...)));

        if ($taxes === []) {
            return 0.0;
        }

        $tax = $taxes[0]['tax'] ?? null;

        return count($taxes) === 1 && is_array($tax) && $this->id($tax, 'type') === 1 && is_numeric($tax['value'] ?? null)
            ? (float) $tax['value']
            : null;
    }

    /**
     * At most 5 decimals (what Moloni stores), without trailing zeros.
     */
    private function decimal(int|float|string $value): string
    {
        $decimal = BigDecimal::of(is_float($value) ? var_export($value, true) : $value)->toScale(5, RoundingMode::HalfUp);

        return rtrim(rtrim((string) $decimal, '0'), '.');
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function id(array $row, string $field): ?int
    {
        $value = $row[$field] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function text(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
