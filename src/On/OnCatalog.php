<?php

namespace Noop\Moloni\On;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\On\Data\CatalogItem;
use Noop\Moloni\On\Data\Company;
use Noop\Moloni\On\Data\Country;
use Noop\Moloni\On\Data\ExemptionReason;
use Noop\Moloni\On\Data\Language;
use Noop\Moloni\On\Data\MaturityDate;
use Noop\Moloni\On\Data\Tax;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;

/**
 * Lookup lists read from Moloni ON, cached for a day. Company lists are cached per company.
 */
class OnCatalog
{
    private const TTL_SECONDS = 24 * 3600;

    /** Changing this token on flush() makes every cached list unreachable at once. */
    private const GENERATION_KEY = 'moloni.on.catalog.generation';

    public function __construct(private readonly OnClient $client, private readonly MoloniSettings $settings) {}

    /** @return list<Company> */
    public function companies(): array
    {
        // They are the companies the key opens, so another key has others. Only a hash of it is kept.
        $key = config('moloni.on.api_key');
        $hash = substr(hash('sha256', is_string($key) ? $key : ''), 0, 16);

        return $this->remember("companies.{$hash}", Company::class, $this->client->companies(...));
    }

    /** @return list<CatalogItem> */
    public function documentSets(DocumentType $type): array
    {
        return $this->forCompany("documentSets.{$type->value}", CatalogItem::class, fn () => $this->client->documentSets($type));
    }

    /** @return list<CatalogItem> */
    public function paymentMethods(): array
    {
        return $this->forCompany('paymentMethods', CatalogItem::class, $this->client->paymentMethods(...));
    }

    /** @return list<MaturityDate> */
    public function maturityDates(): array
    {
        return $this->forCompany('maturityDates', MaturityDate::class, $this->client->maturityDates(...));
    }

    /** @return list<Tax> */
    public function taxes(): array
    {
        return $this->forCompany('taxes', Tax::class, fn () => $this->client->taxes());
    }

    /**
     * The exemption reasons in the configured fiscal zone.
     *
     * @return list<ExemptionReason>
     */
    public function exemptionReasons(): array
    {
        $zone = $this->settings->fiscal_zone;

        return $this->forCompany("exemptionReasons.{$zone}", ExemptionReason::class, fn () => $this->client->exemptionReasons($zone));
    }

    public function hasExemption(string $code): bool
    {
        return in_array($code, array_column($this->exemptionReasons(), 'code'), true);
    }

    /** @return list<CatalogItem> */
    public function measurementUnits(): array
    {
        return $this->forCompany('measurementUnits', CatalogItem::class, $this->client->measurementUnits(...));
    }

    /** @return list<CatalogItem> */
    public function productCategories(): array
    {
        return $this->forCompany('productCategories', CatalogItem::class, $this->client->productCategories(...));
    }

    public function countryId(string $iso): int
    {
        return $this->idByIso($this->remember('countries', Country::class, $this->client->countries(...)), $iso)
            ?? throw new MoloniException(Message::get('Moloni has no country with the ISO code :iso.', ['iso' => $iso]), FailureType::Validation);
    }

    /**
     * Portuguese for Portugal, English for every other country.
     */
    public function languageIdFor(string $countryIso): int
    {
        $code = strtoupper($countryIso) === 'PT' ? 'PT' : 'EN';

        return $this->idByIso($this->remember('languages', Language::class, $this->client->languages(...)), $code)
            ?? throw new MoloniException(Message::get('Moloni has no language with the code :code.', ['code' => $code]), FailureType::Validation);
    }

    public function flush(): void
    {
        Cache::forever(self::GENERATION_KEY, (string) Str::uuid());
    }

    /**
     * @param  list<Country>|list<Language>  $rows
     */
    private function idByIso(array $rows, string $iso): ?int
    {
        foreach ($rows as $row) {
            if ($row->iso === strtoupper($iso)) {
                return $row->id;
            }
        }

        return null;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  Closure(): list<T>  $read
     * @return list<T>
     */
    private function forCompany(string $key, string $class, Closure $read): array
    {
        return $this->remember(((string) $this->settings->companyIdOrNull()).".{$key}", $class, $read);
    }

    /**
     * Cached as plain arrays: Laravel may refuse to unserialise objects from the cache.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  Closure(): list<T>  $read
     * @return list<T>
     */
    private function remember(string $key, string $class, Closure $read): array
    {
        $generation = Cache::rememberForever(self::GENERATION_KEY, fn () => (string) Str::uuid());

        // A failed read throws inside the callback, so nothing is cached for it.
        $rows = Cache::remember("moloni.on.catalog.{$generation}.{$key}", self::TTL_SECONDS, fn () => array_map(get_object_vars(...), $read()));

        return array_map(fn (array $row) => new $class(...$row), $rows);
    }
}
