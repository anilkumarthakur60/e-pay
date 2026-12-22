<?php

namespace Anil\EPay\Console;

use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class CheckCommand extends Command
{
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
                if ($driver->mode()->isLive()) {
                    $published = in_array($cfg['secret_key'] ?? null, [
                        '8gBm/:&EnhH.1/q',
                        'live_secret_key_test',
                    ], true);
                    if ($published) {
                        $failed++;
                        $this->error("    ! {$name} is using a published test credential in live mode.");
                    }
                }
                foreach (['pfx_path', 'private_key_path', 'certificate_path'] as $key) {
                    $path = $cfg[$key] ?? null;
                    if (! $path || ! is_string($path) || ! is_file($path)) {
                        continue;
                    }
                    $perms = fileperms($path) & 0777;
                    if (($perms & 0077) !== 0) {
                        $failed++;
                        $this->error("    ! {$key} for {$name} is readable by other users (mode ".decoct($perms).').');
                    }
                    if (str_starts_with(str_replace('\\', '/', realpath($path) ?: $path), public_path())) {
                        $failed++;
                        $this->error("    ! {$key} for {$name} is stored under public/.");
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
}
