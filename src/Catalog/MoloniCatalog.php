<?php

namespace Noop\Moloni\Catalog;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Http\MoloniConnector;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;

/**
 * Lookup lists read from Moloni, cached for a day. Company lists are cached per company.
 */
class MoloniCatalog
{
    private const TTL_SECONDS = 24 * 3600;

    /** Changing this token on flush() makes every cached list unreachable at once. */
    private const GENERATION_KEY = 'moloni.catalog.generation';

    public function __construct(private readonly MoloniConnector $connector) {}

    /** @return Collection<int, array<string, mixed>> */
    public function companies(): Collection
    {
        return $this->global('companies/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function documentSets(): Collection
    {
        return $this->forCompany('documentSets/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function paymentMethods(): Collection
    {
        return $this->forCompany('paymentMethods/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function maturityDates(): Collection
    {
        return $this->forCompany('maturityDates/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function taxes(): Collection
    {
        return $this->forCompany('taxes/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function taxExemptions(): Collection
    {
        return $this->global('taxExemptions/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function countries(): Collection
    {
        return $this->global('countries/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function languages(): Collection
    {
        return $this->global('languages/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function currencies(): Collection
    {
        return $this->global('currencies/getAll');
    }

    /** @return Collection<int, array<string, mixed>> */
    public function measurementUnits(): Collection
    {
        return $this->forCompany('measurementUnits/getAll');
    }

    /**
     * Top-level product categories only.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function productCategories(): Collection
    {
        return $this->forCompany('productCategories/getAll', ['parent_id' => 0]);
    }

    /**
     * Every product category, each followed by its own subcategories. Besides Moloni's fields, a
     * row has `path`: its name after those of the categories above it ("Services › Hosting").
     *
     * Moloni lists one level per request, so this costs one request for each category that has
     * subcategories, once a day.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function productCategoryTree(): Collection
    {
        $endpoint = 'productCategories/getAll';
        $companyId = $this->companyId($endpoint);

        return $this->rows("{$companyId}.{$endpoint}.tree", fn () => $this->categoriesUnder(0, '', $companyId));
    }

    public function countryId(string $iso): int
    {
        $country = $this->countries()->first(fn (array $row) => $this->sameCode($row['iso_3166_1'] ?? null, $iso));

        if ($country === null || ! is_numeric($country['country_id'] ?? null)) {
            throw new MoloniException(Message::get('Moloni has no country with the ISO code :iso.', ['iso' => $iso]), FailureType::Validation);
        }

        return (int) $country['country_id'];
    }

    /**
     * Portuguese for Portugal, English for every other country.
     */
    public function languageIdFor(string $iso): int
    {
        $code = strtoupper($iso) === 'PT' ? 'PT' : 'EN';
        $language = $this->languages()->first(fn (array $row) => $this->sameCode($row['code'] ?? null, $code));

        if ($language === null || ! is_numeric($language['language_id'] ?? null)) {
            throw new MoloniException(Message::get('Moloni has no language with the code :code.', ['code' => $code]), FailureType::Validation);
        }

        return (int) $language['language_id'];
    }

    /**
     * Whether the code is a Moloni exemption reason. Matched on the AT code, which is what invoice
     * lines carry (Moloni's own code differs from it for some entries), or on Moloni's code when
     * the AT code is missing or empty.
     */
    public function hasExemption(string $code): bool
    {
        return $code !== '' && $this->taxExemptions()->contains(function (array $row) use ($code) {
            $atCode = $row['at_code'] ?? null;
            $rowCode = is_string($atCode) && $atCode !== '' ? $atCode : ($row['code'] ?? null);

            return is_scalar($rowCode) && (string) $rowCode === $code;
        });
    }

    public function flush(): void
    {
        Cache::forever(self::GENERATION_KEY, (string) Str::uuid());
    }

    /** @return Collection<int, array<string, mixed>> */
    private function global(string $endpoint): Collection
    {
        // An explicit null keeps the connector from adding the configured company.
        return $this->remember($endpoint, $endpoint, ['company_id' => null]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, array<string, mixed>>
     */
    private function forCompany(string $endpoint, array $params = []): Collection
    {
        $companyId = $this->companyId($endpoint);

        // Sent explicitly so the request always matches the cache key.
        return $this->remember("{$companyId}.{$endpoint}", $endpoint, [...$params, 'company_id' => $companyId]);
    }

    private function companyId(string $endpoint): int
    {
        return app(MoloniSettings::class)->companyIdOrNull()
            ?? throw new MoloniException(Message::get('No Moloni company is configured, so :endpoint cannot be read.', ['endpoint' => $endpoint]), FailureType::Validation);
    }

    /**
     * @param  array<int, true>  $above  The ids of the categories above, so a loop in Moloni's answers ends.
     * @return list<array<string, mixed>>
     */
    private function categoriesUnder(int $parentId, string $path, int $companyId, array $above = []): array
    {
        $categories = [];

        foreach ($this->read('productCategories/getAll', ['parent_id' => $parentId, 'company_id' => $companyId]) as $row) {
            $id = is_numeric($row['category_id'] ?? null) ? (int) $row['category_id'] : 0;

            if ($id <= 0 || isset($above[$id])) {
                continue;
            }

            $name = is_scalar($row['name'] ?? null) ? (string) $row['name'] : '';
            $row['path'] = $path === '' ? $name : "{$path} › {$name}";
            $categories[] = $row;

            if (is_numeric($row['num_categories'] ?? null) && (int) $row['num_categories'] > 0) {
                array_push($categories, ...$this->categoriesUnder($id, $row['path'], $companyId, $above + [$id => true]));
            }
        }

        return $categories;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return Collection<int, array<string, mixed>>
     */
    private function remember(string $key, string $endpoint, array $params): Collection
    {
        return $this->rows($key, fn () => $this->read($endpoint, $params));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function read(string $endpoint, array $params): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = array_values(array_filter($this->connector->readAll($endpoint, $params), is_array(...)));

        return $rows;
    }

    /**
     * @param  Closure(): list<array<string, mixed>>  $read
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(string $key, Closure $read): Collection
    {
        $generation = Cache::rememberForever(self::GENERATION_KEY, fn () => (string) Str::uuid());

        // A failed read throws inside the callback, so nothing is cached for it.
        $rows = Cache::remember(
            "moloni.catalog.{$generation}.{$key}",
            self::TTL_SECONDS,
            $read,
        );

        /** @var list<array<string, mixed>> $rows */
        return collect($rows);
    }

    private function sameCode(mixed $value, string $code): bool
    {
        return is_string($value) && strcasecmp($value, $code) === 0;
    }
}
