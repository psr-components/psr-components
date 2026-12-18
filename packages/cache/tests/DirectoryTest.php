<?php

declare(strict_types=1);

use PsrComponents\Cache\Exceptions\DirectoryNotWritable;
use PsrComponents\Cache\Exceptions\PosixUnavailable;
use PsrComponents\Cache\Exceptions\UnsafeDirectory;
use PsrComponents\Cache\Exceptions\UnsupportedPlatform;
use PsrComponents\Cache\Internal\Directory;
use PsrComponents\Cache\Tests\Fixtures\Filesystems;

function strangerUid(): int
{
    return 3_000_000 + random_int(0, 999_999);
}

it('creates a missing directory 0700 and returns its real path', function (): void {
    $parent = Filesystems::fresh();
    $path = Directory::prepare($parent . '/nested/cache', false);

    expect($path)->toBe($parent . '/nested/cache')
        ->and(fileperms($path) & 0o777)->toBe(0o700);
});

it('creates the default directory under the system temp directory, named for the user', function (): void {
    $path = Directory::prepare(null, false);

    expect($path)->toBe(realpath(sys_get_temp_dir() . '/psr-components-cache-' . Directory::uid()))
        ->and(fileperms($path) & 0o777)->toBe(0o700);
});

it('refuses a group-writable directory unless trustGroup is set', function (): void {
    $path = Filesystems::fresh();
    chmod($path, 0o770);

    expect(static fn(): string => Directory::prepare($path, false))->toThrow(UnsafeDirectory::class, 'can be written by its group')
        ->and(Directory::prepare($path, true))->toBe($path);
});

it('refuses a world-writable directory, even with trustGroup', function (bool $trustGroup): void {
    $path = Filesystems::fresh();
    chmod($path, 0o777);

    Directory::prepare($path, $trustGroup);
})->with([false, true])->throws(UnsafeDirectory::class, 'can be written by every user');

it('refuses a default directory that is a symbolic link', function (): void {
    $uid = strangerUid();
    $default = sys_get_temp_dir() . '/psr-components-cache-' . $uid;
    symlink(Filesystems::fresh(), $default);

    try {
        Directory::prepare(null, false, uid: $uid);
    } finally {
        unlink($default);
    }
})->throws(UnsafeDirectory::class, 'is a symbolic link');

it('accepts an explicit symbolic link to a safe directory', function (): void {
    $target = Filesystems::fresh();
    $link = Filesystems::fresh() . '/link';
    symlink($target, $link);

    expect(Directory::prepare($link, false))->toBe($target);
});

it('refuses a path that is not a directory', function (): void {
    $file = Filesystems::fresh() . '/file';
    touch($file);

    Directory::prepare($file, false);
})->throws(UnsafeDirectory::class, 'is not a directory');

it('refuses Windows', function (): void {
    Directory::prepare(null, false, 'Windows');
})->throws(UnsupportedPlatform::class, 'Windows');

it('refuses a default directory another user created first', function (): void {
    $uid = strangerUid();
    $default = sys_get_temp_dir() . '/psr-components-cache-' . $uid;

    try {
        Directory::prepare(null, false, uid: $uid);
    } finally {
        rmdir($default);
    }
})->throws(UnsafeDirectory::class, 'directory:');

it('accepts a directory another user owns when trustGroup is set and the group is ours', function (): void {
    $path = Filesystems::fresh();

    expect(Directory::prepare($path, true, uid: strangerUid()))->toBe($path);
});

it('ignores trustGroup for the default directory, which no other user should share', function (): void {
    $uid = strangerUid();
    $default = sys_get_temp_dir() . '/psr-components-cache-' . $uid;

    try {
        Directory::prepare(null, true, uid: $uid);
    } finally {
        rmdir($default);
    }
})->throws(UnsafeDirectory::class, 'belongs to another user');

it('refuses a directory it cannot write', function (string $child): void {
    $path = Filesystems::fresh();
    chmod($path, 0o500);

    try {
        Directory::prepare($path . $child, false);
    } finally {
        chmod($path, 0o700);
    }
})->with(['itself' => [''], 'a missing child' => ['/child']])->throws(DirectoryNotWritable::class)->skip(Filesystems::root(), 'root writes everywhere');

it('needs ext-posix for trustGroup', function (): void {
    Directory::prepare(Filesystems::fresh(), true, posix: false);
})->throws(PosixUnavailable::class, 'posix');

it('finds the user id without ext-posix', function (): void {
    expect(Directory::uid(false))->toBe(posix_geteuid());
});
