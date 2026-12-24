<?php

namespace Anil\EPay\Tests;

use Anil\EPay\EPayManager;
use Anil\EPay\EPayServiceProvider;
use Anil\EPay\Exceptions\GatewayException;
use Anil\EPay\Facades\EPay;
use Anil\EPay\Tests\Support\SignedHookDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Monolog\Handler\TestHandler;
use Orchestra\Testbench\TestCase as Orchestra;
use Throwable;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [EPayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://shop.test');
        URL::forceRootUrl('https://shop.test');
        URL::forceScheme('https');
        $app['config']->set('app.key', 'base64:AckfSECXIvnK5r28GVIWUAxmbBSjTsmF8BdY2vPz3gU=');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::databaseConfig());
        $app['config']->set('logging.default', 'capture');
        $app['config']->set('logging.channels.capture', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('epay.mode', 'sandbox');
        $app['config']->set('epay.urls.success', 'https://shop.test/paid');
        $app['config']->set('epay.urls.failure', 'https://shop.test/failed');
    }

    /**
     * SQLite in memory, or a real server when EPAY_TEST_DB is mysql, mariadb or pgsql. The tests drop every table,
     * so they use their own variables and never the DB_* ones a shell may already have set.
     */
    private static function databaseConfig(): array
    {
        $driver = getenv('EPAY_TEST_DB') ?: 'sqlite';
        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        return [
            'driver' => $driver,
            'host' => getenv('EPAY_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => getenv('EPAY_TEST_DB_PORT') ?: ($driver === 'pgsql' ? 5432 : 3306),
            'database' => getenv('EPAY_TEST_DB_NAME') ?: 'epay_test',
            'username' => getenv('EPAY_TEST_DB_USER') ?: 'epay',
            'password' => getenv('EPAY_TEST_DB_PASSWORD') ?: '',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
        ] + ($driver === 'pgsql' ? [] : ['collation' => 'utf8mb4_unicode_ci', 'strict' => true]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->status()->isUnknown() || $this->status()->isSuccess()) {
                $this->assertNoSecretLeaked();
            }
        } finally {
            parent::tearDown();
        }
    }

    /** Release gate: after every test, no configured credential may be in the log or in a payment table. */
    private function assertNoSecretLeaked(): void
    {
        $secrets = [];
        foreach (config('epay.drivers', []) as $name => $settings) {
            foreach (is_array($settings) ? $settings : [] as $key => $value) {
                if (is_string($value) && strlen($value) >= 8 && preg_match('/secret|password|access_key|rest_key|api_key|signing_key|decryption_key/', $key)) {
                    $secrets["{$name}.{$key}"] = $value;
                }
            }
        }
        if ($secrets === []) {
            return;
        }

        $places = [];
        $logger = Log::getFacadeRoot();
        foreach (($logger instanceof LogManager ? $logger->getChannels() : null) ?? [] as $channel) {
            $monolog = $channel instanceof Logger ? $channel->getLogger() : null;
            foreach ($monolog instanceof \Monolog\Logger ? $monolog->getHandlers() : [] as $handler) {
                foreach ($handler instanceof TestHandler ? $handler->getRecords() : [] as $record) {
                    $places['the log'][] = $record->message.' '.print_r(array_map(fn ($value) => $value instanceof Throwable ? self::describe($value) : $value, $record->context), true);
                }
            }
        }
        foreach (['epay_transactions', 'epay_refunds', 'epay_status_history', 'epay_webhooks', 'epay_payment_links'] as $table) {
            if (Schema::hasTable($table)) {
                $places[$table] = DB::table($table)->get()->map(fn ($row) => implode("\n", array_map(stripslashes(...), array_map(strval(...), (array) $row))))->all();
            }
        }

        foreach ($places as $place => $texts) {
            foreach ($secrets as $key => $secret) {
                $this->assertStringNotContainsString($secret, implode("\n", $texts), "The credential {$key} was written to {$place}.");
            }
        }
    }

    private static function describe(Throwable $e): string
    {
        return $e->getMessage().' '.print_r($e instanceof GatewayException ? $e->raw : [], true).($e->getPrevious() ? self::describe($e->getPrevious()) : '');
    }

    /** Add a provider that signs the raw webhook body in a header. */
    public function configureHookBank(string $secret = 'hook-secret'): void
    {
        $this->configureDriver('hookbank', ['mode' => 'sandbox', 'hook_secret' => $secret]);
        EPay::extend('hookbank', fn ($app, $config, $global) => new SignedHookDriver($config, $global));
    }

    /** Set credentials for a driver instance in config. */
    public function configureDriver(string $name, array $config): void
    {
        config()->set("epay.drivers.$name", array_merge(config("epay.drivers.$name", []), $config));
        app(EPayManager::class)->forget($name);
        // Manager caches config at construction; rebuild it.
        app()->forgetInstance(EPayManager::class);
        EPay::clearResolvedInstances();
    }
}
