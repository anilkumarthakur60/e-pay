<?php

namespace Anil\EPay\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'epay:install {--migrate : Run migrations after publishing}';

    protected $description = 'Publish the e-pay config, migrations and views';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'epay-config']);
        $this->call('vendor:publish', ['--tag' => 'epay-migrations']);
        if ($this->option('migrate')) {
            $this->call('migrate');
        }
        $this->info('e-pay installed. Add your provider credentials to .env and run `php artisan epay:check`.');

        return self::SUCCESS;
    }
}
