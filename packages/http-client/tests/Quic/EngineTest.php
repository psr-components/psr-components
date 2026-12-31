<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\Ext\ExtQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Ext\Quic\Connection;

beforeEach(function (): void {
    new ReflectionProperty(Engine::class, 'warned')->setValue(null, false);
});

afterEach(function (): void {
    if (!extension_loaded('psr_http')) {
        Connection::$connecting = null;
    }
});

it('uses the PHP path when the extension is not loaded', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $quic = Engine::connect(null, '127.0.0.1', '127.0.0.1', 9, Tls::insecure(), ['h3']);
    } finally {
        restore_error_handler();
    }

    $quic->close(0);

    expect($quic)->toBeInstanceOf(PhpQuicConnection::class)
        ->and($warnings)->toBe([]);
});

it('uses the extension when its API version matches, handing it the address and the host apart', function (): void {
    $seen = [];
    Connection::$connecting = static function (mixed ...$arguments) use (&$seen): Connection {
        $seen = $arguments;

        return Connection::scripted([]);
    };

    expect(Engine::connect(Engine::API_VERSION, '192.0.2.1', 'example.test', 443, Tls::insecure(), ['h3']))->toBeInstanceOf(ExtQuicConnection::class)
        ->and(array_slice($seen, 0, 4))->toBe(['192.0.2.1', 443, 'example.test', ['h3']]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('falls back with one warning per process when the versions differ', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = [$level, $message];

        return true;
    });
    $connections = [];

    try {
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $connections[] = Engine::connect(1, '127.0.0.1', '127.0.0.1', 9, Tls::insecure(), ['h3']);
        }
    } finally {
        restore_error_handler();
    }

    foreach ($connections as $connection) {
        $connection->close(0);
    }

    expect($connections)->each->toBeInstanceOf(PhpQuicConnection::class)
        ->and($warnings)->toBe([[E_USER_WARNING, 'The psr_http extension speaks QUIC API version 1 and this psr-components/http-client needs version 2, so HTTP/3 runs on the PHP transport. Update whichever is older so they match: "pie install psr-components/ext-http" or "composer update psr-components/http-client".']]);
});

it('falls back for every connection and logs the warning when the error handler throws it', function (): void {
    $log = tempnam(sys_get_temp_dir(), 'engine');
    $previous = ini_set('error_log', $log);
    $calls = 0;
    set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$calls): never {
        ++$calls;

        throw new ErrorException($message, 0, $level, $file, $line);
    });
    $connections = [];

    try {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $connections[] = Engine::connect(1, '127.0.0.1', '127.0.0.1', 9, Tls::insecure(), ['h3']);
        }
    } finally {
        restore_error_handler();
        ini_set('error_log', $previous === false ? '' : $previous);
    }

    foreach ($connections as $connection) {
        $connection->close(0);
    }

    $logged = (string) file_get_contents($log);
    unlink($log);

    expect($connections)->toHaveCount(3)
        ->each->toBeInstanceOf(PhpQuicConnection::class)
        ->and($calls)->toBe(1)
        ->and(substr_count($logged, 'The psr_http extension speaks QUIC API version 1'))->toBe(1)
        ->and($logged)->toContain('The psr_http extension speaks QUIC API version 1 and this psr-components/http-client needs version 2, so HTTP/3 runs on the PHP transport. Update whichever is older so they match: "pie install psr-components/ext-http" or "composer update psr-components/http-client".');
});

it('reports no extension when none is loaded', function (): void {
    expect(Engine::loaded())->toBeNull();
})->skip(extension_loaded('psr_http'), 'the extension is loaded');
