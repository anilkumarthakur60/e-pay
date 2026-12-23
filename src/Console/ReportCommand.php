<?php

namespace Anil\EPay\Console;

use Anil\EPay\Support\PaymentReport;
use Illuminate\Console\Command;

class ReportCommand extends Command
{
    protected $signature = 'epay:report {--days=30 : Payments started in this many days} {--mode= : sandbox or live} {--merchant= : One merchant only} {--json : Machine-readable output}';

    protected $description = 'Show success rate, open payments and failures by provider';

    public function handle(PaymentReport $report): int
    {
        $days = filter_var($this->input->getOption('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->error('--days must be a whole number, at least 1.');

            return self::FAILURE;
        }
        $data = $report->since(now()->subDays($days), $this->input->getOption('mode'), $this->input->getOption('merchant'));

        if ($this->option('json')) {
            $this->line((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if ($data['providers'] === []) {
            $this->info("No payments in the last {$days} day(s).");

            return self::SUCCESS;
        }

        $this->table(['Provider', 'Mode', 'Payments', 'Paid', 'Success', 'Failed', 'Cancelled', 'Expired', 'Open', 'Oldest open', 'To review', 'Paid amount', 'Refunded'], array_map(fn (array $p) => [
            $p['driver'].($p['hidden'] ? ' (hidden)' : ''), $p['mode'], $p['payments'], $p['paid'],
            $p['success_rate'] === null ? '-' : $p['success_rate'].'%',
            $p['failed'], $p['cancelled'], $p['expired'], $p['open'],
            $p['oldest_open_minutes'] === null ? '-' : $this->age($p['oldest_open_minutes']),
            $p['needs_review'], $p['currency'].' '.$p['paid_amount'], $p['currency'].' '.$p['refunded_amount'],
        ], $data['providers']));
        $this->line('Success is paid out of finished payments; open ones are not counted.');

        if ($data['failures'] !== []) {
            $this->table(['Provider', 'Mode', 'Most common failures', 'Times'], array_map(array_values(...), $data['failures']));
        }

        return self::SUCCESS;
    }

    private function age(int $minutes): string
    {
        return match (true) {
            $minutes < 60 => "{$minutes}m",
            $minutes < 2880 => intdiv($minutes, 60).'h',
            default => intdiv($minutes, 1440).'d',
        };
    }
}
