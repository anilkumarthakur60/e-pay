<?php

namespace Anil\EPay\Support;

use Anil\EPay\DTO\Money;
use Anil\EPay\DTO\SettlementRow;
use InvalidArgumentException;

/**
 * Reads a provider's settlement CSV using the column names in epay.drivers.{name}.settlement.
 * Providers do not publish these layouts, so nothing is assumed: an unreadable row stops the import.
 */
class SettlementFile
{
    /** Rows left out on purpose: not paid, or money going back. */
    public int $skipped = 0;

    /** @param array<string, mixed> $settings */
    public function __construct(protected string $path, protected array $settings) {}

    /** @return array<int, SettlementRow> */
    public function rows(): array
    {
        $handle = is_file($this->path) && is_readable($this->path) ? fopen($this->path, 'r') : false;
        if ($handle === false) {
            throw new InvalidArgumentException("Cannot read [{$this->path}].");
        }

        try {
            return $this->read($handle);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return array<int, SettlementRow>
     */
    protected function read($handle): array
    {
        $this->skipped = 0;
        $line = (int) ($this->settings['skip_lines'] ?? 0);
        for ($i = 0; $i < $line; $i++) {
            fgets($handle);
        }
        $header = array_map(fn ($name) => trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $name)), $this->next($handle) ?: []);
        $line++;

        $columns = [];
        foreach (['reference', 'provider_reference', 'amount', 'fee', 'net', 'settled_at', 'status'] as $field) {
            $name = $this->settings[$field] ?? null;
            if ($name === null) {
                continue;
            }
            $position = array_search($name, $header, true);
            if ($position === false) {
                throw new InvalidArgumentException("The file has no column [{$name}]. It has: ".implode(', ', $header).'.');
            }
            $columns[$field] = $position;
        }
        if (! isset($columns['amount']) || ! (isset($columns['reference']) || isset($columns['provider_reference']))) {
            throw new InvalidArgumentException('The settlement settings need an amount column and a reference or provider_reference column.');
        }

        $rows = [];
        while (($cells = $this->next($handle)) !== false) {
            $line++;
            if ($cells === [null]) {
                continue;
            }
            $values = array_map(fn ($position) => trim((string) ($cells[$position] ?? '')), $columns);
            try {
                $row = $this->row($values, $line);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException("Cannot read line {$line}: {$e->getMessage()}", previous: $e);
            }
            $row === null ? $this->skipped++ : $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, string> $values */
    protected function row(array $values, int $line): ?SettlementRow
    {
        $paid = array_map(strtolower(...), $this->settings['paid_values'] ?? []);
        if (isset($values['status']) && $paid !== [] && ! in_array(strtolower($values['status']), $paid, true)) {
            return null;
        }
        if (str_starts_with($values['amount'], '-')) {
            return null;
        }
        $reference = ($values['reference'] ?? '') ?: null;
        $providerReference = ($values['provider_reference'] ?? '') ?: null;
        if ($reference === null && $providerReference === null) {
            throw new InvalidArgumentException('it has no reference to match a payment by.');
        }
        $settledAt = $values['settled_at'] ?? '';

        return new SettlementRow(
            $reference,
            $providerReference,
            $this->money($values['amount']) ?? throw new InvalidArgumentException('the amount is empty.'),
            $this->money($values['fee'] ?? ''),
            $this->money($values['net'] ?? ''),
            $settledAt === '' ? null : LocalDate::parse($settledAt, $this->settings['date_format'] ?? 'Y-m-d'),
            $line,
        );
    }

    protected function money(string $value): ?Money
    {
        $value = str_replace([',', ' '], '', $value);
        if ($value === '') {
            return null;
        }
        if (($this->settings['amount_unit'] ?? 'rupees') === 'paisa') {
            return ctype_digit($value) ? Money::paisa((int) $value) : throw new InvalidArgumentException("[{$value}] is not a whole number of paisa.");
        }

        // 100.0000 is exact, 100.005 is not and is refused by Money.
        return Money::rupees((string) preg_replace('/(\.\d\d)0+$/', '$1', $value));
    }

    /**
     * @param  resource  $handle
     * @return array<int, ?string>|false
     */
    private function next($handle): array|false
    {
        return fgetcsv($handle, null, (string) ($this->settings['delimiter'] ?? ','), '"', '');
    }
}
