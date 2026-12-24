<?php

namespace Anil\EPay\Console;

use Anil\EPay\Contracts\PaymentGateway;
use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\Provider;
use Anil\EPay\EPayManager;
use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Support\ReferenceGenerator;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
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

    /** @var Collection<int, int> HTTP statuses received during the current ping */
    private Collection $answers;

    protected $signature = 'epay:check {driver?* : Instance names to check (default: all with credentials)} {--all : Include instances with no credentials} {--ping : Test provider reachability without creating a payment}';

    protected $description = 'Validate e-pay configuration: required keys, PFX files, live/sandbox mode';

    public function handle(EPayManager $manager): int
    {
        $this->answers = new Collection;
        if ($this->option('ping')) {
            Event::listen(ResponseReceived::class, function (ResponseReceived $event) {
                $this->answers->push($event->response->status());
            });
        }

        $names = (array) $this->argument('driver') ?: $manager->configured();
        $failed = 0;
        $skipped = 0;

        foreach ($names as $name) {
            if (in_array($name, ['fake', 'log'], true)) {
                continue;
            }
            /** @var array<string, mixed> $cfg */
            $cfg = config("epay.drivers.$name", []);
            $hasAnyCredential = collect($cfg)
                ->except(['driver', 'mode', 'acquirer', 'uses', 'response_method', 'locale', 'rest_auth', 'request_3ds', 'endpoint_override', 'qr_image', 'label', 'channel', 'logo', 'verified', 'allow_live', 'currencies', 'min_amount_paisa', 'max_amount_paisa', 'settlement'])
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
                if ($this->option('ping') && ! $this->ping($driver)) {
                    $failed++;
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
            $this->error("{$failed} problem(s) found.");

            return self::FAILURE;
        }
        $this->info('All checked drivers are configured.');

        return self::SUCCESS;
    }

    /**
     * Ask about a payment that does not exist. This proves the provider answers and does not reject the
     * credentials; providers that answer without checking them cannot prove more than that.
     */
    protected function ping(PaymentGateway $gateway): bool
    {
        $this->answers = new Collection;
        $name = $gateway->name();
        $reference = ReferenceGenerator::for($name instanceof Provider ? $name->value : $name, 'PING');
        $error = null;
        try {
            $gateway->verify($reference, Money::rupees(100), ['provider_reference' => $reference]);
        } catch (Throwable $e) {
            $error = $e;
        }

        $http = $this->lastStatus();
        if ($error instanceof ConnectionException) {
            return $this->pingResult(false, 'the provider could not be reached: '.$error->getMessage());
        }
        if ($http === null) {
            $this->line('    · ping: this driver cannot be checked without a payment');

            return true;
        }
        if (in_array($http, [401, 403], true)) {
            return $this->pingResult(false, "the provider rejected the credentials (HTTP {$http})");
        }
        if ($error !== null || $http >= 500) {
            return $this->pingResult(false, "HTTP {$http}".($error ? ': '.$error->getMessage() : ''));
        }

        return $this->pingResult(true, "the provider answered (HTTP {$http}) and did not reject the credentials");
    }

    /** Null when the driver sent nothing. */
    protected function lastStatus(): ?int
    {
        return $this->answers->last();
    }

    protected function pingResult(bool $ok, string $message): bool
    {
        $this->line('    '.($ok ? '·' : '<error>✘</error>').' ping: '.$message);

        return $ok;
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
