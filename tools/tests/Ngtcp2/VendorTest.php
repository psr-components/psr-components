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

it('refuses a symlinked source file and leaves the target untouched', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $outside = ngtcp2Directory();
    $this->directories = [$source, $parent, $outside];
    ngtcp2Release($source);
    ngtcp2Write($outside, 'secret.c', 'secret');
    symlink($outside . '/secret.c', $source . '/lib/evil.c');
    ngtcp2Write($parent, 'ngtcp2/kept.c');

    expect(fn() => Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32)))->toThrow(RuntimeException::class, 'lib/evil.c')
        ->and(ngtcp2Files($parent . '/ngtcp2'))->toBe(['kept.c'])
        ->and(file_exists($parent . '/ngtcp2.new'))->toBeFalse();
});

it('refuses a source directory that is a symlink', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $outside = ngtcp2Directory();
    $this->directories = [$source, $parent, $outside];
    ngtcp2Release($source);
    ngtcp2Write($outside, 'ngtcp2/ngtcp2.h', 'outside');
    ngtcp2Write($outside, 'ngtcp2/version.h.in', '@PACKAGE_VERSION@');
    ngtcp2Remove($source . '/lib/includes');
    symlink($outside, $source . '/lib/includes');
    ngtcp2Write($parent, 'ngtcp2/kept.c');

    expect(fn() => Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32)))->toThrow(RuntimeException::class, 'lib/includes')
        ->and(ngtcp2Files($parent . '/ngtcp2'))->toBe(['kept.c']);
    unlink($source . '/lib/includes');
});

it('refuses a symlinked version template', function (): void {
    $source = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $outside = ngtcp2Directory();
    $this->directories = [$source, $parent, $outside];
    ngtcp2Release($source);
    ngtcp2Write($outside, 'version.h.in', 'outside');
    unlink($source . '/lib/includes/ngtcp2/version.h.in');
    symlink($outside . '/version.h.in', $source . '/lib/includes/ngtcp2/version.h.in');

    expect(fn() => Vendor::install($source, $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32)))->toThrow(RuntimeException::class, 'version.h.in')
        ->and(file_exists($parent . '/ngtcp2'))->toBeFalse();
});

it('accepts a source reached through a symlinked parent', function (): void {
    $real = ngtcp2Directory();
    $parent = ngtcp2Directory();
    $this->directories = [$real, $parent];
    ngtcp2Release($real);
    symlink($real, $parent . '/link');

    Vendor::install($parent . '/link', $parent . '/ngtcp2', '1.27.0', str_repeat('ab', 32));

    expect(file_exists($parent . '/ngtcp2/COPYING'))->toBeTrue();
    unlink($parent . '/link');
});

it('reads what a vendored copy records', function (): void {
    $directory = ngtcp2Directory();
    $this->directories = [$directory];
    ngtcp2Write($directory, 'VERSION', "1.27.0\nsha256:" . str_repeat('ab', 32) . "\n");

    expect(Vendor::recorded($directory))->toBe(['version' => '1.27.0', 'sha256' => str_repeat('ab', 32)])
        ->and(Vendor::recorded($directory . '/missing'))->toBeNull();
});

it('treats a malformed VERSION as nothing recorded', function (string $content): void {
    $directory = ngtcp2Directory();
    $this->directories = [$directory];
    ngtcp2Write($directory, 'VERSION', $content);

    expect(Vendor::recorded($directory))->toBeNull();
})->with(['empty' => '', 'version only' => "1.27.0\n", 'bad version' => "main\nsha256:" . '' . "\n", 'bad hash' => "1.27.0\nsha256:zz\n"]);

it('accepts an archive that matches what was asked for and what is recorded', function (): void {
    $hash = str_repeat('ab', 32);
    $recorded = ['version' => '1.27.0', 'sha256' => $hash];

    expect(Vendor::mismatch('1.27.0', $hash, null, null))->toBeNull()
        ->and(Vendor::mismatch('1.27.0', $hash, $hash, $recorded))->toBeNull()
        ->and(Vendor::mismatch('1.28.0', str_repeat('cd', 32), null, $recorded))->toBeNull();
});

it('rejects an archive whose hash differs from the one given', function (): void {
    expect(Vendor::mismatch('1.27.0', str_repeat('ab', 32), str_repeat('cd', 32), null))->toBe('The ngtcp2 1.27.0 archive hashes to sha256:' . str_repeat('ab', 32) . ' but sha256:' . str_repeat('cd', 32) . ' was expected. Nothing was vendored. Find out where the expected hash came from before trying again.');
});

it('rejects a re-downloaded release whose hash differs from the recorded one', function (): void {
    expect(Vendor::mismatch('1.27.0', str_repeat('ab', 32), null, ['version' => '1.27.0', 'sha256' => str_repeat('cd', 32)]))->toBe('The ngtcp2 1.27.0 archive now hashes to sha256:' . str_repeat('ab', 32) . ' but sha256:' . str_repeat('cd', 32) . ' is recorded in VERSION. A release asset was replaced. Nothing was vendored; investigate before updating.');
});
