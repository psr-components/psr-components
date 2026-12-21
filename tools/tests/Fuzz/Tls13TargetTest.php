<?php

declare(strict_types=1);

use PhpFuzzer\Config;

$root = dirname(__DIR__, 3);

$load = static function () use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root): void {
        require $root . '/tools/fuzz/tls13.php';
    })();

    return $config;
};

it('is a target the fuzz command accepts', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('tls13');
});

it('lets only a handshake failure end an input and rejects nothing in its seeds', function () use ($root, $load): void {
    $config = $load();
    $seeds = glob($root . '/tools/fuzz/corpus/tls13/*');

    expect($config->allowedExceptions)->toBe([])
        ->and($seeds)->toBeArray()->not->toBeEmpty();

    foreach ((array) $seeds as $seed) {
        ($config->target)((string) file_get_contents($seed));
    }

    foreach (['', "\x00", "\x78\x02\x00\x00\x05", str_repeat("\xff", 64)] as $input) {
        ($config->target)($input);
    }

    restore_error_handler();
    expect(true)->toBeTrue();
});

it('seeds a whole server flight and the same flight message by message', function () use ($root): void {
    $sizes = array_map(static fn(string $seed): int => strlen((string) file_get_contents($seed)), (array) glob($root . '/tools/fuzz/corpus/tls13/*'));

    expect(count($sizes))->toBeGreaterThanOrEqual(12)
        ->and(max($sizes))->toBeGreaterThan(500);
});
