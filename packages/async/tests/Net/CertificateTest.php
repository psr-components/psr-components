<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Tests\Support\Certificates;
use PsrComponents\Async\Tests\Support\Handled;

beforeEach(function (): void {
    if (!extension_loaded('openssl')) {
        $this->markTestSkipped('ext-openssl is not loaded');
    }
});

afterEach(function (): void {
    Extensions::$hidden = [];
});

$encrypted = static function (Certificates $issued, string $passphrase): string {
    $key = openssl_pkey_get_private((string) file_get_contents($issued->key));
    $path = tempnam(sys_get_temp_dir(), 'psr-async-key-');

    if ($key === false || $path === false || !openssl_pkey_export($key, $pem, $passphrase) || file_put_contents($path, $pem) === false) {
        throw new RuntimeException('Cannot write an encrypted key.');
    }

    return $path;
};

it('constructs from a certificate and its key, and from a file holding both', function (): void {
    $issued = Certificates::issue(['a.test']);
    $certificate = new Certificate($issued->chain, $issued->key);

    expect($certificate->chainFile)->toBe($issued->chain)
        ->and($certificate->keyFile)->toBe($issued->key)
        ->and($certificate->passphrase)->toBeNull()
        ->and(new Certificate($issued->both, $issued->both)->chainFile)->toBe($issued->both);
});

it('constructs from an encrypted key with the right passphrase', function () use ($encrypted): void {
    $issued = Certificates::issue(['a.test']);
    $path = $encrypted($issued, 'right');

    try {
        expect(new Certificate($issued->chain, $path, 'right')->passphrase)->toBe('right');
    } finally {
        unlink($path);
    }
});

it('refuses what it cannot use, naming the argument, and raises no warning', function (Closure $make, string $option): void {
    [$error, $warnings] = Handled::warnings(static function () use ($make): ?InvalidOption {
        try {
            $make();
        } catch (InvalidOption $error) {
            return $error;
        }

        return null;
    });

    expect($error?->option)->toBe($option)->and($warnings)->toBe([]);
})->with([
    'a key for another certificate' => [static function (): void {
        new Certificate(Certificates::issue(['a.test'])->chain, Certificates::issue(['b.test'])->key);
    }, 'keyFile'],
    'a chain file that is missing' => [static function (): void {
        new Certificate(sys_get_temp_dir() . '/psr-async-missing-' . bin2hex(random_bytes(4)), Certificates::issue(['a.test'])->key);
    }, 'chainFile'],
    'a chain file that is not PEM' => [static function (): void {
        $path = (string) tempnam(sys_get_temp_dir(), 'psr-async-text-');
        file_put_contents($path, 'not a certificate');

        try {
            new Certificate($path, Certificates::issue(['a.test'])->key);
        } finally {
            unlink($path);
        }
    }, 'chainFile'],
    'a key file that is missing' => [static function (): void {
        new Certificate(Certificates::issue(['a.test'])->chain, sys_get_temp_dir() . '/psr-async-missing-' . bin2hex(random_bytes(4)));
    }, 'keyFile'],
    'a key file that holds no key' => [static function (): void {
        $issued = Certificates::issue(['a.test']);
        new Certificate($issued->chain, $issued->chain);
    }, 'keyFile'],
    'a directory' => [static function (): void {
        new Certificate(sys_get_temp_dir(), Certificates::issue(['a.test'])->key);
    }, 'chainFile'],
]);

it('refuses a wrong passphrase, and a missing one, for an encrypted key', function (?string $passphrase) use ($encrypted): void {
    $issued = Certificates::issue(['a.test']);
    $path = $encrypted($issued, 'right');

    try {
        expect(static fn() => new Certificate($issued->chain, $path, $passphrase))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('passphrase');
        });
    } finally {
        unlink($path);
    }
})->with(['wrong' => ['wrong'], 'missing' => [null]]);

it('needs ext-openssl', function (): void {
    $issued = Certificates::issue(['a.test']);
    Extensions::$hidden = ['openssl'];

    expect(static fn() => new Certificate($issued->chain, $issued->key))->toThrow(static function (MissingExtension $missing): void {
        expect($missing->extension)->toBe('openssl');
    });
});

it('keeps the names of a TlsServer in lower case and chooses by exact name, then by wildcard, then the default', function (): void {
    $issued = Certificates::issue(['a.test']);
    $default = new Certificate($issued->chain, $issued->key);
    $exact = new Certificate($issued->chain, $issued->key);
    $wildcard = new Certificate($issued->chain, $issued->key);
    $tls = new TlsServer($default, ['B.Test' => $exact, '*.C.test' => $wildcard], ['h2', 'http/1.1']);

    expect(array_keys($tls->names))->toBe(['b.test', '*.c.test'])
        ->and($tls->alpn)->toBe(['h2', 'http/1.1'])
        ->and($tls->choose('b.test'))->toBe($exact)
        ->and($tls->choose('B.TEST'))->toBe($exact)
        ->and($tls->choose('x.c.test'))->toBe($wildcard)
        ->and($tls->choose('c.test'))->toBe($default)
        ->and($tls->choose('x.y.c.test'))->toBe($default)
        ->and($tls->choose('localhost'))->toBe($default)
        ->and($tls->choose(null))->toBe($default);
});

it('refuses a TlsServer name that is neither a host name nor a wildcard over one', function (mixed $name): void {
    $issued = Certificates::issue(['a.test']);
    $certificate = new Certificate($issued->chain, $issued->key);

    expect(static fn() => new TlsServer($certificate, [$name => $certificate]))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('names');
    });
})->with([
    'a space' => ['a b.test'],
    'an empty name' => [''],
    'a wildcard in the middle' => ['a.*.test'],
    'a bare wildcard' => ['*'],
    'a wildcard with no dot' => ['*example'],
    'an IP address' => ['127.0.0.1'],
    'a list key' => [0],
    '254 bytes' => [str_repeat('a', 254)],
]);

it('refuses a TlsServer name mapped to something that is not a Certificate', function (): void {
    $issued = Certificates::issue(['a.test']);

    expect(static fn() => new TlsServer(new Certificate($issued->chain, $issued->key), ['b.test' => $issued->chain]))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('names');
    });
});

it('refuses a TlsServer protocol with a comma, an empty one, and one that is not a string', function (mixed $protocol): void {
    $issued = Certificates::issue(['a.test']);

    expect(static fn() => new TlsServer(new Certificate($issued->chain, $issued->key), alpn: [$protocol]))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('alpn');
    });
})->with(['a comma' => ['h2,http/1.1'], 'empty' => [''], 'not a string' => [2]]);
