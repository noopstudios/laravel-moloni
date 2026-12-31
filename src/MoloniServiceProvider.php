<?php

namespace Noop\Moloni;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Noop\Moloni\Classic\ClassicPlatform;
use Noop\Moloni\Console\CheckCommand;
use Noop\Moloni\Console\RecoverCommand;
use Noop\Moloni\Contracts\Platform;
use Noop\Moloni\Enums\FailureType;
use Noop\Moloni\Exceptions\MoloniException;
use Noop\Moloni\Http\MoloniConnector;
use Noop\Moloni\Http\TokenStore;
use Noop\Moloni\On\OnClient;
use Noop\Moloni\On\OnConnector;
use Noop\Moloni\On\OnPlatform;
use Noop\Moloni\Resolvers\ProductResolver;
use Noop\Moloni\Settings\MoloniSettings;
use Noop\Moloni\Support\Message;
use Noop\Moloni\Tax\DefaultTaxRule;
use Noop\Moloni\Tax\TaxRule;

class MoloniServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/moloni.php', 'moloni');
        $this->registerSettings();

        // Not a singleton: a platform works with the settings of the current request or job.
        $this->app->bind(Platform::class, function () {
            // The default covers a config cached before the key existed.
            $platform = config('moloni.platform', ClassicPlatform::KEY);

            return match ($platform) {
                ClassicPlatform::KEY => new ClassicPlatform,
                OnPlatform::KEY => new OnPlatform,
                default => throw new MoloniException(Message::get('The Moloni platform ":platform" is not supported (moloni.platform).', [
                    'platform' => is_scalar($platform) ? (string) $platform : get_debug_type($platform),
                ]), FailureType::Validation),
            };
        });
        $this->app->singleton(TokenStore::class);
        $this->app->singleton(MoloniConnector::class, fn ($app) => new MoloniConnector(
            $app->make(TokenStore::class),
            fn () => $app->make(MoloniSettings::class)->companyIdOrNull(),
        ));
        $this->app->bind(OnClient::class, fn ($app) => new OnClient(
            $app->make(OnConnector::class),
            fn () => $app->make(MoloniSettings::class)->companyIdOrNull(),
        ));
        $this->app->scoped(ProductResolver::class);
        $this->app->singleton(Moloni::class);
        $this->app->bind(TaxRule::class, function ($app) {
            $rule = config('moloni.tax_rule');

            return $app->make(is_string($rule) && $rule !== '' ? $rule : DefaultTaxRule::class);
        });
        // In register(): a host that translates before this provider boots would cache the JSON lines without ours.
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom([
            __DIR__.'/../database/migrations',
            __DIR__.'/../database/settings',
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCommand::class, RecoverCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('moloni:recover')->everyFiveMinutes()->withoutOverlapping();
        });

        $this->publishes([
            __DIR__.'/../config/moloni.php' => config_path('moloni.php'),
        ], 'moloni-config');
    }

    /**
     * Registers the settings class without the host app editing config/settings.php. spatie may
     * already have built its bindings before this provider registers, so bind it here as well.
     */
    private function registerSettings(): void
    {
        $registered = config('settings.settings', []);
        $registered = is_array($registered) ? $registered : [];

        if (! in_array(MoloniSettings::class, $registered, true)) {
            config(['settings.settings' => [...$registered, MoloniSettings::class]]);
        }

        if (! $this->app->bound(MoloniSettings::class)) {
            $this->app->scoped(MoloniSettings::class);
        }
    }
}
