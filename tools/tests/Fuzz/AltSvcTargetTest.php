<?php

declare(strict_types=1);

use PhpFuzzer\Config;

$root = dirname(__DIR__, 3);

$load = static function () use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root): void {
        require $root . '/tools/fuzz/alt-svc.php';
    })();

    return $config;
};

it('is a target the fuzz command accepts', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('alt-svc');
});

it('lets no exception end an input and rejects nothing in its seeds', function () use ($root, $load): void {
    $config = $load();
    $seeds = glob($root . '/tools/fuzz/corpus/alt-svc/*');

    expect($config->allowedExceptions)->toBe([])
        ->and($seeds)->toBeArray()->not->toBeEmpty();

    $inputs = [
        ...array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) $seeds),
        '',
        'clear',
        ',',
        "\x00",
        "\xff",
        'h3=":443"; ma=0',
        'h3="[::1]:443"',
        'h%ff=":443"',
        'h3="a\\"b:443"',
        str_repeat('h3=":443", ', 370),
        str_repeat('a=":1"; x="' . str_repeat('y', 100) . '", ', 20),
        str_repeat("\xff", 64),
    ];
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
    $directory = sys_get_temp_dir() . '/psr-components-seeds-alt-svc-' . getmypid();
    mkdir($directory, 0o700);

    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' alt-svc ' . escapeshellarg($directory) . ' 2>&1', $output, $status);
        $generated = array_map(basename(...), (array) glob($directory . '/*'));
        $committed = array_map(basename(...), (array) glob($root . '/tools/fuzz/corpus/alt-svc/*'));

        expect($status)->toBe(0, implode("\n", $output))
            ->and($generated)->toBe($committed)
            ->and($generated)->not->toBeEmpty();

        foreach ($generated as $name) {
            expect(file_get_contents($directory . '/' . $name))->toBe(file_get_contents($root . '/tools/fuzz/corpus/alt-svc/' . $name), $name);
        }
    } finally {
        array_map(unlink(...), (array) glob($directory . '/*'));
        rmdir($directory);
    }
});

it('names alt-svc when the seed generator gets no target', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('alt-svc');
});
