<?php

declare(strict_types=1);

use PsrComponents\Tools\Ngtcp2\Vendor;

function ngtcp2Directory(): string
{
    $path = sys_get_temp_dir() . '/psr-components-ngtcp2-' . bin2hex(random_bytes(6));
    mkdir($path, 0o700, true);

    return $path;
}

function ngtcp2Write(string $root, string $path, string $content = 'x'): void
{
    is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0o755, true);
    file_put_contents($root . '/' . $path, $content);
}

function ngtcp2Files(string $root): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
        $files[] = substr($item->getPathname(), strlen($root) + 1);
    }

    sort($files);

    return $files;
}

function ngtcp2Remove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

function ngtcp2Release(string $root): void
{
    foreach ([
        'lib/a.c' => 'int a;',
        'lib/includes/ngtcp2/ngtcp2.h' => '',
        'lib/includes/ngtcp2/version.h.in' => "#define NGTCP2_VERSION \"@PACKAGE_VERSION@\"\n#define NGTCP2_VERSION_NUM @PACKAGE_VERSION_NUM@\n",
        'lib/Makefile.am' => '',
        'lib/CMakeLists.txt' => '',
        'crypto/shared.c' => '',
        'crypto/shared.h' => '',
        'crypto/ossl/ossl.c' => '',
        'crypto/ossl/Makefile.am' => '',
        'crypto/gnutls/gnutls.c' => '',
        'crypto/includes/ngtcp2/ngtcp2_crypto.h' => '',
        'crypto/includes/ngtcp2/Makefile.am' => '',
        'COPYING' => 'licence',
        'README.rst' => '',
    ] as $path => $content) {
        ngtcp2Write($root, $path, $content);
    }
}

afterEach(function (): void {
    foreach ($this->directories ?? [] as $directory) {
        ngtcp2Remove($directory);
        ngtcp2Remove($directory . '.new');
        ngtcp2Remove($directory . '.old');
    }
});

it('copies only what the extension compiles, and replaces what was there', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $target = $parent . '/vendor/ngtcp2';
    $this->directories = [$source, $parent];
    ngtcp2Release($source);
    ngtcp2Write($target, 'lib/stale.c');

    Vendor::install($source, $target, '1.27.0', str_repeat('ab', 32));

    expect(ngtcp2Files($target))->toBe([
        'COPYING', 'SOURCES', 'VERSION',
        'crypto/includes/ngtcp2/ngtcp2_crypto.h', 'crypto/ossl/ossl.c', 'crypto/shared.c', 'crypto/shared.h',
        'lib/a.c', 'lib/includes/ngtcp2/ngtcp2.h', 'lib/includes/ngtcp2/version.h',
    ])
        ->and(file_get_contents($target . '/VERSION'))->toBe("1.27.0\nsha256:" . str_repeat('ab', 32) . "\n")
        ->and(file_get_contents($target . '/SOURCES'))->toBe("vendor/ngtcp2/crypto/ossl/ossl.c\nvendor/ngtcp2/crypto/shared.c\nvendor/ngtcp2/lib/a.c\n")
        ->and(file_get_contents($target . '/lib/includes/ngtcp2/version.h'))->toContain('#define NGTCP2_VERSION "1.27.0"')->toContain('#define NGTCP2_VERSION_NUM 0x011b00')
        ->and(file_exists($target . '.new') || file_exists($target . '.old'))->toBeFalse();
});

it('copies a version.h the release already has', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $this->directories = [$source, $parent];
    ngtcp2Release($source);
    unlink($source . '/lib/includes/ngtcp2/version.h.in');
    ngtcp2Write($source, 'lib/includes/ngtcp2/version.h', 'ready');

    Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('cd', 32));

    expect(file_get_contents($parent . '/ngtcp2/lib/includes/ngtcp2/version.h'))->toBe('ready');
});

it('names a missing path and leaves the target untouched', function (string $missing): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $this->directories = [$source, $parent];
    ngtcp2Release($source);
    ngtcp2Write($parent, 'ngtcp2/kept.c');
    is_dir($source . '/' . $missing) ? ngtcp2Remove($source . '/' . $missing) : unlink($source . '/' . $missing);

    expect(fn() => Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32)))->toThrow(RuntimeException::class, $missing)
        ->and(ngtcp2Files($parent . '/ngtcp2'))->toBe(['kept.c']);
})->with(['crypto/shared.c', 'crypto/ossl/ossl.c', 'crypto/includes', 'lib/includes/ngtcp2', 'COPYING']);

it('needs a version header or its template', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $this->directories = [$source, $parent];
    ngtcp2Release($source);
    unlink($source . '/lib/includes/ngtcp2/version.h.in');

    expect(fn() => Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32)))->toThrow(RuntimeException::class, 'version.h');
});

it('rejects a version or a hash that is malformed', function (): void {
    expect(fn() => Vendor::install('/none', '/none', '1.27', str_repeat('ab', 32)))->toThrow(InvalidArgumentException::class, '"1.27"')
        ->and(fn() => Vendor::install('/none', '/none', '1.27.0', 'AB'))->toThrow(InvalidArgumentException::class, 'SHA-256');
});

it('clears a staging directory a failed run left behind', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $this->directories = [$source, $parent];
    ngtcp2Release($source);
    ngtcp2Write($parent, 'ngtcp2.new/leftover.c');
    ngtcp2Write($parent, 'ngtcp2.old/leftover.c');

    Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32));

    expect(file_exists($parent . '/ngtcp2/leftover.c'))->toBeFalse()
        ->and(is_dir($parent . '/ngtcp2.new') || is_dir($parent . '/ngtcp2.old'))->toBeFalse();
});
