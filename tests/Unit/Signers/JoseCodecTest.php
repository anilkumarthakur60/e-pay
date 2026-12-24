<?php

use Anil\EPay\Exceptions\ConfigurationException;
use Anil\EPay\Exceptions\InvalidSignatureException;
use Anil\EPay\Signers\JoseCodec;

function joseKey(string $file): string
{
    return (string) file_get_contents(__DIR__.'/../../Fixtures/certs/'.$file);
}

/** @return array{0: string, 1: string} private and public PEM */
function joseNewKey(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private);

    return [$private, openssl_pkey_get_details($key)['key']];
}

/** Both sides of a conversation; every key pair is different, so a swapped key fails. */
function joseSides(): array
{
    static $sides = null;
    if ($sides === null) {
        [$ourSign, $ourVerify] = joseNewKey();
        [$ourDecrypt, $ourEncrypt] = joseNewKey();
        [$bankSign, $bankVerify] = joseNewKey();
        [$bankDecrypt, $bankEncrypt] = joseNewKey();
        $sides = [
            'us' => new JoseCodec($ourSign, $ourDecrypt, $bankEncrypt, $bankVerify, 'bank-key'),
            'bank' => new JoseCodec($bankSign, $bankDecrypt, $ourEncrypt, $ourVerify, 'our-key'),
            'bankDecrypt' => $bankDecrypt, 'ourVerify' => $ourVerify, 'ourEncrypt' => $ourEncrypt,
        ];
    }

    return $sides;
}

function joseDecode(string $part): string
{
    return (string) base64_decode(strtr($part, '-_', '+/'));
}

it('reads a token made by another JOSE library', function () {
    $codec = new JoseCodec(joseKey('test.key.pem'), joseKey('test.key.pem'), joseKey('test.pub.pem'), joseKey('test.pub.pem'), 'k1');

    expect($codec->decode((string) file_get_contents(__DIR__.'/../../Fixtures/card/himalayan/web-token.jose')))
        ->toBe(['iss' => 'PacoIssuer', 'note' => 'made by web-token']);
});

it('writes tokens only the other side can read', function () {
    $sides = joseSides();
    $token = $sides['us']->encode(['amount' => 100, 'text' => 'नेपाल/1']);

    expect($sides['bank']->decode($token))->toBe(['amount' => 100, 'text' => 'नेपाल/1'])
        ->and(json_decode(joseDecode(explode('.', $token)[0]), true))->toBe(['alg' => 'RSA-OAEP', 'enc' => 'A128CBC-HS256', 'kid' => 'bank-key', 'typ' => 'JWT'])
        ->and($sides['us']->encode(['amount' => 100]))->not->toBe($sides['us']->encode(['amount' => 100]));
    expect(fn () => $sides['us']->decode($token))->toThrow(InvalidSignatureException::class);
});

it('writes signatures the openssl command accepts', function () {
    $sides = joseSides();
    [$header, $key, $iv, $text] = array_map(joseDecode(...), explode('.', $sides['us']->encode(['a' => 1])));
    openssl_private_decrypt($key, $cek, $sides['bankDecrypt'], OPENSSL_PKCS1_OAEP_PADDING);
    [$head, $body, $signature] = explode('.', (string) openssl_decrypt($text, 'aes-128-cbc', substr($cek, 16), OPENSSL_RAW_DATA, $iv));
    $dir = sys_get_temp_dir().'/epay-jose-'.bin2hex(random_bytes(6));
    mkdir($dir);
    try {
        file_put_contents("{$dir}/pub", $sides['ourVerify']);
        file_put_contents("{$dir}/sig", joseDecode($signature));
        file_put_contents("{$dir}/data", "{$head}.{$body}");
        exec('openssl dgst -sha256 -verify '.escapeshellarg("{$dir}/pub").' -signature '.escapeshellarg("{$dir}/sig").' -sigopt rsa_padding_mode:pss '.escapeshellarg("{$dir}/data").' 2>&1', $output);
    } finally {
        array_map(unlink(...), glob("{$dir}/*") ?: []);
        rmdir($dir);
    }

    expect(implode("\n", $output))->toContain('Verified OK');
});

it('refuses a token that was changed in any part', function (int $part) {
    $sides = joseSides();
    $parts = explode('.', $sides['bank']->encode(['status' => 'A']));
    $bytes = joseDecode($parts[$part]);
    $bytes[intdiv(strlen($bytes), 2)] = $bytes[intdiv(strlen($bytes), 2)] ^ "\x01";
    $parts[$part] = rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

    expect(fn () => $sides['us']->decode(implode('.', $parts)))->toThrow(InvalidSignatureException::class);
})->with([0, 1, 2, 3, 4]);

it('refuses a token signed by someone who only knows our public key', function () {
    $sides = joseSides();
    [$attacker] = joseNewKey();
    $forger = new JoseCodec($attacker, $attacker, $sides['ourEncrypt'], $sides['ourVerify'], 'our-key');

    expect(fn () => $sides['us']->decode($forger->encode(['status' => 'A'])))->toThrow(InvalidSignatureException::class);
});

it('refuses text that is not a token', function (string $text) {
    expect(fn () => joseSides()['us']->decode($text))->toThrow(InvalidSignatureException::class);
})->with(['', 'x', 'a.b.c', 'a.b.c.d.e', '{"status":"A"}', 'e30.e30.e30.e30.e30', '....']);

it('accepts keys as PEM or as the single line of base64 the bank issues', function () {
    $line = fn (string $pem) => (string) preg_replace('/-----[^-]+-----|\s/', '', $pem);
    openssl_pkey_export(openssl_pkey_get_private(joseKey('test.key.pem')), $pkcs8);
    $codec = new JoseCodec($line($pkcs8), $line($pkcs8), $line(joseKey('test.pub.pem')), $line(joseKey('test.pub.pem')), 'k');

    expect($codec->decode($codec->encode(['a' => 1])))->toBe(['a' => 1]);
});

it('says which key is wrong without printing it', function () {
    try {
        new JoseCodec(joseKey('test.key.pem'), 'not-a-key-1234', joseKey('test.pub.pem'), joseKey('test.pub.pem'), 'k');
        $this->fail('expected ConfigurationException');
    } catch (ConfigurationException $e) {
        expect($e->getMessage())->toContain('merchant decryption key')->not->toContain('not-a-key-1234');
    }
});
