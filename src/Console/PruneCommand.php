<?php

namespace Anil\EPay\Console;

use Anil\EPay\Models\Refund;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Models\Webhook;
use Anil\EPay\Support\Redactor;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;

class PruneCommand extends Command
{
    protected $signature = 'epay:prune {--days= : Retention period in days (default: epay.retention.days)}';

    protected $description = 'Remove stored payloads and customer details after the retention period, keeping the financial record';

    public function handle(): int
    {
        $days = filter_var($this->option('days') ?? config('epay.retention.days', 365), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('The retention period must be a whole number of days, at least 1.');

            return self::FAILURE;
        }
        $cutoff = now()->subDays($days);

        $count = 0;
        Transaction::where('created_at', '<', $cutoff)
            ->where(fn ($q) => $q->whereNotNull('customer')->orWhereNotNull('meta')->orWhereNotNull('request_payload')
                ->orWhereNotNull('callback_payload')->orWhereNotNull('verify_payload'))
            ->chunkById(200, function ($transactions) use (&$count) {
                foreach ($transactions as $tx) {
                    // The application's own meta (order ids and so on) stays, without contact details.
                    $meta = $tx->meta === null ? null : Redactor::redact(Arr::except($tx->meta, ['qr', 'qr_socket']));
                    $tx->fill(['customer' => null, 'request_payload' => null, 'callback_payload' => null, 'verify_payload' => null]);
                    if ($meta !== $tx->meta) {
                        $tx->meta = $meta;
                    }
                    if ($tx->isDirty()) {
                        $tx->save();
                        $count++;
                    }
                }
            });
        Refund::where('created_at', '<', $cutoff)->whereNotNull('response_payload')->update(['response_payload' => null]);
        $webhooks = Webhook::where('created_at', '<', $cutoff)->whereNotNull('headers')
            ->update(['raw_body' => '', 'headers' => null, 'response_payload' => null]);

        $this->info("Pruned {$count} transaction(s) and {$webhooks} webhook(s).");

        return self::SUCCESS;
    }
}
