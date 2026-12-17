<?php

declare(strict_types=1);

it('runs on PHP 8.5 or newer', function (): void {
    expect(PHP_VERSION_ID)->toBeGreaterThanOrEqual(80500);
});

it('pins the same Vale version locally and in CI', function (): void {
    $root = dirname(__DIR__, 2);
    preg_match('/^vale = "([0-9.]+)"$/m', (string) file_get_contents($root . '/mise.toml'), $local);
    preg_match_all('/vale_([0-9.]+)_Linux_64-bit\.tar\.gz/', (string) file_get_contents($root . '/.github/workflows/ci.yml'), $ci);

    expect($local[1] ?? null)->not->toBeNull()
        ->and(array_unique($ci[1]))->toBe([$local[1] ?? null]);
});

it('indents the root composer.json with two spaces, as .editorconfig asks', function (): void {
    expect((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'))->toStartWith("{\n  \"name\"");
});
