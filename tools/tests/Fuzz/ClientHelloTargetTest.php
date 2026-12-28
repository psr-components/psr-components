<?php

declare(strict_types=1);

use PhpFuzzer\Config;

$root = dirname(__DIR__, 3);

$load = static function () use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root): void {
        require $root . '/tools/fuzz/client-hello.php';
    })();

    return $config;
};

it('is a target the fuzz command accepts', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('client-hello');
});

it('lets no exception end an input and rejects nothing in its seeds', function () use ($root, $load): void {
    $config = $load();
    $seeds = glob($root . '/tools/fuzz/corpus/client-hello/*');

    expect($config->allowedExceptions)->toBe([])
        ->and($seeds)->toBeArray()->not->toBeEmpty();

    $seeded = array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) $seeds);
    $inputs = [
        ...$seeded,
        '',
        "\x16\x03\x01\x00",
        "\x16\x03\x01\x40\x00",
        "\x16\x03\x01\x40\x00\x01",
        "\x16\x03\x03\x00\x04\x01\xff\xff\xff",
        "\x16\x03\x01\x00\x09\x01\x00\x00\x05\x03\x03",
        "\x17\x03\x03\x00\x01\x00",
        "\x16\x03\x01\xff\xff",
        "\x00",
        "\xff",
        str_repeat("\x16\x03", 32),
        str_repeat("\xff", 64),
    ];

    foreach ($seeded as $seed) {
        for ($length = 0; $length < min(64, strlen($seed)); ++$length) {
            $inputs[] = substr($seed, 0, $length);
        }
    }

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
});

it('regenerates its seeds with tools/fuzz/seeds.php', function () use ($root): void {
    $directory = sys_get_temp_dir() . '/psr-components-seeds-client-hello-' . getmypid();
    mkdir($directory, 0o700);

    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' client-hello ' . escapeshellarg($directory) . ' 2>&1', $output, $status);
        $generated = array_map(basename(...), (array) glob($directory . '/*'));
        $committed = array_map(basename(...), (array) glob($root . '/tools/fuzz/corpus/client-hello/*'));

        expect($status)->toBe(0, implode("\n", $output))
            ->and($generated)->toBe($committed)
            ->and($generated)->not->toBeEmpty();

        foreach ($generated as $name) {
            expect(file_get_contents($directory . '/' . $name))->toBe(file_get_contents($root . '/tools/fuzz/corpus/client-hello/' . $name), $name);
        }
    } finally {
        array_map(unlink(...), (array) glob($directory . '/*'));
        rmdir($directory);
    }
});

it('names client-hello when the seed generator gets no target', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('client-hello');
});
