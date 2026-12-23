<?php

namespace Anil\EPay\Console;

use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class CheckCommand extends Command
{
    /** Test credentials that providers publish (see test-credential.md); anyone can use these. */
    private const PUBLISHED = [
        'product_code' => ['EPAYTEST'],
        'merchant_code' => ['NBQM', 'fonepay123'],
        'secret_key' => [
            '8gBm/:&EnhH.1/q',
            'a7e3512f5032480a83137793cb2021dc',
            'fonepay',
            'urhYBpW+9sl8NjBb/ek3fzy0OqdXAQAlQw4TWUo92v8=',
        ],
    ];

    protected $signature = 'epay:check {driver?* : Instance names to check (default: all with credentials)} {--all : Include instances with no credentials} {--ping : Test provider reachability without creating a payment}';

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
                $metadata = $driver->metadata();
                $this->line(sprintf('  <info>✔</info> %-12s %-26s mode=%s', $name, $metadata['label'], $mode));
                if ($this->option('ping')) {
                    try {
                        $result = $driver->status('__EPAY_PING_'.Str::upper(Str::random(8)));
                        $this->line('    · ping: provider reachable ('.$result->status->value.')');
                    } catch (Throwable $e) {
                        $failed++;
                        $this->line('    <error>✘</error> ping failed: '.$e->getMessage());
                    }
                }
                if ($driver->mode()->isLive() && app()->environment(['local', 'testing'])) {
                    $this->warn("    ! {$name} is in LIVE mode while APP_ENV=".app()->environment());
                }
                if ($driver->mode()->isLive() && $this->usesPublishedCredential($cfg)) {
                    $failed++;
                    $this->error("    ! {$name} is using a published test credential in live mode.");
                }
                foreach (['pfx_path', 'private_key_path', 'certificate_path'] as $key) {
                    $path = is_string($cfg[$key] ?? null) ? realpath($cfg[$key]) : false;
                    if (! $path || ! is_file($path)) {
                        continue;
                    }
                    // Windows does not report POSIX permissions.
                    if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0077) !== 0) {
                        $failed++;
                        $this->error("    ! {$key} for {$name} is readable by other users (mode ".decoct(fileperms($path) & 0777).').');
                    }
                    if ($this->isWebAccessible($path)) {
                        $failed++;
                        $this->error("    ! {$key} for {$name} is stored in a public directory.");
                    }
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

    protected function usesPublishedCredential(array $config): bool
    {
        foreach (self::PUBLISHED as $key => $values) {
            if (in_array($config[$key] ?? null, $values, true)) {
                return true;
            }
        }

        return false;
    }

    protected function isWebAccessible(string $path): bool
    {
        foreach ([public_path(), storage_path('app/public')] as $directory) {
            $directory = realpath($directory);
            if ($directory && str_starts_with($path, $directory.DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }
}
