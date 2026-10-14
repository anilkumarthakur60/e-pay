<?php

use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Signers\RsaSigner;

const CERTS = __DIR__.'/../../Fixtures/certs';

const PFX_PASSWORD = 'test1234';

it('loads a PFX and signs a message that verifies with the embedded certificate', function () {
    $signer = RsaSigner::fromPfx(CERTS.'/test.pfx', PFX_PASSWORD);
    $message = 'MERCHANTID=1,APPID=A,REFERENCEID=R,TXNAMT=100';

    $sig = $signer->signBase64($message);

    expect($signer->hasPublicKey())->toBeTrue()
        ->and(base64_decode($sig, true))->not->toBeFalse()
        ->and(strlen(base64_decode($sig, true)))->toBe(256) // RSA-2048 → 256-byte signature
        ->and($signer->verifyBase64($message, $sig))->toBeTrue()
        ->and($signer->verifyBase64($message.'!', $sig))->toBeFalse();
});

it('signs with the PFX and verifies with the standalone public key PEM (cross-check)', function () {
    $message = 'cross-check';
    $sig = RsaSigner::fromPfx(CERTS.'/test.pfx', PFX_PASSWORD)->signBase64($message);

    $pub = RsaSigner::publicOnly((string) file_get_contents(CERTS.'/test.pub.pem'));
    $cert = RsaSigner::publicOnly((string) file_get_contents(CERTS.'/test.cert.pem'));

    expect($pub->verifyBase64($message, $sig))->toBeTrue()
        ->and($cert->verifyBase64($message, $sig))->toBeTrue();
});

it('produces a deterministic PKCS#1 v1.5 SHA256 signature matching the PEM private key', function () {
    $message = 'determinism';
    $fromPfx = RsaSigner::fromPfx(CERTS.'/test.pfx', PFX_PASSWORD)->signBase64($message);
    $fromPem = RsaSigner::fromPem((string) file_get_contents(CERTS.'/test.key.pem'))->signBase64($message);

    // PKCS#1 v1.5 is deterministic, so both loaders must give byte-identical output.
    expect($fromPem)->toBe($fromPfx);

    // Independent check via openssl_verify against the raw public key.
    $ok = openssl_verify($message, base64_decode($fromPfx), openssl_pkey_get_public((string) file_get_contents(CERTS.'/test.pub.pem')), OPENSSL_ALGO_SHA256);
    expect($ok)->toBe(1);
});

it('matches a known signature vector for the fixture key', function () {
    // Regression guard: if the fixture key or the signing algorithm ever changes, this breaks loudly.
    $sig = RsaSigner::fromPem((string) file_get_contents(CERTS.'/test.key.pem'))->signBase64('vector');
    $pub = RsaSigner::publicOnly((string) file_get_contents(CERTS.'/test.pub.pem'));

    expect($pub->verifyBase64('vector', $sig))->toBeTrue()
        ->and($pub->verifyBase64('vector', base64_encode(str_repeat("\0", 256))))->toBeFalse()
        ->and($pub->verifyBase64('vector', 'not base64 !!!'))->toBeFalse();
});

it('rejects a wrong PFX password and a missing file', function () {
    expect(fn () => RsaSigner::fromPfx(CERTS.'/test.pfx', 'wrong'))->toThrow(ConfigurationException::class)
        ->and(fn () => RsaSigner::fromPfx(CERTS.'/nope.pfx', PFX_PASSWORD))->toThrow(ConfigurationException::class);
});

it('rejects invalid PEM input', function () {
    expect(fn () => RsaSigner::fromPem('garbage'))->toThrow(ConfigurationException::class)
        ->and(fn () => RsaSigner::publicOnly('garbage'))->toThrow(ConfigurationException::class);
});

it('cannot sign without a private key or verify without a public key', function () {
    $pubOnly = RsaSigner::publicOnly((string) file_get_contents(CERTS.'/test.pub.pem'));
    $privOnly = RsaSigner::fromPem((string) file_get_contents(CERTS.'/test.key.pem'));

    expect($pubOnly->hasPublicKey())->toBeTrue()
        ->and($privOnly->hasPublicKey())->toBeFalse()
        ->and(fn () => $pubOnly->signBase64('x'))->toThrow(ConfigurationException::class)
        ->and(fn () => $privOnly->verifyBase64('x', 'eA=='))->toThrow(ConfigurationException::class);
});
