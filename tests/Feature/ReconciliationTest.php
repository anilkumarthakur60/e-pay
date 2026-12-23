<?php

use Anil\EPay\Models\Transaction;
use Illuminate\Support\Facades\Artisan;

const SETTLEMENT = ['reference' => 'Order', 'provider_reference' => 'Txn', 'amount' => 'Amount', 'fee' => 'Fee', 'net' => 'Net', 'settled_at' => 'Settled', 'date_format' => 'd/m/Y'];

function paidOrder(string $reference, array $values = []): Transaction
{
    return Transaction::forceCreate($values + [
        'reference' => $reference, 'driver' => 'khalti', 'provider' => 'khalti', 'mode' => 'sandbox', 'status' => 'completed',
        'amount' => 10000, 'currency' => 'NPR', 'provider_reference' => 'T-'.$reference, 'paid_at' => '2026-06-10 06:00:00',
    ]);
}

function settlementFile(string $csv, array $settings = []): string
{
    config(['epay.drivers.khalti.settlement' => $settings + SETTLEMENT]);
    file_put_contents($path = tempnam(sys_get_temp_dir(), 'epay'), $csv);

    return $path;
}

/** @return array{0: int, 1: array} */
function reconcile(string $file, array $options = []): array
{
    $exit = Artisan::call('epay:reconcile', ['driver' => 'khalti', 'file' => $file, '--json' => true] + $options);
    $output = Artisan::output();

    return [$exit, json_decode($output, true) ?? ['output' => $output]];
}

it('reports missing, duplicate and mismatched payments', function () {
    foreach (['A', 'B', 'C', 'NOTINFILE'] as $reference) {
        paidOrder($reference);
    }
    paidOrder('D', ['status' => 'pending', 'paid_at' => null]);
    paidOrder('LIVE', ['mode' => 'live']);
    paidOrder('SHOP', ['merchant' => 'shop-a']);
    $file = settlementFile("\xEF\xBB\xBFOrder,Txn,Amount,Fee,Net,Settled\nA,T-A,100.00,2,98,12/06/2026\n,T-B,\"100\",,,\nA,T-A,100.00,2,98,12/06/2026\nC,T-C,90.5,,,\nD,T-D,100,,,\nX,T-X,\"1,250.00\",,,\n\n");

    [$exit, $result] = reconcile($file, ['--from' => '2026-06-10', '--to' => '2026-06-10']);

    expect($exit)->toBe(1)->and($result['matched'])->toBe(2)->and($result['recorded'])->toBe(0)
        ->and(array_map(fn ($p) => "{$p['problem']} {$p['reference']} {$p['line']}", $result['problems']))->toBe([
            'duplicate A 4', 'amount C 5', 'not_paid D 6', 'unknown X 7', 'not_in_file NOTINFILE ',
        ])
        ->and($result['problems'][1])->toMatchArray(['stored' => '100.00', 'reported' => '90.50'])
        ->and(Transaction::reference('A')->sole()->settled_at)->toBeNull();
});

it('records settlement date, fee and net amount only when asked, and can run twice', function () {
    paidOrder('A');
    paidOrder('B');
    $file = settlementFile("Order,Amount,Fee,Settled\nA,100,2.50,12/06/2026\nB,100,,12/06/2026\n", ['net' => null, 'provider_reference' => null]);

    foreach ([1, 2] as $run) {
        expect(reconcile($file, ['--record' => true]))->toMatchArray([0 => 0])->and(reconcile($file, ['--record' => true])[1]['recorded'])->toBe(2);
    }

    $a = Transaction::reference('A')->sole();
    expect($a->fee)->toBe(250)->and($a->net_amount)->toBe(9750)
        ->and($a->settled_at->setTimezone('Asia/Kathmandu')->format('Y-m-d H:i'))->toBe('2026-06-12 00:00')
        ->and(Transaction::reference('B')->sole()->net_amount)->toBeNull();
});

it('uses Nepal\'s day for the date range', function () {
    paidOrder('EARLY', ['paid_at' => '2026-06-09 18:14:59']); // 9 June 23:59:59 in Nepal
    paidOrder('INSIDE', ['paid_at' => '2026-06-09 18:15:00']); // 10 June 00:00
    $file = settlementFile("Order,Txn,Amount,Fee,Net,Settled\n");

    expect(array_column(reconcile($file, ['--from' => '2026-06-10', '--to' => '2026-06-10'])[1]['problems'], 'reference'))->toBe(['INSIDE']);
});

it('reads other file layouts', function () {
    paidOrder('A');
    paidOrder('B', ['status' => 'failed', 'paid_at' => null]);
    $file = settlementFile("Bank report\nPrinted today\nOrder;Paisa;State\nA;10000;Paid\nB;10000;Declined\nA;-10000;Paid\n", [
        'skip_lines' => 2, 'delimiter' => ';', 'amount' => 'Paisa', 'amount_unit' => 'paisa', 'status' => 'State', 'paid_values' => ['paid'],
        'provider_reference' => null, 'fee' => null, 'net' => null, 'settled_at' => null,
    ]);

    expect(reconcile($file))->toMatchArray([0, ['matched' => 1, 'recorded' => 0, 'skipped' => 2, 'problems' => []]]);
});

it('stops on a file it cannot read reliably, without recording anything', function (string $csv, string $message) {
    paidOrder('A');

    [$exit, $result] = reconcile(settlementFile($csv), ['--record' => true]);

    expect($exit)->toBe(1)->and($result['output'])->toContain($message)->and(Transaction::sole()->fee)->toBeNull();
})->with([
    'missing column' => ["Order,Txn,Total\nA,T-A,100\n", 'Amount'],
    'bad amount' => ["Order,Txn,Amount,Fee,Net,Settled\nA,T-A,100,1,99,12/06/2026\nB,T-B,abc,,,\n", 'line 3'],
    'bad date' => ["Order,Txn,Amount,Fee,Net,Settled\nA,T-A,100,1,99,2026-06-12\n", 'line 2'],
    'impossible date' => ["Order,Txn,Amount,Fee,Net,Settled\nA,T-A,100,1,99,32/13/2026\n", 'line 2'],
    'nothing to match by' => ["Order,Txn,Amount,Fee,Net,Settled\n,,100,1,99,12/06/2026\n", 'line 2'],
]);

it('explains a missing column map, file or driver', function () {
    config(['epay.drivers.khalti.settlement' => null]);
    $this->artisan('epay:reconcile', ['driver' => 'khalti', 'file' => __FILE__])->expectsOutputToContain('epay.drivers.khalti.settlement')->assertFailed();
    config(['epay.drivers.khalti.settlement' => SETTLEMENT]);
    $this->artisan('epay:reconcile', ['driver' => 'khalti', 'file' => '/no/such/file'])->expectsOutputToContain('/no/such/file')->assertFailed();
    $this->artisan('epay:reconcile', ['driver' => 'nobody', 'file' => __FILE__])->assertFailed();
});

// ---------------------------------------------------------------- epay:export

/** @return array<int, array<string, string>> */
function exported(array $options): array
{
    $path = tempnam(sys_get_temp_dir(), 'epay');
    test()->artisan('epay:export', $options + ['--output' => $path])->assertSuccessful();
    $lines = array_map(fn ($line) => str_getcsv($line, escape: ''), file($path, FILE_IGNORE_NEW_LINES));

    return array_map(fn ($line) => array_combine($lines[0], $line), array_slice($lines, 1));
}

it('exports payments with Bikram Sambat and Gregorian dates', function () {
    paidOrder('A', ['paid_at' => '2025-04-13 18:15:00', 'refunded_amount' => 2550, 'status' => 'partially_refunded', 'fee' => 200, 'customer' => ['email' => 'sita@example.com']]);
    paidOrder('OLD', ['paid_at' => '2012-01-01 00:00:00']);
    paidOrder('OPEN', ['status' => 'pending', 'paid_at' => null]);

    $rows = exported([]);
    expect(array_column($rows, 'reference'))->toBe(['A', 'OLD'])
        ->and($rows[0])->toMatchArray(['amount' => '100.00', 'refunded' => '25.50', 'fee' => '2.00', 'net' => '', 'status' => 'partially_refunded', 'paid_ad' => '2025-04-14 00:00:00', 'paid_bs' => '2082-01-01'])
        ->and($rows[1]['paid_bs'])->toBe('')
        ->and(json_encode($rows))->not->toContain('sita');

    expect(array_column(exported(['--by' => 'created', '--status' => 'pending']), 'reference'))->toBe(['OPEN'])
        ->and(array_column(exported(['--from' => '2082-01-01', '--to' => '2082-01-01', '--bs' => true]), 'reference'))->toBe(['A'])
        ->and(exported(['--from' => '2025-04-15']))->toBe([])
        ->and(exported(['--driver' => 'esewa']))->toBe([]);
});

it('neutralises spreadsheet formulas and refuses wrong options', function () {
    paidOrder('=1+1', ['provider_reference' => '@SUM(A1)']);

    expect(exported([])[0])->toMatchArray(['reference' => "'=1+1", 'provider_reference' => "'@SUM(A1)"]);
    $this->artisan('epay:export', ['--from' => '2082-13-01', '--bs' => true])->assertFailed();
    $this->artisan('epay:export', ['--from' => '2025-02-30'])->assertFailed();
    $this->artisan('epay:export', ['--by' => 'anything'])->assertFailed();
    $this->artisan('epay:export', ['--status' => 'anything'])->assertFailed();
    $this->artisan('epay:export', ['--from' => '2025-02-02', '--to' => '2025-02-01'])->assertFailed();
});
