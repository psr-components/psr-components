<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);

$run = static function (string ...$arguments) use ($root): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/fuzz/seeds.php') . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $output, $status);

    return [$status, implode("\n", $output)];
};

$scratch = static function (bool $inCorpus = false) use ($root): string {
    $directory = ($inCorpus ? $root . '/tools/fuzz/corpus' : sys_get_temp_dir()) . '/psr-components-seeds-' . bin2hex(random_bytes(4));
    mkdir($directory, 0o700);

    return $directory;
};

$remove = static function (string $directory): void {
    array_map(static fn(string $name): bool => unlink($directory . '/' . $name), array_diff(scandir($directory) ?: [], ['.', '..']));
    rmdir($directory);
};

it('leaves a file it did not write in place', function () use ($run, $scratch, $remove): void {
    $directory = $scratch(true);

    try {
        file_put_contents($directory . '/.gitkeep', 'keep');
        file_put_contents($directory . '/README', 'notes');
        [$status, $output] = $run('tls13', $directory);

        expect($status)->toBe(0, $output)
            ->and(file_get_contents($directory . '/README'))->toBe('notes')
            ->and(file_get_contents($directory . '/.gitkeep'))->toBe('keep')
            ->and(is_file($directory . '/rfc8448-flight'))->toBeTrue();
    } finally {
        $remove($directory);
    }
});

it('overwrites a seed it wrote before', function () use ($run, $scratch, $remove): void {
    $directory = $scratch(true);

    try {
        file_put_contents($directory . '/rfc8448-flight', 'stale');
        [$status, $output] = $run('tls13', $directory);

        expect($status)->toBe(0, $output)
            ->and(file_get_contents($directory . '/rfc8448-flight'))->not->toBe('stale');
    } finally {
        $remove($directory);
    }
});

it('refuses a directory outside the corpus unless it is empty', function () use ($run, $scratch, $remove): void {
    $directory = $scratch();

    try {
        file_put_contents($directory . '/important.txt', 'data');
        [$status, $output] = $run('x509', $directory);

        expect($status)->toBe(2)
            ->and($output)->toContain('tools/fuzz/corpus')
            ->and(file_get_contents($directory . '/important.txt'))->toBe('data')
            ->and(glob($directory . '/*'))->toBe([$directory . '/important.txt']);
    } finally {
        $remove($directory);
    }
});

it('refuses a directory whose only entry is hidden', function () use ($run, $scratch, $remove): void {
    $directory = $scratch();

    try {
        file_put_contents($directory . '/.hidden', 'data');
        [$status] = $run('x509', $directory);

        expect($status)->toBe(2);
    } finally {
        $remove($directory);
    }
});

it('writes into an empty directory outside the corpus', function () use ($run, $scratch, $remove): void {
    $directory = $scratch();

    try {
        [$status, $output] = $run('x509', $directory);

        expect($status)->toBe(0, $output)
            ->and(glob($directory . '/*'))->not->toBeEmpty();
    } finally {
        $remove($directory);
    }
});
