<?php

namespace Anil\EPay;

use Anil\EPay\Console\CheckCommand;
use Anil\EPay\Console\DriversCommand;
use Anil\EPay\Console\ExportCommand;
use Anil\EPay\Console\InstallCommand;
use Anil\EPay\Console\MakeDriverCommand;
use Anil\EPay\Console\PruneCommand;
use Anil\EPay\Console\RecheckCommand;
use Anil\EPay\Console\ReconcileCommand;
use Anil\EPay\Console\RefundCommand;
use Anil\EPay\Console\ReportCommand;
use Anil\EPay\Console\StatusCommand;
use Anil\EPay\Console\WebhookReplayCommand;
use Anil\EPay\Contracts\PaymentGateway;
use Illuminate\Support\ServiceProvider;

class EPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/epay.php', 'epay');

        $this->app->singleton(EPayManager::class, function ($app) {
            $manager = new EPayManager($app, $app['config']->get('epay', []));
            foreach (DriverRegistry::all() as $key => $class) {
                $manager->register($key, $class);
            }

            return $manager;
        });
        $this->app->alias(EPayManager::class, 'epay');
        $this->app->bind(PaymentGateway::class, fn ($app) => $app[EPayManager::class]->driver());
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'epay');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'epay');

        if (config('epay.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/epay.php');
        }

        if (config('epay.persistence.enabled', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/epay.php' => config_path('epay.php')], 'epay-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'epay-migrations');
            $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/epay')], 'epay-views');
            $this->publishes([__DIR__.'/../resources/lang' => $this->app->langPath('vendor/epay')], 'epay-lang');

            $this->commands([
                InstallCommand::class,
                CheckCommand::class,
                DriversCommand::class,
                RecheckCommand::class,
                RefundCommand::class,
                PruneCommand::class,
                MakeDriverCommand::class,
                StatusCommand::class,
                WebhookReplayCommand::class,
                ReportCommand::class,
                ReconcileCommand::class,
                ExportCommand::class,
            ]);
        }
    }
}
