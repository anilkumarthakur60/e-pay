<?php

namespace Anil\EPay\Console;

use Anil\EPay\Support\LocalDate;
use Anil\EPay\Support\Reconciler;
use Anil\EPay\Support\SettlementFile;
use Illuminate\Console\Command;
use InvalidArgumentException;

class ReconcileCommand extends Command
{
    private const MEANING = [
        'unknown' => 'Settled by the provider, not stored here',
        'not_paid' => 'Settled by the provider, not paid here (run epay:status)',
        'amount' => 'Different amounts',
        'duplicate' => 'Listed more than once',
        'not_in_file' => 'Paid here, not in the file',
    ];

    protected $signature = 'epay:reconcile {driver : Instance name} {file : The provider\'s settlement CSV}
        {--from= : First day paid, to also find payments missing from the file} {--to= : Last day paid} {--bs : The days are Bikram Sambat}
        {--mode= : sandbox or live (default: the instance\'s mode)} {--merchant= : The merchant the file belongs to}
        {--record : Save settlement date, fee and net amount on matching payments} {--json : Machine-readable output}';

    protected $description = 'Compare stored payments with a provider\'s settlement file';

    public function handle(Reconciler $reconciler): int
    {
        $driver = $this->input->getArgument('driver');
        $config = config("epay.drivers.{$driver}");
        if (! is_array($config)) {
            $this->error("Payment driver [{$driver}] is not configured.");

            return self::FAILURE;
        }
        if (empty($config['settlement'])) {
            $this->error("Say which columns the file has in epay.drivers.{$driver}.settlement (see the reconciliation guide).");

            return self::FAILURE;
        }

        try {
            [$from, $to] = LocalDate::range($this->input->getOption('from'), $this->input->getOption('to'), (bool) $this->option('bs'));
            if (($from === null) !== ($to === null)) {
                throw new InvalidArgumentException('Give both --from and --to, or neither.');
            }
            $file = new SettlementFile($this->input->getArgument('file'), $config['settlement']);
            $rows = $file->rows();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $mode = $this->input->getOption('mode') ?? $config['mode'] ?? config('epay.mode', 'sandbox');
        $result = $reconciler->compare($driver, $mode, $rows, $from, $to, $this->input->getOption('merchant'), (bool) $this->option('record'));
        $result = ['matched' => $result['matched'], 'recorded' => $result['recorded'], 'skipped' => $file->skipped, 'problems' => $result['problems']];

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT));
        } else {
            $this->show($result, $from === null);
        }

        return $result['problems'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @param array{matched: int, recorded: int, skipped: int, problems: array<int, array<string, mixed>>} $result */
    private function show(array $result, bool $noRange): void
    {
        $this->info("{$result['matched']} matched, {$result['recorded']} recorded, {$result['skipped']} skipped (not paid, or refunds).");
        if ($result['problems'] !== []) {
            $this->table(['Problem', 'Reference', 'Line', 'Stored', 'Reported'], array_map(
                fn (array $p) => [self::MEANING[$p['problem']], $p['reference'], $p['line'] ?? '-', $p['stored'] ?? '-', $p['reported'] ?? '-'],
                $result['problems'],
            ));
        }
        if ($noRange) {
            $this->line('Add --from and --to to also find payments missing from the file.');
        }
    }
}
