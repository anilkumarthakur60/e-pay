<?php

namespace Anil\EPay\Console;

use Anil\EPay\DTO\Money;
use Anil\EPay\Enums\PaymentStatus;
use Anil\EPay\Enums\Provider;
use Anil\EPay\Models\Transaction;
use Anil\EPay\Support\BikramSambat;
use Anil\EPay\Support\LocalDate;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

class ExportCommand extends Command
{
    private const COLUMNS = [
        'reference', 'provider_reference', 'driver', 'provider', 'merchant', 'mode', 'status', 'currency', 'amount', 'refunded', 'fee', 'net',
        'created_ad', 'created_bs', 'paid_ad', 'paid_bs', 'settled_ad', 'settled_bs',
    ];

    protected $signature = 'epay:export {--output= : File to write (default: the screen)} {--from= : First day} {--to= : Last day} {--bs : The days are Bikram Sambat}
        {--by=paid : Which date the days apply to: paid or created} {--driver= : One instance only} {--merchant= : One merchant only}
        {--mode= : sandbox or live} {--status= : One status only}';

    protected $description = 'Export payments as CSV with Gregorian and Bikram Sambat dates, without customer details';

    public function handle(): int
    {
        try {
            [$from, $to] = LocalDate::range($this->input->getOption('from'), $this->input->getOption('to'), (bool) $this->option('bs'));
            $by = $this->input->getOption('by');
            if (! in_array($by, ['paid', 'created'], true)) {
                throw new InvalidArgumentException('--by must be paid or created.');
            }
            $status = $this->input->getOption('status');
            if ($status !== null && ! PaymentStatus::tryFrom($status)) {
                throw new InvalidArgumentException("Unknown status [{$status}].");
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $path = $this->input->getOption('output');
        $handle = @fopen($path ?? 'php://temp', 'w+');
        if ($handle === false) {
            $this->error("Cannot write to [{$path}].");

            return self::FAILURE;
        }

        $payments = Transaction::query()
            ->when($by === 'paid', fn (Builder $q) => $q->whereNotNull('paid_at'))
            ->when($from, fn (Builder $q) => $q->where("{$by}_at", '>=', $from))
            ->when($to, fn (Builder $q) => $q->where("{$by}_at", '<', $to));
        foreach (['driver', 'merchant', 'mode', 'status'] as $column) {
            $payments->when($this->input->getOption($column), fn (Builder $q, string $value) => $q->where($column, $value));
        }

        $count = 0;
        fputcsv($handle, self::COLUMNS, ',', '"', '');
        foreach ($payments->lazyById(500) as $tx) {
            fputcsv($handle, array_map($this->cell(...), $this->row($tx)), ',', '"', '');
            $count++;
        }

        if ($path === null) {
            rewind($handle);
            $this->output->write((string) stream_get_contents($handle));
        } else {
            $this->info("Exported {$count} payment(s) to {$path}.");
        }
        fclose($handle);

        return self::SUCCESS;
    }

    /** @return array<int, ?string> */
    private function row(Transaction $tx): array
    {
        $money = fn (?int $paisa) => $paisa === null ? null : Money::paisa($paisa)->toDecimalString();

        return [
            $tx->reference, $tx->provider_reference, $tx->driver, $tx->provider instanceof Provider ? $tx->provider->value : $tx->provider,
            $tx->merchant, $tx->mode, $tx->status->value, $tx->currency,
            $money($tx->amount), $money($tx->refunded_amount), $money($tx->fee), $money($tx->net_amount),
            ...$this->dates($tx->getAttribute('created_at')), ...$this->dates($tx->paid_at), ...$this->dates($tx->settled_at),
        ];
    }

    /** @return array{0: ?string, 1: ?string} */
    private function dates(?CarbonInterface $time): array
    {
        $local = $time === null ? null : LocalDate::toLocal($time);

        return $local === null ? [null, null] : [$local->format('Y-m-d H:i:s'), BikramSambat::fromGregorian($local->format('Y-m-d'))];
    }

    /** A cell that starts like a formula would run when the file is opened in a spreadsheet. */
    private function cell(?string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'".$value : (string) $value;
    }
}
