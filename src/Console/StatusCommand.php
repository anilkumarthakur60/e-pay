<?php

namespace Anil\EPay\Console;

use Anil\EPay\EPayManager;
use Anil\EPay\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class StatusCommand extends Command
{
    protected $signature = 'epay:status {reference : Payment reference}';

    protected $description = 'Show a stored payment, its status history and provider result';

    public function handle(EPayManager $manager): int
    {
        $reference = $this->input->getArgument('reference');
        $tx = Transaction::reference($reference)->first();
        if (! $tx) {
            $this->error("Transaction [{$reference}] was not found.");

            return self::FAILURE;
        }

        $this->table(['Field', 'Value'], [
            ['Reference', $tx->reference],
            ['Driver', $tx->driver],
            ['Provider', is_object($tx->provider) ? $tx->provider->value : (string) $tx->provider],
            ['Mode', $tx->mode],
            ['Status', $tx->status->value],
            ['Amount', $tx->money()->toDecimalString().' '.$tx->currency],
            ['Provider reference', $tx->provider_reference],
        ]);

        $history = DB::connection($tx->getConnectionName())->table('epay_status_history')
            ->where('transaction_id', $tx->id)->orderBy('created_at')->get();
        if ($history->isNotEmpty()) {
            $this->table(['From', 'To', 'Source', 'Time'], $history->map(fn ($row) => [
                $row->from_status ?: '-', $row->to_status, $row->source, $row->created_at,
            ]));
        }

        try {
            $provider = $manager->confirm($reference, context: ['force_refresh' => true]);
            $this->line('Provider status: '.$provider->status->value);
        } catch (\Throwable $e) {
            $this->warn('Provider check failed: '.$e->getMessage());
        }

        return self::SUCCESS;
    }
}
