<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;

$root = dirname(__DIR__, 3);

$load = static function () use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root): void {
        require $root . '/tools/fuzz/x509.php';
    })();

    return $config;
};

it('is a target the fuzz command accepts', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('x509');
});

it('lets only a handshake failure end an input and agrees with OpenSSL on its seeds', function () use ($root, $load): void {
    $config = $load();
    $seeds = glob($root . '/tools/fuzz/corpus/x509/*') ?: [];
    $outcomes = [];

    try {
        foreach ([...array_map(static fn(string $seed): string => (string) file_get_contents($seed), $seeds), '', "\x30", "\x30\x80\x00\x00", str_repeat("\xff", 64)] as $input) {
            try {
                ($config->target)($input);
                $outcomes[] = 'agreed';
            } catch (HandshakeFailure) {
                $outcomes[] = 'rejected';
            }
        }
    } finally {
        restore_error_handler();
    }

    expect($config->allowedExceptions)->toBe([HandshakeFailure::class])
        ->and($seeds)->not->toBeEmpty()
        ->and(array_count_values($outcomes))->toHaveKeys(['agreed', 'rejected'])
        ->and(array_slice($outcomes, -4))->toBe(['rejected', 'rejected', 'rejected', 'rejected']);
});

it('seeds DNS names, IP addresses and malformed subjectAltName extensions', function () use ($root): void {
    $seeds = array_map(static fn(string $seed): string => (string) file_get_contents($seed), glob($root . '/tools/fuzz/corpus/x509/*') ?: []);

    expect(count($seeds))->toBeGreaterThanOrEqual(12)
        ->and(array_filter($seeds, static fn(string $seed): bool => str_contains($seed, "\x87\x04\x7f\x00\x00\x01")))->not->toBeEmpty()
        ->and(array_filter($seeds, static fn(string $seed): bool => str_contains($seed, "\x30\x80\x82")))->not->toBeEmpty();
});

it('regenerates its seeds with tools/fuzz/seeds.php', function () use ($root): void {
    $directory = sys_get_temp_dir() . '/psr-components-seeds-x509-' . getmypid();
    mkdir($directory, 0o700);

    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' x509 ' . escapeshellarg($directory) . ' 2>&1', $output, $status);

        expect($status)->toBe(0, implode("\n", $output))
            ->and(array_map(basename(...), (array) glob($directory . '/*')))->toBe(array_map(basename(...), (array) glob($root . '/tools/fuzz/corpus/x509/*')));
    } finally {
        array_map(unlink(...), (array) glob($directory . '/*'));
        rmdir($directory);
    }
});
