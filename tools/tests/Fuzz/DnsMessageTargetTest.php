<?php

declare(strict_types=1);

use PhpFuzzer\Config;

$root = dirname(__DIR__, 3);

$load = static function () use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root): void {
        require $root . '/tools/fuzz/dns-message.php';
    })();

    return $config;
};

it('is a target the fuzz command accepts', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/bin/fuzz') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('dns-message');
});

it('lets no exception end an input and rejects nothing in its seeds', function () use ($root, $load): void {
    $config = $load();
    $seeds = glob($root . '/tools/fuzz/corpus/dns-message/*');

    expect($config->allowedExceptions)->toBe([])
        ->and($config->maxLen)->toBe(65_535)
        ->and($seeds)->toBeArray()->not->toBeEmpty();

    $seeded = array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) $seeds);
    $header = "\x12\x34\x81\x80\x00\x01\x00\x01\x00\x00\x00\x00";
    $question = "\x07example\x03com\x00\x00\x01\x00\x01";
    $inputs = [
        ...$seeded,
        '',
        "\x00",
        "\xff",
        str_repeat("\x00", 12),
        str_repeat("\xff", 64),
        $header,
        $header . "\xc0\x0c\x00\x01\x00\x01",
        $header . "\xc0\x0e\xc0\x0c\x00\x01\x00\x01",
        $header . "\xc0\xff\x00\x01\x00\x01",
        $header . str_repeat("\x3f" . str_repeat('a', 63), 4) . "\x00\x00\x01\x00\x01",
        $header . "\x40example\x00\x00\x01\x00\x01",
        $header . $question . "\xc0\x1d\x00\x01\x00\x01\x00\x00\x01\x2c\x00\x04\xc0\x00\x02\x01",
        $header . $question . "\xc0\x0c\x00\x01\x00\x01\x00\x00\x01\x2c\xff\xff\xc0\x00\x02\x01",
        $header . $question . "\xc0\x0c\x00\x05\x00\x01\x00\x00\x01\x2c\x00\x02\xc0\x29",
        $header . $question . "\xc0\x0c\x00\x40\x00\x01\x00\x00\x01\x2c\x00\x0f\x00\x01\x00\x00\x03\x00\x02\x00\x35\x00\x03\x00\x02\x00\x35",
        "\x12\x34\x81\x80\x00\x00\xff\xff\xff\xff\xff\xff" . str_repeat("\x00", 4_084),
        "\x12\x34\x81\x80\x00\x00\x00\x00\x00\x00\x01\x74" . str_repeat("\x00\x00\x29\x04\xd0\x00\x00\x00\x00\x00\x00", 372),
        "\x12\x34\x81\x80\x00\x01\x0f\xf0\x00\x00\x00\x00" . $question . str_repeat("\xc0\x0c\x00\x01\x00\x01\x00\x00\x01\x2c\x00\x04\xc0\x00\x02\x01", 4_080),
        "\x12\x34\x81\x80\x00\x01\x00\x01\x00\x00\x00\x00" . $question . "\xc0\x0c\x00\x10\x00\x01\x00\x00\x01\x2c\xfc\x06" . str_repeat("\xfd" . str_repeat('a', 253), 254) . "\x01a",
    ];

    foreach ($seeded as $seed) {
        for ($length = 0; $length < \strlen($seed); ++$length) {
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
    $directory = sys_get_temp_dir() . '/psr-components-seeds-dns-message-' . getmypid();
    mkdir($directory, 0o700);

    try {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' dns-message ' . escapeshellarg($directory) . ' 2>&1', $output, $status);
        $generated = array_map(basename(...), (array) glob($directory . '/*'));
        $committed = array_map(basename(...), (array) glob($root . '/tools/fuzz/corpus/dns-message/*'));

        expect($status)->toBe(0, implode("\n", $output))
            ->and($generated)->toBe($committed)
            ->and($generated)->not->toBeEmpty();

        foreach ($generated as $name) {
            expect(file_get_contents($directory . '/' . $name))->toBe(file_get_contents($root . '/tools/fuzz/corpus/dns-message/' . $name), $name);
        }
    } finally {
        array_map(unlink(...), (array) glob($directory . '/*'));
        rmdir($directory);
    }
});

it('names dns-message when the seed generator gets no target', function () use ($root): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' 2>&1', $output, $status);

    expect($status)->toBe(2)
        ->and(implode("\n", $output))->toContain('dns-message');
});
