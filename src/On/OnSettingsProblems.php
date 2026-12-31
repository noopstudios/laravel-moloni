<?php

namespace Noop\Moloni\On;

use Closure;
use Noop\Moloni\Enums\DocumentType;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Settings\MoloniSettings;

/**
 * Verifies that the Moloni ON key works and that every id in the settings exists there.
 */
class OnSettingsProblems
{
    /** @var list<string> */
    private array $problems = [];

    public function __construct(
        private readonly OnClient $client,
        private readonly OnCatalog $catalog,
        private readonly MoloniSettings $settings,
    ) {}

    /**
     * @return list<string> See Platform::settingsProblems().
     */
    public function problems(): array
    {
        $this->problems = [];
        // Check against what Moloni has now, not what was cached before the settings changed.
        $this->catalog->flush();

        // Null too while the settings do not exist yet; the other settings are only read after this.
        $companyId = $this->settings->companyIdOrNull();

        if ($companyId !== null && ! in_array($this->settings->vies_unavailable, ['charge', 'block'], true)) {
            $this->problems[] = __('The vies_unavailable setting must be "charge" or "block".');
        }

        try {
            $companyIds = array_column($this->catalog->companies(), 'id');
        } catch (MoloniException $e) {
            $this->problems[] = $e->type === FailureType::Authentication
                ? __('Could not log in to Moloni: :reason', ['reason' => $e->getMessage()])
                : __('Could not read from Moloni: :reason', ['reason' => $e->getMessage()]);

            return $this->problems;
        }

        if ($companyId === null) {
            $this->problems[] = __('No Moloni company is configured.');

            return $this->problems;
        }

        if (! in_array($companyId, $companyIds, true)) {
            $this->problems[] = __('The company :id does not exist in Moloni or this account cannot access it.', ['id' => $companyId]);

            return $this->problems;
        }

        foreach ($this->settings->document_sets as $type => $value) {
            $documentType = DocumentType::tryFrom((string) $type);

            // A series serves some document types only.
            $documentType === null
                ? $this->invalid('document_sets', $type)
                : $this->expect('document_sets', $type, $value, fn () => array_column($this->catalog->documentSets($documentType), 'id'),
                    fn (int $id) => __('The :type document set :id does not exist in Moloni.', ['type' => $type, 'id' => $id]));
        }

        foreach ($this->settings->payment_methods as $key => $value) {
            $this->expect('payment_methods', $key, $value, fn () => array_column($this->catalog->paymentMethods(), 'id'),
                fn (int $id) => __('The :key payment method :id does not exist in Moloni.', ['key' => $key, 'id' => $id]));
        }

        foreach ($this->settings->maturity_dates as $days => $value) {
            $this->expect('maturity_dates', $days, $value, fn () => array_column($this->catalog->maturityDates(), 'id'),
                fn (int $id) => __('The :days-day maturity date :id does not exist in Moloni.', ['days' => $days, 'id' => $id]));
        }

        if ($this->settings->default_category_id !== null) {
            $this->expect('default_category_id', 'default_category_id', $this->settings->default_category_id, fn () => array_column($this->catalog->productCategories(), 'id'),
                fn (int $id) => __('The default category :id is not a top-level product category in Moloni.', ['id' => $id]));
        }

        if ($this->settings->default_unit_id !== null) {
            $this->expect('default_unit_id', 'default_unit_id', $this->settings->default_unit_id, fn () => array_column($this->catalog->measurementUnits(), 'id'),
                fn (int $id) => __('The default measurement unit :id does not exist in Moloni.', ['id' => $id]));
        }

        foreach ($this->settings->tax_overrides as $percentage => $value) {
            $this->expect('tax_overrides', $percentage, $value, fn () => array_column($this->catalog->taxes(), 'id'),
                fn (int $id) => __('The tax :id configured for :percentage% does not exist in Moloni.', ['id' => $id, 'percentage' => $percentage]));
        }

        $zone = $this->settings->fiscal_zone;
        if ($this->has(fn () => array_column($this->catalog->taxes(), 'fiscalZone'), strtoupper($zone)) === false) {
            $this->problems[] = __('The fiscal zone :zone has no taxes in Moloni.', ['zone' => $zone]);
        }

        foreach ($this->settings->exemption_reasons as $case => $code) {
            if ($code === '') {
                $this->invalid('exemption_reasons', $case);
            } elseif ($this->has(fn () => array_column($this->catalog->exemptionReasons(), 'code'), $code) === false) {
                $this->problems[] = __('The exemption reason :code configured for :case does not exist in Moloni.', ['code' => $code, 'case' => $case]);
            }
        }

        $productId = $this->settings->default_product_id;
        if ($productId !== null && $this->has(fn () => $this->client->hasProduct($productId) ? [$productId] : [], $productId) === false) {
            $this->problems[] = __('The default product :id does not exist in Moloni.', ['id' => $productId]);
        }

        return $this->problems;
    }

    /**
     * @param  Closure(): array<int|string>  $ids
     * @param  Closure(int): string  $missing
     */
    private function expect(string $setting, int|string $key, mixed $value, Closure $ids, Closure $missing): void
    {
        $id = is_numeric($value) ? (int) $value : 0;

        if ($id <= 0) {
            $this->invalid($setting, $key);
        } elseif ($this->has($ids, $id) === false) {
            $this->problems[] = $missing($id);
        }
    }

    private function invalid(string $setting, int|string $key): void
    {
        $this->problems[] = __('The :setting setting has an invalid value for :key.', ['setting' => $setting, 'key' => $key]);
    }

    /**
     * @param  Closure(): array<int|string>  $list
     * @return bool|null Null when the list could not be read; that is recorded as a problem once.
     */
    private function has(Closure $list, int|string $value): ?bool
    {
        try {
            return in_array($value, $list(), true);
        } catch (MoloniException $e) {
            $problem = __('Could not read from Moloni: :reason', ['reason' => $e->getMessage()]);

            if (! in_array($problem, $this->problems, true)) {
                $this->problems[] = $problem;
            }

            return null;
        }
    }
}
