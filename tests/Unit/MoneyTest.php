<?php

use Anil\EPay\DTO\Money;
use Anil\EPay\Support\Redactor;

it('converts rupees to paisa and back', function () {
    expect(Money::rupees(100)->paisa)->toBe(10000)
        ->and(Money::rupees('99.99')->paisa)->toBe(9999)
        ->and(Money::rupees(10.5)->toDecimalString())->toBe('10.50')
        ->and(Money::rupees(10.5)->toCompactString())->toBe('10.5')
        ->and(Money::paisa(10000)->toCompactString())->toBe('100');
});

it('adds and compares', function () {
    $a = Money::rupees(10);
    $b = Money::rupees(5);
    expect($a->add($b)->paisa)->toBe(1500)
        ->and($a->subtract($b)->equals(Money::rupees(5)))->toBeTrue()
        ->and($a->greaterThan($b))->toBeTrue();
});

it('rejects negative', function () {
    Money::paisa(-1);
})->throws(InvalidArgumentException::class);

it('redacts personal data and provider secrets', function () {
    expect(Redactor::redact([
        'email' => 'ram@example.com',
        'phone' => '9800000000',
        'secret_key' => 'secret',
        'nested' => ['wallet_id' => 'wallet-1'],
    ]))->toBe([
        'email' => '[redacted]',
        'phone' => '[redacted]',
        'secret_key' => '[redacted]',
        'nested' => ['wallet_id' => '[redacted]'],
    ]);
});
