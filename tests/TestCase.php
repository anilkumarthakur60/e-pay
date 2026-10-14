<?php

namespace Anil\EPay\Tests;

use Anil\EPay\EPayManager;
use Anil\EPay\EPayServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Orchestra\Testbench\TestCase as Orchestra;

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
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('epay.mode', 'sandbox');
        $app['config']->set('epay.urls.success', 'https://shop.test/paid');
        $app['config']->set('epay.urls.failure', 'https://shop.test/failed');
    }

    /** Set credentials for a driver instance in config. */
    protected function configureDriver(string $name, array $config): void
    {
        config()->set("epay.drivers.$name", array_merge(config("epay.drivers.$name", []), $config));
        app(EPayManager::class)->forget($name);
        // Manager caches config at construction; rebuild it.
        app()->forgetInstance(EPayManager::class);
    }
}
