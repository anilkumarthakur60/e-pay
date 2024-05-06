<?php
namespace Anil\EPay\Providers;

use Anil\EPay\Service\Khalti;
use Illuminate\Support\ServiceProvider;
class EPayProvider extends ServiceProvider
{
    public function boot()
    {
        $this->publishes([
            __DIR__.'/../../config/epay.php' => config_path('epay.php'),
        ]);

        $this->app->bind('khalti', function () {
            return new Khalti();
        });
        $this->app->singleton(Khalti::class, function () {
            return new Khalti();
        });
    }
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__.'/../../config/epay.php', 'epay'
        );
    }
  
}