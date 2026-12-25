<?php

declare(strict_types=1);

use Nikic\IncludeInterceptor\Interceptor;
use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\VarInt;

$root = dirname(__DIR__, 3);

$load = static function (string $target, ?Closure $applicationError = null, ?Closure $keyLog = null) use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root, $target, $applicationError, $keyLog): void {
        require $root . '/tools/fuzz/' . $target . '.php';
    })();

    return $config;
};

$targets = ['quic-packets', 'quic-frames', 'quic-parameters', 'quic-connection'];

it('is a target the fuzz command accepts', function () use ($root, $targets): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2);

    foreach ($targets as $target) {
        expect(implode("\n", $output))->toContain($target);
    }
});

it('lets only a protocol error end an input and rejects nothing in its seeds', function (string $target) use ($root, $load): void {
    $config = $load($target);
    $seeds = glob($root . '/tools/fuzz/corpus/' . $target . '/*');

    expect($config->allowedExceptions)->toBe([])
        ->and($seeds)->toBeArray()->not->toBeEmpty();

    $inputs = [...array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) $seeds), '', "\x00", "\xff", str_repeat("\xff", 64), str_repeat("\x00", 64)];
    $runs = 0;

    try {
        foreach ($inputs as $input) {
            ($config->target)($input);
            ++$runs;
        }
    } finally {
        restore_error_handler();
    }

    expect($runs)->toBe(count($inputs));
})->with(['quic-packets', 'quic-frames', 'quic-parameters', 'quic-connection']);

it('touches no file while it runs a connection input, each of which costs a fuzzer that intercepts file access a stream wrapper it never frees', function () use ($root, $load): void {
    $config = $load('quic-connection');
    $seeds = array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) glob($root . '/tools/fuzz/corpus/quic-connection/*'));
    $interceptor = new Interceptor(static fn(string $path): ?string => null, ['file']);
    ($config->target)('');
    $interceptor->setUp();

    try {
        $before = count(get_resources());

        foreach ($seeds as $seed) {
            ($config->target)($seed);
        }

        $left = count(get_resources()) - $before;
    } finally {
        $interceptor->tearDown();
        restore_error_handler();
    }

    expect($seeds)->not->toBeEmpty()
        ->and($left)->toBe(0);
});

it('reports an error of the connection\'s own as a crash, and runs the same input clean without one', function () use ($load): void {
    $close = FrameCodec::encode(new ConnectionClose(true, 0x101, 0, 'bye'));
    $input = "\x01\x00" . VarInt::encode(strlen($close)) . $close;
    $crash = null;

    try {
        ($load('quic-connection')->target)($input);
    } finally {
        restore_error_handler();
    }

    try {
        ($load('quic-connection', static fn(int $code): string => throw new TypeError('a stub that breaks the connection'))->target)($input);
    } catch (LogicException $caught) {
        $crash = $caught;
    } finally {
        restore_error_handler();
    }

    expect($crash?->getMessage())->toContain('INTERNAL_ERROR')
        ->and($crash?->getPrevious())->toBeInstanceOf(TypeError::class);
});

it('reports an error of the client\'s own inside the TLS handshake as a crash, whatever its message says', function (string $input) use ($load): void {
    $crash = null;

    try {
        ($load('quic-connection', keyLog: static fn(string $line): never => throw new TypeError('a stub that breaks the handshake'))->target)($input);
    } catch (LogicException $caught) {
        $crash = $caught;
    } finally {
        restore_error_handler();
    }

    expect($crash?->getMessage())->toContain('on an error of its own')->toContain('TLS alert InternalError')
        ->and($crash?->getPrevious())->toBeInstanceOf(TypeError::class);
})->with([
    'an input that only sets up an established connection' => ["\x01"],
    'an input with one operation' => ["\x01\x02\x00"],
]);

it('reads whole datagrams in the packet target', function () use ($load): void {
    expect($load('quic-packets')->maxLen)->toBe(65_527);
});

it('seeds every frame type its codec writes and reads', function () use ($root): void {
    foreach ((array) glob($root . '/tools/fuzz/corpus/quic-frames/*') as $path) {
        $bytes = (string) file_get_contents((string) $path);
        $type = [PacketType::Initial, PacketType::Handshake, PacketType::OneRtt][ord($bytes[0]) % 3];
        $frames = FrameCodec::parse(substr($bytes, 1), $type);

        expect($frames)->not->toBeEmpty()
            ->and(implode('', array_map(FrameCodec::encode(...), $frames)))->toBe(substr($bytes, 1));
    }
});

it('seeds transport parameters that parse and re-encode to themselves', function () use ($root): void {
    $seeds = glob($root . '/tools/fuzz/corpus/quic-parameters/*');

    expect($seeds)->toBeArray()->not->toBeEmpty();

    $accepted = 0;

    foreach ((array) $seeds as $path) {
        $bytes = (string) file_get_contents((string) $path);

        try {
            $parsed = TransportParameters::parseFromServer($bytes);
        } catch (Throwable $error) {
            expect($error->getCode())->toBe(0x08);

            continue;
        }

        ++$accepted;

        expect(TransportParameters::parseFromServer($parsed->encode()))->toEqual($parsed);
    }

    expect($accepted)->toBeGreaterThan(2);
});

it('regenerates its seeds with tools/fuzz/seeds.php', function (string $target, array $names) use ($root): void {
    $directory = sys_get_temp_dir() . '/psr-components-seeds-' . $target . '-' . getmypid();
    mkdir($directory, 0o700);

    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' ' . $target . ' ' . escapeshellarg($directory) . ' 2>&1', $output, $status);
        $generated = array_map(basename(...), (array) glob($directory . '/*'));

        expect($status)->toBe(0, implode("\n", $output))
            ->and($generated)->toBe($names);

        foreach ($names as $name) {
            expect(file_get_contents($directory . '/' . $name))->toBe(file_get_contents($root . '/tools/fuzz/corpus/' . $target . '/' . $name), $name);
        }
    } finally {
        array_map(unlink(...), (array) glob($directory . '/*'));
        rmdir($directory);
    }
})->with([
    'quic-packets' => ['quic-packets', ['coalesced', 'short']],
    'quic-frames' => ['quic-frames', ['ack-ranges', 'close', 'crypto', 'stream']],
    'quic-parameters' => ['quic-parameters', ['all-fields', 'duplicate', 'empty', 'migration-with-value', 'server-typical', 'short-token', 'unknown-parameter']],
    'quic-connection' => ['quic-connection', ['close', 'every-frame', 'handshake', 'handshake-answered', 'idle', 'new-connection-ids', 'overlapping-fragments', 'reset-then-data', 'stream-echo']],
]);

it('names the QUIC targets when the seed generator gets none', function () use ($root, $targets): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' 2>&1', $output, $status);

    expect($status)->toBe(2);

    foreach ($targets as $target) {
        expect(implode("\n", $output))->toContain($target);
    }
});
