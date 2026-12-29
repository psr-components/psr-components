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

it('constructs from a certificate and its key, and from a file holding both', function (): void {
    $issued = Certificates::issue(['a.test']);
    $certificate = new Certificate($issued->chain, $issued->key);

    expect($certificate->chainFile)->toBe($issued->chain)
        ->and($certificate->keyFile)->toBe($issued->key)
        ->and($certificate->passphrase->getValue())->toBeNull()
        ->and(new Certificate($issued->both, $issued->both)->chainFile)->toBe($issued->both);
});

it('constructs from an encrypted key with the right passphrase', function (): void {
    $issued = Certificates::issue(['a.test']);

    expect(new Certificate($issued->chain, $issued->encrypted('right'), 'right')->passphrase->getValue())->toBe('right');
});

it('shows its passphrase in no dump, alone or in a TlsServer, and cannot be serialised, with a passphrase or without', function (Closure $holder): void {
    $issued = Certificates::issue(['a.test']);
    $held = $holder(new Certificate($issued->chain, $issued->encrypted('open-sesame-7f3a'), 'open-sesame-7f3a'), new Certificate($issued->chain, $issued->key));
    ob_start();
    var_dump($held);
    debug_zval_dump($held);
    $shown = implode("\n", [(string) ob_get_clean(), print_r($held, true), var_export($held, true), (string) json_encode($held, JSON_UNESCAPED_SLASHES), print_r((array) $held, true)]);

    expect($shown)->toContain($issued->chain)->not->toContain('open-sesame-7f3a')
        ->and(substr_count($shown, $issued->chain))->toBeGreaterThanOrEqual(6)
        ->and(static fn() => serialize($held))->toThrow(Exception::class, "Serialization of 'SensitiveParameterValue' is not allowed");
})->with([
    'a Certificate' => [static fn(Certificate $locked, Certificate $plain): Certificate => $locked],
    'a Certificate that has none' => [static fn(Certificate $locked, Certificate $plain): Certificate => $plain],
    'a TlsServer that serves it by default' => [static fn(Certificate $locked, Certificate $plain): TlsServer => new TlsServer($locked)],
    'a TlsServer that serves it for a name' => [static fn(Certificate $locked, Certificate $plain): TlsServer => new TlsServer($plain, ['a.test' => $locked])],
]);

it('keeps a passphrase out of the arguments in the trace of the exception that refuses it', function (): void {
    $issued = Certificates::issue(['a.test']);
    $key = $issued->encrypted('open-sesame-7f3a');
    $ignored = (string) ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');

    try {
        new Certificate($issued->chain, $key, 'wrong-sesame-91c2');
        $trace = [];
    } catch (InvalidOption $refused) {
        $trace = $refused->getTrace();
    } finally {
        ini_set('zend.exception_ignore_args', $ignored);
    }

    $made = $trace[0] ?? [];
    ob_start();
    var_dump($made);
    $shown = ob_get_clean() . print_r($made, true);

    expect($made['class'] ?? null)->toBe(Certificate::class)
        ->and($made['args'] ?? [])->toHaveCount(3)
        ->and($shown)->toContain($key)->not->toContain('wrong-sesame-91c2');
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

it('refuses a wrong passphrase, and a missing one, for an encrypted key', function (?string $passphrase): void {
    $issued = Certificates::issue(['a.test']);
    $path = $issued->encrypted('right');

    expect(static fn() => new Certificate($issued->chain, $path, $passphrase))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('passphrase');
    });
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

it('refuses a TlsServer protocol with a NUL byte, where PHP would end the list it offers, and shows the name escaped', function (): void {
    $issued = Certificates::issue(['a.test']);
    $certificate = new Certificate($issued->chain, $issued->key);

    expect(static fn() => new TlsServer($certificate, alpn: ['h2', "zz\0junk"]))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('alpn')
            ->and($error->reason)->toContain('with no comma or NUL byte')->toContain("not 'zz\\x00junk'")
            ->and($error->getMessage())->not->toContain("\0");
    });
});

it('takes every other byte in a TlsServer protocol name, and shows a name it refuses for another reason escaped too', function (): void {
    $issued = Certificates::issue(['a.test']);
    $certificate = new Certificate($issued->chain, $issued->key);

    expect(new TlsServer($certificate, alpn: ["\x0a\x0a", "\xff\x01 h2"])->alpn)->toBe(["\x0a\x0a", "\xff\x01 h2"])
        ->and(static fn() => new TlsServer($certificate, alpn: ["h2,\x1b[31m"]))->toThrow(static function (InvalidOption $error): void {
            expect($error->reason)->toContain("not 'h2,\\x1b[31m'");
        })
        ->and(static fn() => new TlsServer($certificate, alpn: [2]))->toThrow(InvalidOption::class, 'not 2.');
});
