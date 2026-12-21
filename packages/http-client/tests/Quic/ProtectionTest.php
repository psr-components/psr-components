<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\RetryIntegrity;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;

const QUIC_A_DCID = '8394c8f03e515708';

it('derives the RFC 9001 A.1 client and server Initial keys', function (): void {
    [$client, $server] = InitialSecrets::for((string) hex2bin(QUIC_A_DCID));

    expect(bin2hex($client->secret))->toBe('c00cf151ca5be075ed0ebfb5c80323c42d6b7db67881289af4008f1f6c357aea')
        ->and(bin2hex($client->key))->toBe('1f369613dd76d5467730efcbe3b1a22d')
        ->and(bin2hex($client->iv))->toBe('fa044b2f42a3fd3b46fb255c')
        ->and(bin2hex($client->hp))->toBe('9f50449e04a0e810283a1e9933adedd2')
        ->and($client->suite)->toBe(CipherSuite::Aes128GcmSha256)
        ->and(bin2hex($server->secret))->toBe('3c199828fd139efd216c155ad844cc81fb82fa8d7446fa7d78be803acdda951b')
        ->and(bin2hex($server->key))->toBe('cf3a5331653c364c88f0f379b6067e37')
        ->and(bin2hex($server->iv))->toBe('0ac1493ca1905853b0bba03e')
        ->and(bin2hex($server->hp))->toBe('c206b8d9b9f0f37644430b490eeaa314');
});

it('protects the RFC 9001 A.2 client Initial byte for byte', function (): void {
    [$client] = InitialSecrets::for((string) hex2bin(QUIC_A_DCID));
    $payload = str_pad((string) hex2bin(
        '060040f1010000ed0303ebf8fa56f12939b9584a3896472ec40bb863cfd3e86804fe3a47f06a2b69484c0000041301130201'
        . '0000c000000010000e00000b6578616d706c652e636f6dff01000100000a00080006001d0017001800100007000504616c70'
        . '6e000500050100000000003300260024001d00209370b2c9caa47fbabaf4559fedba753de171fa71f50f1ce15d43e994ec74'
        . 'd748002b0003020304000d0010000e0403050306030203080408050806002d00020101001c00024001003900320408ffffff'
        . 'ffffffffff05048000ffff07048000ffff0801100104800075300901100f088394c8f03e51570806048000ffff'
    ), 1162, "\0");
    $header = (string) hex2bin('c300000001088394c8f03e5157080000449e00000002');

    $sealed = $client->seal(2, $header, $payload);
    $sample = substr($sealed, 0, 16);
    $mask = $client->mask($sample);

    $protected = $header;
    $protected[0] = \chr(\ord($protected[0]) ^ (\ord($mask[0]) & 0x0f));
    for ($i = 0; $i < 4; ++$i) {
        $protected[18 + $i] = \chr(\ord($protected[18 + $i]) ^ \ord($mask[1 + $i]));
    }

    expect(bin2hex($sample))->toBe('d1b1c98dd7689fb8ec11d242b123dc9b')
        ->and(bin2hex($mask))->toBe('437b9aec36')
        ->and(bin2hex($protected))->toBe('c000000001088394c8f03e5157080000449e7b9aec34')
        ->and(strlen($sealed))->toBe(1178)
        ->and(bin2hex($protected . $sealed))->toBe(
            'c000000001088394c8f03e5157080000449e7b9aec34d1b1c98dd7689fb8ec11d242b123dc9bd8bab936b47d92ec356c0bab'
        . '7df5976d27cd449f63300099f3991c260ec4c60d17b31f8429157bb35a1282a643a8d2262cad67500cadb8e7378c8eb7539e'
        . 'c4d4905fed1bee1fc8aafba17c750e2c7ace01e6005f80fcb7df621230c83711b39343fa028cea7f7fb5ff89eac2308249a0'
        . '2252155e2347b63d58c5457afd84d05dfffdb20392844ae812154682e9cf012f9021a6f0be17ddd0c2084dce25ff9b06cde5'
        . '35d0f920a2db1bf362c23e596d11a4f5a6cf3948838a3aec4e15daf8500a6ef69ec4e3feb6b1d98e610ac8b7ec3faf6ad760'
        . 'b7bad1db4ba3485e8a94dc250ae3fdb41ed15fb6a8e5eba0fc3dd60bc8e30c5c4287e53805db059ae0648db2f64264ed5e39'
        . 'be2e20d82df566da8dd5998ccabdae053060ae6c7b4378e846d29f37ed7b4ea9ec5d82e7961b7f25a9323851f681d582363a'
        . 'a5f89937f5a67258bf63ad6f1a0b1d96dbd4faddfcefc5266ba6611722395c906556be52afe3f565636ad1b17d508b73d874'
        . '3eeb524be22b3dcbc2c7468d54119c7468449a13d8e3b95811a198f3491de3e7fe942b330407abf82a4ed7c1b311663ac698'
        . '90f4157015853d91e923037c227a33cdd5ec281ca3f79c44546b9d90ca00f064c99e3dd97911d39fe9c5d0b23a229a234cb3'
        . '6186c4819e8b9c5927726632291d6a418211cc2962e20fe47feb3edf330f2c603a9d48c0fcb5699dbfe5896425c5bac4aee8'
        . '2e57a85aaf4e2513e4f05796b07ba2ee47d80506f8d2c25e50fd14de71e6c418559302f939b0e1abd576f279c4b2e0feb85c'
        . '1f28ff18f58891ffef132eef2fa09346aee33c28eb130ff28f5b766953334113211996d20011a198e3fc433f9f2541010ae1'
        . '7c1bf202580f6047472fb36857fe843b19f5984009ddc324044e847a4f4a0ab34f719595de37252d6235365e9b84392b0610'
        . '85349d73203a4a13e96f5432ec0fd4a1ee65accdd5e3904df54c1da510b0ff20dcc0c77fcb2c0e0eb605cb0504db87632cf3'
        . 'd8b4dae6e705769d1de354270123cb11450efc60ac47683d7b8d0f811365565fd98c4c8eb936bcab8d069fc33bd801b03ade'
        . 'a2e1fbc5aa463d08ca19896d2bf59a071b851e6c239052172f296bfb5e72404790a2181014f3b94a4e97d117b438130368cc'
        . '39dbb2d198065ae3986547926cd2162f40a29f0c3c8745c0f50fba3852e566d44575c29d39a03f0cda721984b6f440591f35'
        . '5e12d439ff150aab7613499dbd49adabc8676eef023b15b65bfc5ca06948109f23f350db82123535eb8a7433bdabcb909271'
        . 'a6ecbcb58b936a88cd4e8f2e6ff5800175f113253d8fa9ca8885c2f552e657dc603f252e1a8e308f76f0be79e2fb8f5d5fbb'
        . 'e2e30ecadd220723c8c0aea8078cdfcb3868263ff8f0940054da48781893a7e49ad5aff4af300cd804a6b6279ab3ff3afb64'
        . '491c85194aab760d58a606654f9f4400e8b38591356fbf6425aca26dc85244259ff2b19c41b9f96f3ca9ec1dde434da7d2d3'
        . '92b905ddf3d1f9af93d1af5950bd493f5aa731b4056df31bd267b6b90a079831aaf579be0a39013137aac6d404f518cfd468'
        . '40647e78bfe706ca4cf5e9c5453e9f7cfd2b8b4c8d169a44e55c88d4a9a7f9474241e221af44860018ab0856972e194cd934'
        );
});

it('unprotects the RFC 9001 A.3 server Initial', function (): void {
    [, $server] = InitialSecrets::for((string) hex2bin(QUIC_A_DCID));
    $packet = (string) hex2bin(
        'cf000000010008f067a5502a4262b5004075c0d95a482cd0991cd25b0aac406a5816b6394100f37a1c69797554780bb38cc5'
        . 'a99f5ede4cf73c3ec2493a1839b3dbcba3f6ea46c5b7684df3548e7ddeb9c3bf9c73cc3f3bded74b562bfb19fb84022f8ef4'
        . 'cdd93795d77d06edbb7aaf2f58891850abbdca3d20398c276456cbc42158407dd074ee'
    );

    $mask = $server->mask(substr($packet, 22, 16));
    $header = substr($packet, 0, 20);
    $header[0] = \chr(\ord($header[0]) ^ (\ord($mask[0]) & 0x0f));
    $header[18] = \chr(\ord($header[18]) ^ \ord($mask[1]));
    $header[19] = \chr(\ord($header[19]) ^ \ord($mask[2]));

    expect(bin2hex($mask))->toBe('2ec0d8356a')
        ->and(bin2hex($header))->toBe('c1000000010008f067a5502a4262b50040750001')
        ->and(bin2hex((string) $server->open(1, $header, substr($packet, 20))))->toBe(
            '02000000000600405a020000560303eefce7f7b37ba1d1632e96677825ddf73988cfc79825df566dc5430b9a045a12001301'
        . '00002e00330024001d00209d3c940d89690b84d08a60993c144eca684d1081287c834d5311bcf32bb9da1a002b00020304'
        );
});

it('computes and verifies the RFC 9001 A.4 Retry integrity tag', function (): void {
    $retry = (string) hex2bin(
        'ff000000010008f067a5502a4262b5746f6b656e04a265ba2eff4d829058fb3f0f2496ba'
    );
    $dcid = (string) hex2bin(QUIC_A_DCID);
    $body = substr($retry, 0, -16);

    expect(bin2hex(RetryIntegrity::tag($dcid, $body)))->toBe('04a265ba2eff4d829058fb3f0f2496ba')
        ->and(RetryIntegrity::verify($dcid, $retry))->toBeTrue()
        ->and(RetryIntegrity::verify((string) hex2bin('0000000000000000'), $retry))->toBeFalse()
        ->and(RetryIntegrity::verify($dcid, substr($retry, 0, -1) . "\0"))->toBeFalse()
        ->and(RetryIntegrity::verify($dcid, 'short'))->toBeFalse();
});

it('reproduces the RFC 9001 A.5 ChaCha20-Poly1305 short header packet', function (): void {
    $keys = Keys::derive(CipherSuite::ChaCha20Poly1305Sha256, (string) hex2bin('9ac312a7f877468ebe69422748ad00a15443f18203a07d6060f688f30f21632b'));

    expect(bin2hex($keys->key))->toBe('c6d98ff3441c3fe1b2182094f69caa2ed4b716b65488960a7a984979fb23e1c8')
        ->and(bin2hex($keys->iv))->toBe('e0459b3474bdd0e44a41c144')
        ->and(bin2hex($keys->hp))->toBe('25a282b9e82f06f21f488917a4fc8f1b73573685608597d0efcb076b0ab7a7a4');

    $header = (string) hex2bin('4200bff4');
    $sealed = $keys->seal(654_360_564, $header, "\x01");
    $mask = $keys->mask((string) hex2bin('5e5cd55c41f69080575d7999c25a5bfb'));

    expect(bin2hex($sealed))->toBe('655e5cd55c41f69080575d7999c25a5bfb')
        ->and(bin2hex($mask))->toBe('aefefe7d03')
        ->and($keys->open(654_360_564, $header, $sealed))->toBe("\x01");

    $protected = $header;
    $protected[0] = \chr(\ord($protected[0]) ^ (\ord($mask[0]) & 0x1f));
    for ($i = 0; $i < 3; ++$i) {
        $protected[1 + $i] = \chr(\ord($protected[1 + $i]) ^ \ord($mask[1 + $i]));
    }

    expect(bin2hex($protected . $sealed))->toBe('4cfe4189655e5cd55c41f69080575d7999c25a5bfb');
});

it('derives the next generation of keys with the RFC 9001 A.5 ku value and the same header protection key', function (): void {
    $keys = Keys::derive(CipherSuite::ChaCha20Poly1305Sha256, (string) hex2bin('9ac312a7f877468ebe69422748ad00a15443f18203a07d6060f688f30f21632b'));
    $next = $keys->next();

    expect(bin2hex($next->secret))->toBe('1223504755036d556342ee9361d253421a826c9ecdf3c7148684b36b714881f9')
        ->and($next->hp)->toBe($keys->hp)
        ->and($next->key)->not->toBe($keys->key)
        ->and($next->suite)->toBe($keys->suite);
});

it('protects with every cipher suite and rejects tampering without leaving OpenSSL errors', function (CipherSuite $suite): void {
    $keys = Keys::derive($suite, str_repeat("\x42", $suite->hashLength()));
    $header = 'header-bytes';
    $sealed = $keys->seal(7, $header, 'hello quic');

    $flipped = $sealed;
    $flipped[strlen($flipped) - 1] = \chr(\ord($flipped[strlen($flipped) - 1]) ^ 1);

    OpenSslErrors::drain();

    expect($keys->open(7, $header, $sealed))->toBe('hello quic')
        ->and(strlen($sealed))->toBe(10 + 16)
        ->and($keys->open(7, $header, $flipped))->toBeNull()
        ->and($keys->open(7, $header, substr($sealed, 0, -1)))->toBeNull()
        ->and($keys->open(7, $header, substr($sealed, 0, 15)))->toBeNull()
        ->and($keys->open(7, $header, ''))->toBeNull()
        ->and($keys->open(8, $header, $sealed))->toBeNull()
        ->and($keys->open(7, 'other-header', $sealed))->toBeNull()
        ->and(OpenSslErrors::drain())->toBe([])
        ->and(strlen($keys->mask(str_repeat("\x01", 16))))->toBe(5);
})->with([
    CipherSuite::Aes128GcmSha256,
    CipherSuite::Aes256GcmSha384,
    CipherSuite::ChaCha20Poly1305Sha256,
]);
