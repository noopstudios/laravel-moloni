<?php

namespace Noop\Moloni\Settings;

use Noop\Moloni\Contracts\Platform;

/**
 * Verifies that the login works and that every id in the settings exists in Moloni.
 * Shared by the moloni:check command and the settings page.
 *
 * Both checks flush the catalog cache and make about ten Moloni requests, so run them
 * only on an explicit action (the command, a save or "check" button), never on page render.
 */
class SettingsCheck
{
    public function __construct(
        private readonly Platform $platform,
        private readonly MoloniSettings $settings,
    ) {}

    /**
     * Problems with what is configured: the login, the company and every configured id must exist
     * in Moloni, and every value must be well formed. Settings left empty are not problems here.
     *
     * Flushes the catalog cache and makes about ten Moloni requests: for explicit actions only.
     *
     * @return list<string> One translated message per problem; empty when everything checks out.
     */
    public function problems(): array
    {
        return $this->platform->settingsProblems();
    }

    /**
     * Everything problems() reports, plus the settings that issuing documents cannot do without.
     *
     * The default product is only needed by lines with neither a product id nor a reference, which
     * only the caller knows it sends: with $requireDefaultProduct, its absence is a problem too.
     *
     * Flushes the catalog cache and makes about ten Moloni requests: for explicit actions only.
     *
     * @return list<string>
     */
    public function readiness(bool $requireDefaultProduct = false): array
    {
        $problems = $this->problems();

        if ($this->settings->companyIdOrNull() === null) {
            // The rest cannot be read before the settings exist, and means little without a company.
            return array_values(array_unique([...$problems, __('No Moloni company is configured.')]));
        }

        foreach (['invoice_receipt', 'invoice'] as $type) {
            if (! isset($this->settings->document_sets[$type])) {
                $problems[] = __('No document set is configured for :type.', ['type' => $type]);
            }
        }

        if ($this->settings->payment_methods === []) {
            $problems[] = __('No payment method is configured.');
        }

        if (! isset($this->settings->maturity_dates[0])) {
            $problems[] = __('No maturity date is configured for 0 days.');
        }

        if ($requireDefaultProduct && $this->settings->default_product_id === null) {
            $problems[] = __('No default product is configured, so lines without a product or reference cannot be issued.');
        }

        return array_values(array_unique($problems));
    }
}
