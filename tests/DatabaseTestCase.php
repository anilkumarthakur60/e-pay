<?php

namespace Anil\EPay\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

/** Tests that need a real database server, because several processes work on the same rows. */
abstract class DatabaseTestCase extends TestCase
{
    /** Rows must be committed for other processes to see them. */
    protected array $connectionsToTransact = [];

    private string $log;

    protected function setUp(): void
    {
        if (! getenv('EPAY_TEST_DB')) {
            $this->markTestSkipped('Set EPAY_TEST_DB to mysql, mariadb or pgsql to run the database tests.');
        }
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('The database tests need the pcntl extension.');
        }
        parent::setUp();
        foreach (['epay_status_history', 'epay_webhooks', 'epay_refunds', 'epay_transactions'] as $table) {
            DB::table($table)->delete();
        }
        $this->log = tempnam(sys_get_temp_dir(), 'epay');
        Event::listen('Anil\EPay\Events\*', fn (string $name) => $this->write('event', class_basename($name)));
    }

    protected function tearDown(): void
    {
        if (isset($this->log)) {
            unlink($this->log);
        }
        parent::tearDown();
    }

    /** Record something another process has to see, such as a call to the provider. */
    public function write(string $type, string $value): void
    {
        file_put_contents($this->log, "{$type}:{$value}\n", FILE_APPEND | LOCK_EX);
    }

    /** @return list<string> */
    public function written(string $type, ?string $value = null): array
    {
        $values = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$lineType, $lineValue] = explode(':', $line, 2);
            if ($lineType === $type && ($value === null || $value === $lineValue)) {
                $values[] = $lineValue;
            }
        }

        return $values;
    }

    private function waitUntilReady(int $processes): void
    {
        $deadline = microtime(true) + 20;
        while (count($this->written('ready')) < $processes) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('The other processes did not start.');
            }
            usleep(1000);
        }
    }

    /**
     * Run every action in its own process, all starting at the same moment.
     * Returns the class names of the exceptions they threw.
     *
     * @param  array<int, Closure>  $actions
     * @return list<string>
     */
    public function simultaneously(array $actions): array
    {
        file_put_contents($this->log, '');
        DB::disconnect();
        $children = [];
        foreach ($actions as $action) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::reconnect();
                    DB::select('select 1');
                    $this->write('ready', (string) getmypid());
                    $this->waitUntilReady(count($actions));
                    $action();
                } catch (Throwable $e) {
                    $this->write('error', $e::class);
                    $this->write('message', str_replace("\n", ' ', $e->getMessage()));
                } finally {
                    // Leave without running the parent's PHPUnit shutdown handlers.
                    posix_kill(getmypid(), SIGKILL);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();

        return $this->written('error');
    }
}
