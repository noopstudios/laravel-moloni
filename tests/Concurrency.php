<?php

namespace Noop\Moloni\Tests;

use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Assert;
use Throwable;

/**
 * Two real transactions on a real server, interleaved, which SQLite cannot show: the setup of the
 * concurrency tests (tests/Feature/Issue/*ConcurrencyTest.php, LockingTest.php).
 *
 * Each test runs once per server in DRIVERS and is skipped unless that server's database is set:
 *
 *   MySQL/MariaDB: MOLONI_TEST_MYSQL_{HOST,PORT,DATABASE,USERNAME,PASSWORD}
 *     (defaults 127.0.0.1, 3306, -, root, empty)
 *   PostgreSQL:    MOLONI_TEST_PGSQL_{HOST,PORT,DATABASE,USERNAME,PASSWORD}
 *     (defaults 127.0.0.1, 5432, -, postgres, empty), at its default READ COMMITTED
 *
 * Every table of that database is dropped and recreated before each test, so point it at a
 * dedicated, empty one, and do not run the full suite on it (MOLONI_TEST_DB=pgsql) at the same time:
 *
 *   MOLONI_TEST_MYSQL_DATABASE=laravel_moloni_test MOLONI_TEST_PGSQL_DATABASE=laravel_moloni_test \
 *   vendor/bin/pest tests/Feature/Issue/LockingTest.php tests/Feature/Issue/ReceiptConcurrencyTest.php \
 *   tests/Feature/Issue/CreditNoteConcurrencyTest.php
 *
 * The second client of most tests runs in a forked process (pcntl and posix required).
 */
final class Concurrency
{
    /** @var list<string> */
    public const DRIVERS = ['mysql', 'pgsql'];

    private static string $driver = '';

    /**
     * Points two connections, t1 (the default) and t2, at the database of $driver, so two
     * concurrent transactions, and recreates its tables. Skips the test when it is not configured.
     */
    public static function setUp(string $driver): void
    {
        if (self::env($driver, 'DATABASE') === '') {
            Assert::markTestSkipped('Set MOLONI_TEST_'.strtoupper($driver).'_DATABASE (see tests/Concurrency.php) to run the concurrency tests on '.$driver.'.');
        }

        self::$driver = $driver;
        $connection = self::connection($driver);
        config(['database.connections.t1' => $connection, 'database.connections.t2' => $connection]);
        DB::setDefaultConnection('t1');

        Schema::dropAllTables();
        /** @var callable(): void $createSettingsTable */
        $createSettingsTable = [require __DIR__.'/../vendor/spatie/laravel-settings/database/migrations/create_settings_table.php.stub', 'up'];
        $createSettingsTable();
        Artisan::call('migrate', ['--database' => 't1', '--realpath' => true, '--path' => [
            realpath(__DIR__.'/../database/migrations'),
            realpath(__DIR__.'/../database/settings'),
            realpath(__DIR__.'/database/migrations'),
        ]]);
    }

    public static function tearDown(): void
    {
        if (self::$driver === '') {
            return;
        }

        DB::purge('t1');
        DB::purge('t2');
        DB::setDefaultConnection('testing');
        self::$driver = '';
    }

    public static function requireFork(): void
    {
        $canFork = function_exists('pcntl_fork') && function_exists('pcntl_waitpid')
            && function_exists('posix_kill') && function_exists('posix_getpid');

        if (! $canFork) {
            Assert::markTestSkipped('The pcntl and posix extensions are needed to run a second client in a forked process.');
        }
    }

    /**
     * Runs $work in a forked process as a second client: every connection name (t1 included)
     * reconnects there on its own socket, never on the parent's. Returns a closure that waits for
     * the child and gives back what $work returned (or "error: …"), and one that waits up to ten
     * seconds for it to signal and says whether it did. The child is killed instead of exiting, so
     * no destructor touches what it inherited.
     *
     * @param  Closure(Closure(): void): string  $work  Gets a callback that signals "ready".
     * @return array{0: Closure(): string, 1: Closure(): bool}
     */
    public static function fork(Closure $work): array
    {
        $result = (string) tempnam(sys_get_temp_dir(), 'moloni-concurrency');
        $ready = $result.'.ready';
        $pid = pcntl_fork();

        if ($pid === 0) {
            // The parent's connections share their sockets with this process: their handles stay
            // referenced here until the kill, so nothing closes them, and every name reconnects.
            $inherited = [];

            try {
                foreach (DB::getConnections() as $name => $connection) {
                    $inherited[] = [$connection->getRawPdo(), $connection->getRawReadPdo(), $connection->getRawDirectPdo()];
                    DB::purge($name);
                }

                $outcome = $work(function () use ($ready): void {
                    touch($ready);
                });
            } catch (Throwable $e) {
                $outcome = 'error: '.$e::class.': '.$e->getMessage();
            }

            file_put_contents($result, $outcome);
            posix_kill(posix_getpid(), SIGKILL);
        }

        $deadline = microtime(true) + 10;

        return [
            function () use ($pid, $result, $ready): string {
                pcntl_waitpid($pid, $status);
                $outcome = (string) file_get_contents($result);
                @unlink($result);
                @unlink($ready);

                return $outcome;
            },
            function () use ($ready, $deadline): bool {
                while (! file_exists($ready) && microtime(true) < $deadline) {
                    usleep(20_000);
                }

                return file_exists($ready);
            },
        ];
    }

    /**
     * Seconds $call took, to show it waited for the other client's lock.
     */
    public static function timed(Closure $call): float
    {
        $start = microtime(true);
        $call();

        return microtime(true) - $start;
    }

    /**
     * @return array<string, mixed>
     */
    private static function connection(string $driver): array
    {
        return $driver === 'pgsql' ? [
            'driver' => 'pgsql',
            'host' => self::env($driver, 'HOST', '127.0.0.1'),
            'port' => self::env($driver, 'PORT', '5432'),
            'database' => self::env($driver, 'DATABASE'),
            'username' => self::env($driver, 'USERNAME', 'postgres'),
            'password' => self::env($driver, 'PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ] : [
            'driver' => 'mysql',
            'host' => self::env($driver, 'HOST', '127.0.0.1'),
            'port' => self::env($driver, 'PORT', '3306'),
            'database' => self::env($driver, 'DATABASE'),
            'username' => self::env($driver, 'USERNAME', 'root'),
            'password' => self::env($driver, 'PASSWORD'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
        ];
    }

    /**
     * A variable of the test setup, read with getenv: the package has no .env.
     */
    private static function env(string $driver, string $name, string $default = ''): string
    {
        $value = getenv('MOLONI_TEST_'.strtoupper($driver).'_'.$name);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
