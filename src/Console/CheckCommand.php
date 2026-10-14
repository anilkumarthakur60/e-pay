<?php

namespace Anil\EPay\Console;

use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Illuminate\Console\Command;
use Throwable;

class CheckCommand extends Command
{
    protected $signature = 'epay:check {driver?* : Instance names to check (default: all with credentials)} {--all : Include instances with no credentials}';

    protected $description = 'Validate e-pay configuration: required keys, PFX files, live/sandbox mode';

    public function handle(EPayManager $manager): int
    {
        $names = $this->argument('driver') ?: $manager->configured();
        $failed = 0;
        $skipped = 0;

        foreach ($names as $name) {
            if (in_array($name, ['fake', 'log'], true)) {
                continue;
            }
            $cfg = config("epay.drivers.$name", []);
            $hasAnyCredential = collect($cfg)
                ->except(['driver', 'mode', 'acquirer', 'uses', 'response_method', 'locale', 'rest_auth', 'endpoint_override', 'qr_image'])
                ->reject(fn ($v, $k) => str_ends_with((string) $k, '_url') || str_ends_with((string) $k, '_page'))
                ->filter()
                ->isNotEmpty();

            if (! $hasAnyCredential && ! $this->option('all') && ! $this->argument('driver')) {
                $skipped++;

                continue;
            }

            try {
                $driver = $manager->driver($name);
                $mode = $driver->mode()->value;
                $this->line(sprintf('  <info>✔</info> %-12s %-26s mode=%s', $name, $driver->name()->label(), $mode));
                if ($driver->mode()->isLive() && app()->environment(['local', 'testing'])) {
                    $this->warn("    ! {$name} is in LIVE mode while APP_ENV=".app()->environment());
                }
            } catch (ConfigurationException $e) {
                $failed++;
                $this->line(sprintf('  <error>✘</error> %-12s %s', $name, $e->getMessage()));
            } catch (Throwable $e) {
                $failed++;
                $this->line(sprintf('  <error>✘</error> %-12s %s: %s', $name, $e::class, $e->getMessage()));
            }
        }

        if ($skipped) {
            $this->line("  <comment>·</comment> {$skipped} instance(s) skipped (no credentials). Use --all to include them.");
        }

        if ($failed) {
            $this->error("{$failed} driver(s) misconfigured.");

            return self::FAILURE;
        }
        $this->info('All checked drivers are configured.');

        return self::SUCCESS;
    }
}
