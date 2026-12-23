<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('rolls back and migrates again', function () {
    $tables = ['epay_transactions', 'epay_refunds', 'epay_status_history', 'epay_webhooks', 'epay_payment_links'];
    expect(array_filter($tables, Schema::hasTable(...)))->toBe($tables);

    Artisan::call('migrate:rollback', ['--force' => true]);
    expect(array_filter($tables, Schema::hasTable(...)))->toBe([]);

    Artisan::call('migrate', ['--force' => true]);
    expect(array_filter($tables, Schema::hasTable(...)))->toBe($tables)
        ->and(DB::table('epay_transactions')->count())->toBe(0);
});
