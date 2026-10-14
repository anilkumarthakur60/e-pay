<?php

use Anil\EPay\Signers\HmacSigner;

// RFC 4231 test case 2: key "Jefe", data "what do ya want for nothing?"
const RFC4231_KEY = 'Jefe';
const RFC4231_DATA = 'what do ya want for nothing?';
const RFC4231_SHA256 = '5bdcc146bf60754e6a042426089575c75a003f089d2739839dec58b964ec3843';
const RFC4231_SHA512 = '164b7a7bfcf819e2e395fbe73b56e0a387bd64222e831fd610270cd7ea2505549758bf75c05a994a6d034f65f8f0e6fdcaeab1a34d4a6b4b636e070a38bce737';

it('produces the RFC 4231 HMAC-SHA256 vector in hex and base64', function () {
    $signer = HmacSigner::sha256(RFC4231_KEY);

    expect($signer->hex(RFC4231_DATA))->toBe(RFC4231_SHA256)
        ->and($signer->base64(RFC4231_DATA))->toBe(base64_encode(hex2bin(RFC4231_SHA256)));
});

it('produces the RFC 4231 HMAC-SHA512 vector in hex', function () {
    expect(HmacSigner::sha512(RFC4231_KEY)->hex(RFC4231_DATA))->toBe(RFC4231_SHA512);
});

it('verifies hex signatures case-insensitively and rejects tampering', function () {
    $signer = HmacSigner::sha512(RFC4231_KEY);

    expect($signer->verifyHex(RFC4231_DATA, RFC4231_SHA512))->toBeTrue()
        ->and($signer->verifyHex(RFC4231_DATA, strtoupper(RFC4231_SHA512)))->toBeTrue()
        ->and($signer->verifyHex(RFC4231_DATA.'x', RFC4231_SHA512))->toBeFalse()
        ->and($signer->verifyHex(RFC4231_DATA, substr(RFC4231_SHA512, 0, -1).'0'))->toBeFalse();
});

it('verifies base64 signatures and rejects a wrong key', function () {
    $sig = HmacSigner::sha256(RFC4231_KEY)->base64(RFC4231_DATA);

    expect(HmacSigner::sha256(RFC4231_KEY)->verifyBase64(RFC4231_DATA, $sig))->toBeTrue()
        ->and(HmacSigner::sha256('jefe')->verifyBase64(RFC4231_DATA, $sig))->toBeFalse();
});

it('builds canonical "k=v" and "v1,v2" strings in key order with blanks for missing keys', function () {
    $data = ['b' => '2', 'a' => '1', 'c' => 'x,y'];

    expect(HmacSigner::canonical($data, ['a', 'b', 'missing']))->toBe('a=1,b=2,missing=')
        ->and(HmacSigner::canonical($data, ['a', 'b'], ':', '|'))->toBe('a:1|b:2')
        ->and(HmacSigner::values($data, ['c', 'a', 'none']))->toBe('x,y,1,');
});
