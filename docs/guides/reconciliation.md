# Reconciliation and export

## Compare with a settlement file

Providers do not publish their file layouts, so tell the package which columns yours has:

```php
// config/epay.php
'khalti' => [
    // ...
    'settlement' => [
        'reference' => 'Order ID',          // your reference and/or provider_reference is needed
        'provider_reference' => 'Txn ID',
        'amount' => 'Amount',               // the full amount the customer paid
        'amount_unit' => 'rupees',          // or paisa
        'fee' => 'Commission',              // optional
        'net' => 'Net Amount',              // optional
        'settled_at' => 'Settlement Date',  // optional
        'date_format' => 'd/m/Y',
        'status' => 'State',                // optional, with the values that mean paid
        'paid_values' => ['Completed'],
        'skip_lines' => 0,                  // title lines above the column names
        'delimiter' => ',',
    ],
],
```

The column names above are examples, not Khalti's real layout. Save Excel files as CSV first.

```bash
php artisan epay:reconcile khalti june.csv --from=2026-06-01 --to=2026-06-30
```

| Problem | Meaning |
|---|---|
| Settled by the provider, not stored here | No payment with that reference for this driver, mode and merchant |
| Settled by the provider, not paid here | Run `epay:status {reference}` to ask the provider |
| Different amounts | Both amounts are shown |
| Listed more than once | The file repeats a payment |
| Paid here, not in the file | Only with `--from` and `--to`. It may settle in a later file |

The command fails when it finds a problem, so a scheduled run can alert you. It never changes a payment's status. A row it cannot read stops it before anything is saved. Rows that are not paid, or have a negative amount, are skipped and counted.

`--record` saves the settlement date, fee and net amount on matching payments. Without a net column, net is the amount minus the fee. Running it again is safe.

If your provider has a report API, pass its rows to `Anil\EPay\Support\Reconciler::compare()` as `SettlementRow` objects.

## Export

```bash
php artisan epay:export --output=ashadh.csv --bs --from=2083-03-01 --to=2083-03-32
```

Every date appears in Gregorian and Bikram Sambat, in Nepal time. `--by=created` uses the start date instead of the paid date, and `--driver`, `--merchant`, `--mode` and `--status` narrow the list. Customer details are left out.

Bikram Sambat covers 2070 to 2086, the years on which five published converters agree. Other dates are left blank in that column.
