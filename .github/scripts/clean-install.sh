#!/usr/bin/env bash
# Installs the package in a new Laravel application and starts a payment there.
# Usage: clean-install.sh <empty directory> [laravel version, e.g. 12]
set -euo pipefail

package="$(cd "$(dirname "$0")/../.." && pwd)"
app="$1"
laravel="${2:-}"

composer create-project --quiet --no-interaction --prefer-dist "laravel/laravel${laravel:+:^$laravel.0}" "$app"
cd "$app"
composer config repositories.epay path "$package"
composer require --no-interaction --quiet "anil/e-pay:@dev"
php artisan epay:install --migrate --no-interaction
php artisan migrate:status
php artisan epay:check
php artisan route:list --path=epay

cat > epay-smoke.php <<'PHP'
<?php
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$redirect = EPay::checkout(Anil\EPay\DTO\PaymentRequest::make(Anil\EPay\DTO\Money::rupees(100), 'CLEAN-1'), 'esewa');
$payment = Anil\EPay\Models\Transaction::sole();
if ($redirect->method !== 'POST' || $payment->amount !== 10000) {
    exit(1);
}
echo "Payment started: {$payment->reference} ({$payment->status->value})\n";
PHP
php epay-smoke.php
