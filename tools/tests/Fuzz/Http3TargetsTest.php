<?php

declare(strict_types=1);

use PhpFuzzer\Config;

$root = dirname(__DIR__, 3);

$load = static function (string $target) use ($root): Config {
    $config = new Config();
    (static function () use ($config, $root, $target): void {
        require $root . '/tools/fuzz/' . $target . '.php';
    })();

    return $config;
};

$targets = ['qpack', 'h3-frames'];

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

    $inputs = [...array_map(static fn(string $seed): string => (string) file_get_contents($seed), (array) $seeds), '', "\x00", "\x01", "\xff", "\xfe", str_repeat("\xff", 64), str_repeat("\x00", 64), str_repeat("\xfe\x00", 9)];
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
})->with($targets);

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
    'qpack' => ['qpack', ['encoder-instruction', 'request', 'response', 'rfc9204-b1', 'sections-with-0xff']],
    'h3-frames' => ['h3-frames', ['goaway', 'request-sequence', 'settings']],
]);

it('names the HTTP/3 targets when the seed generator gets none', function () use ($root, $targets): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' 2>&1', $output, $status);

    expect($status)->toBe(2);

    foreach ($targets as $target) {
        expect(implode("\n", $output))->toContain($target);
    }
});
