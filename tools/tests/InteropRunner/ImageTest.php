<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);

$manifest = static function (string $path) use ($root): array {
    $decoded = json_decode((string) file_get_contents($root . '/' . $path), true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($decoded));

    return $decoded;
};

$closure = static function () use ($manifest): array {
    $seen = [];
    $queue = ['http-client'];

    while ($queue !== []) {
        $name = array_shift($queue);

        if (isset($seen[$name])) {
            continue;
        }

        $seen[$name] = $manifest('packages/' . $name . '/composer.json');

        foreach (array_keys($seen[$name]['require'] ?? []) as $required) {
            if (str_starts_with($required, 'psr-components/')) {
                $queue[] = substr($required, strlen('psr-components/'));
            }
        }
    }

    return $seen;
};

it('copies the source of every sibling package the client needs into the image', function () use ($root, $closure): void {
    $dockerfile = (string) file_get_contents($root . '/tools/interop-runner/Dockerfile');

    preg_match_all('#^COPY (packages/[^ /]+/src) \1$#m', $dockerfile, $matches);

    $copied = $matches[1];
    $expected = array_map(static fn(string $name): string => 'packages/' . $name . '/src', array_keys($closure()));

    expect(array_diff($expected, $copied))->toBe([]);
});

it('autoloads the namespace of every sibling package the client needs at its path in the image', function () use ($root, $manifest, $closure): void {
    $autoload = $manifest('tools/interop-runner/composer.json')['autoload']['psr-4'];
    $missing = [];

    foreach ($closure() as $name => $package) {
        foreach ($package['autoload']['psr-4'] as $namespace => $directory) {
            if (($autoload[$namespace] ?? null) !== '../../packages/' . $name . '/' . $directory) {
                $missing[] = $namespace;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('requires every psr package the client and its sibling packages require', function () use ($manifest, $closure): void {
    $required = array_keys($manifest('tools/interop-runner/composer.json')['require']);
    $expected = [];

    foreach ($closure() as $package) {
        foreach (array_keys($package['require'] ?? []) as $name) {
            if (str_starts_with($name, 'psr/')) {
                $expected[] = $name;
            }
        }
    }

    expect(array_diff(array_unique($expected), $required))->toBe([]);
});
