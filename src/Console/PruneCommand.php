<?php

namespace Anil\EPay\Console;

use Anil\EPay\Models\Transaction;
use Illuminate\Console\Command;

class PruneCommand extends Command
{
    protected $signature = 'epay:prune {--days=365 : Retention period in days}';

    protected $description = 'Remove stored payloads and customer details after the retention period';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?? config('epay.retention.days', 365));
        $cutoff = now()->subDays($days);
        $count = Transaction::where('created_at', '<', $cutoff)
            ->update([
                'customer' => null,
                'request_payload' => null,
                'callback_payload' => null,
                'verify_payload' => null,
            ]);
        $this->info("Pruned {$count} transaction(s).");

        return self::SUCCESS;
    }
}
