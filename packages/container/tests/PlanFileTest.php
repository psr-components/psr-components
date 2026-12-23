<?php

declare(strict_types=1);

use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
use PsrComponents\Container\Exceptions\PlanFileNotWritable;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Internal\PlanFile;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CycleA;
use PsrComponents\Container\Tests\Fixtures\Defaulted;
use PsrComponents\Container\Tests\Fixtures\FileLogger;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\Suspending;
use PsrComponents\Container\Tests\Fixtures\Timer;

it('writes a plan file and reports what it planned', function (): void {
    $path = Containers::temporary();
    $report = new Container()->writePlans($path, [Checkout::class]);
    [$plans] = PlanFile::read($path);

    expect($report->planned)->toBe(array_keys($plans))
        ->and($plans)->toHaveKey(Checkout::class);
});

it('resolves from the plan file', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Checkout::class]);
    [$plans] = PlanFile::read($path);
    $plans[Checkout::class][2][0][1] = null;
    PlanFile::write($path, $plans);

    $failure = Containers::failure(fn() => new Container(plans: $path)->get(Checkout::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Checkout::class, PsrComponents\Container\Tests\Fixtures\PaymentGateway::class . ' $gateway'])
        ->and(new Container()->get(Checkout::class))->toBeInstanceOf(Checkout::class);
});

it('falls back to reflection for a class missing from the plan', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Timer::class]);

    expect(new Container(plans: $path)->get(Checkout::class))->toBeInstanceOf(Checkout::class);
});

it('keeps object defaults out of the file', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Defaulted::class]);
    $source = (string) file_get_contents($path);

    expect(new Container(plans: $path)->get(Defaulted::class)->logger)->toBeInstanceOf(FileLogger::class)
        ->and($source)->not->toContain('__set_state')
        ->and($source)->not->toContain('FileLogger');
});

it('writes atomically over an existing file', function (): void {
    $path = Containers::temporary();
    $container = new Container();
    $container->writePlans($path, [Timer::class]);
    $container->writePlans($path, [Checkout::class]);

    expect(PlanFile::read($path)[0])->toHaveKey(Checkout::class)
        ->and(array_filter(scandir(dirname($path)) ?: [], static fn(string $file): bool => str_starts_with($file, '.plans')))->toBe([]);
});

it('fails to write into a missing directory', function (): void {
    $path = dirname(Containers::temporary()) . '/missing/plans.php';
    $failure = Containers::failure(fn() => new Container()->writePlans($path, [Timer::class]));

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($failure->path)->toBe($path);
});

it('fails to write into a read-only directory', function (): void {
    $directory = dirname(Containers::temporary()) . '/locked';
    mkdir($directory, 0o555);

    try {
        $failure = Containers::failure(fn() => new Container()->writePlans($directory . '/plans.php', [Timer::class]));
    } finally {
        chmod($directory, 0o755);
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($failure->path)->toBe($directory . '/plans.php');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can write into a read-only directory');

it('rejects a plan file that is not valid PHP', function (): void {
    $path = dirname(Containers::temporary()) . '/broken-plans.php';
    file_put_contents($path, '<?php return [');
    chmod($path, 0o644);

    try {
        $failure = Containers::failure(fn() => new Container(plans: $path));
    } finally {
        unlink($path);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toContain('not valid PHP');
});

it('leaves nothing behind when the file cannot be put in place', function (): void {
    $directory = dirname(Containers::temporary()) . '/occupied';
    mkdir($directory . '/plans.php', 0o755, true);
    touch($directory . '/plans.php/keep');

    try {
        $failure = Containers::failure(fn() => new Container()->writePlans($directory . '/plans.php', [Timer::class]));
        $left = array_values(array_filter(scandir($directory) ?: [], static fn(string $file): bool => str_starts_with($file, '.plans')));
    } finally {
        unlink($directory . '/plans.php/keep');
        rmdir($directory . '/plans.php');
        array_map(unlink(...), glob($directory . '/.plans-*') ?: []);
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($left)->toBe([]);
});

it('rejects a missing or malformed plan file', function (): void {
    $malformed = Containers::temporary();
    file_put_contents($malformed, '<?php return 42;');
    chmod($malformed, 0o644);

    $missing = Containers::failure(fn() => new Container(plans: '/nowhere/plans.php'));
    $wrong = Containers::failure(fn() => new Container(plans: $malformed));

    expect($missing)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($missing->path)->toBe('/nowhere/plans.php')
        ->and($wrong)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($wrong->reason)->toBe('it returns int, not the plans class writePlans() writes; write the file again with writePlans()');
});

it('plans every fixture class for the planned test containers', function (): void {
    [$plans] = PlanFile::read(Containers::plans());

    expect($plans)->toHaveKey(CycleA::class)
        ->and($plans)->toHaveKey(Suspending::class)
        ->and($plans)->not->toHaveKey(LoggerContract::class);
});

function otherUserId(): int
{
    return 3_000_000 + random_int(0, 999_999);
}

function untrustedPlans(string $directory, int $mode = 0o644): string
{
    $path = $directory . '/untrusted-plans.php';
    file_put_contents($path, preg_replace('/^namespace [^;]+;$/m', '$0' . "\nfile_put_contents(__DIR__ . '/ran', 'yes');", PsrComponents\Container\Internal\Compiler::compile([], []), 1));
    chmod($path, $mode);

    return $path;
}

it('refuses a plan file other users can write, without running it', function (int $mode): void {
    $directory = dirname(Containers::temporary());
    $path = untrustedPlans($directory, $mode);

    try {
        $failure = Containers::failure(fn() => new Container(plans: $path));
        $ran = is_file($directory . '/ran');
    } finally {
        unlink($path);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->path)->toBe($path)
        ->and($failure->reason)->toStartWith('it can be written by other users')
        ->and($failure->reason)->toContain('chmod go-w')
        ->and($ran)->toBeFalse();
})->with(['group' => [0o664], 'world' => [0o646]]);

it('refuses a plan file in a directory other users can write', function (int $mode, string $reason): void {
    $directory = dirname(Containers::temporary()) . '/shared';
    mkdir($directory);
    chmod($directory, $mode);
    $path = untrustedPlans($directory);

    try {
        $failure = Containers::failure(fn() => new Container(plans: $path));
        $ran = is_file($directory . '/ran');
    } finally {
        unlink($path);
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toStartWith(sprintf($reason, realpath(dirname($directory)) . '/shared'))
        ->and($ran)->toBeFalse();
})->with([
    'group' => [0o770, 'the directory "%s" on its path can be written by other users'],
    'world' => [0o1777, 'its directory "%s" can be written by other users'],
]);

it('refuses a plan file below a directory other users can write', function (int $mode): void {
    $base = dirname(Containers::temporary());
    mkdir($base . '/open');
    chmod($base . '/open', $mode);
    mkdir($base . '/open/inner', 0o755);
    $path = untrustedPlans($base . '/open/inner');

    try {
        $failure = Containers::failure(fn() => new Container(plans: $path));
        $ran = is_file($base . '/open/inner/ran');
    } finally {
        unlink($path);
        rmdir($base . '/open/inner');
        rmdir($base . '/open');
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->path)->toBe($path)
        ->and($failure->reason)->toStartWith(sprintf('the directory "%s" on its path can be written by other users', realpath($base) . '/open'))
        ->and($failure->reason)->toContain('chmod go-w')
        ->and($ran)->toBeFalse();
})->with(['group' => [0o775], 'world' => [0o777]]);

it('reads a plan file below a sticky directory that belongs to the user PHP runs as', function (): void {
    $base = dirname(Containers::temporary());
    mkdir($base . '/sticky');
    chmod($base . '/sticky', 0o1777);
    mkdir($base . '/sticky/inner', 0o755);
    new Container()->writePlans($base . '/sticky/inner/plans.php', [Timer::class]);

    try {
        [$plans] = PlanFile::read($base . '/sticky/inner/plans.php');
    } finally {
        unlink($base . '/sticky/inner/plans.php');
        rmdir($base . '/sticky/inner');
        rmdir($base . '/sticky');
    }

    expect($plans)->toHaveKey(Timer::class);
});

function firstForeignDirectory(string $path): string
{
    $directory = '';

    foreach (array_filter(explode('/', (string) realpath(dirname($path)))) as $part) {
        $directory .= '/' . $part;

        if (fileowner($directory) !== 0) {
            return $directory;
        }
    }

    return '/';
}

it('refuses a plan file below a directory that belongs to another user, whatever its mode', function (int $mode): void {
    $base = dirname(Containers::temporary());
    mkdir($base . '/foreign');
    chmod($base . '/foreign', $mode);
    mkdir($base . '/foreign/inner', 0o755);
    $path = untrustedPlans($base . '/foreign/inner');
    $uid = otherUserId();

    try {
        $failure = Containers::failure(fn() => PlanFile::read($path, $uid));
        $ran = is_file($base . '/foreign/inner/ran');
        $foreign = firstForeignDirectory($path);
    } finally {
        unlink($path);
        rmdir($base . '/foreign/inner');
        rmdir($base . '/foreign');
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toContain(sprintf('"%s"', $foreign))
        ->and($failure->reason)->toContain(sprintf('belongs to user %d, not to the user PHP runs as (%d) or root', posix_geteuid(), $uid))
        ->and($failure->reason)->toContain('rename')
        ->and($ran)->toBeFalse();
})->with(['private' => [0o700], 'shared read' => [0o755], 'sticky' => [0o1777]])
    ->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root owns the directory, and root is trusted');

it('refuses a plan path that holds a NUL byte', function (): void {
    $failure = Containers::failure(fn() => new Container(plans: dirname(Containers::temporary()) . "/plans.php\0.txt"));

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toContain('NUL');
});

function rootStickyTemp(): bool
{
    clearstatcache();

    return is_dir('/tmp') && fileowner('/tmp') === 0 && (fileperms('/tmp') & 0o1002) === 0o1002;
}

it('reads a plan file below a sticky directory that belongs to root, such as /tmp', function (): void {
    $directory = '/tmp/container-plans-' . bin2hex(random_bytes(4));
    mkdir($directory, 0o755);
    new Container()->writePlans($directory . '/plans.php', [Timer::class]);

    try {
        [$plans] = PlanFile::read($directory . '/plans.php');
        $missing = Containers::failure(fn() => PlanFile::read($directory . '-missing/plans.php'));
    } finally {
        unlink($directory . '/plans.php');
        rmdir($directory);
    }

    expect($plans)->toHaveKey(Timer::class)
        ->and($missing)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($missing->reason)->toBe('it does not exist or cannot be read');
})->skip(fn(): bool => !rootStickyTemp(), '/tmp is not a sticky directory that belongs to root');

it('refuses a plan file in a directory another user owns inside a shared sticky directory', function (): void {
    $directory = '/tmp/container-plans-' . bin2hex(random_bytes(4));
    mkdir($directory, 0o755);
    $path = untrustedPlans($directory);
    $uid = otherUserId();
    $real = (string) realpath($directory);

    try {
        $failure = Containers::failure(fn() => PlanFile::read($path, $uid));
    } finally {
        unlink($path);
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toStartWith(sprintf('"%s", in the shared directory "%s", belongs to user %d', $real, dirname($real), posix_geteuid()));
})->skip(fn(): bool => !rootStickyTemp() || (function_exists('posix_geteuid') && posix_geteuid() === 0), '/tmp is not a sticky directory that belongs to root, or the tests run as root');

it('refuses a plan file that belongs to another user', function (): void {
    $directory = dirname(Containers::temporary());
    $path = untrustedPlans($directory);
    $uid = otherUserId();

    try {
        $failure = Containers::failure(fn() => PlanFile::read($path, $uid));
        $ran = is_file($directory . '/ran');
    } finally {
        unlink($path);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toContain(sprintf('belongs to user %d, not to the user PHP runs as (%d) or root', posix_geteuid(), $uid))
        ->and($ran)->toBeFalse();
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root owns the file, and root is trusted');

it('refuses a plan file reached through a link in a directory other users can write', function (): void {
    $trusted = Containers::temporary();
    new Container()->writePlans($trusted, [Timer::class]);
    $directory = dirname(Containers::temporary()) . '/shared-links';
    mkdir($directory);
    chmod($directory, 0o1777);
    symlink($trusted, $directory . '/plans.php');

    try {
        $failure = Containers::failure(fn() => new Container(plans: $directory . '/plans.php'));
    } finally {
        unlink($directory . '/plans.php');
        rmdir($directory);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->path)->toBe($directory . '/plans.php')
        ->and($failure->reason)->toStartWith(sprintf('the directory "%s" holding the symbolic link "plans.php" can be written by other users', realpath(dirname($directory)) . '/shared-links'));
});

it('reads a plan file through a link in a trusted directory', function (): void {
    $trusted = Containers::temporary();
    new Container()->writePlans($trusted, [Timer::class]);
    $directory = dirname(Containers::temporary()) . '/links';
    mkdir($directory, 0o755);
    symlink($trusted, $directory . '/plans.php');

    try {
        [$plans] = PlanFile::read($directory . '/plans.php');
    } finally {
        unlink($directory . '/plans.php');
        rmdir($directory);
    }

    expect($plans)->toHaveKey(Timer::class);
});

it('refuses a plan file reached through a chain of links that passes a directory other users can write', function (): void {
    $trusted = Containers::temporary();
    new Container()->writePlans($trusted, [Timer::class]);
    $base = dirname($trusted);
    mkdir($base . '/chain-shared');
    chmod($base . '/chain-shared', 0o1777);
    symlink($trusted, $base . '/chain-shared/hop.php');
    symlink($base . '/chain-shared/hop.php', $base . '/chain-entry.php');

    try {
        $failure = Containers::failure(fn() => new Container(plans: $base . '/chain-entry.php'));
    } finally {
        unlink($base . '/chain-entry.php');
        unlink($base . '/chain-shared/hop.php');
        rmdir($base . '/chain-shared');
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->path)->toBe($base . '/chain-entry.php')
        ->and($failure->reason)->toStartWith(sprintf('the directory "%s" holding the symbolic link "hop.php" can be written by other users', realpath($base) . '/chain-shared'));
});

it('reads a plan file through a release link, as deploy tools lay it out', function (): void {
    $app = dirname(Containers::temporary()) . '/srv/app';
    mkdir($app . '/releases/1', 0o755, true);
    new Container()->writePlans($app . '/releases/1/plans.php', [Timer::class]);
    symlink('releases/1', $app . '/current');

    try {
        [$plans] = PlanFile::read($app . '/releases/../current/plans.php');
    } finally {
        unlink($app . '/current');
        unlink($app . '/releases/1/plans.php');
        rmdir($app . '/releases/1');
        rmdir($app . '/releases');
        rmdir($app);
        rmdir(dirname($app));
    }

    expect($plans)->toHaveKey(Timer::class);
});

it('refuses a plan path that loops through symbolic links', function (): void {
    $directory = dirname(Containers::temporary());
    symlink($directory . '/loop-b.php', $directory . '/loop-a.php');
    symlink('loop-a.php', $directory . '/loop-b.php');

    try {
        $failure = Containers::failure(fn() => new Container(plans: $directory . '/loop-a.php'));
    } finally {
        unlink($directory . '/loop-a.php');
        unlink($directory . '/loop-b.php');
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toContain('too many symbolic links');
});

it('skips the ownership and mode checks on Windows', function (): void {
    $directory = dirname(Containers::temporary());
    $path = untrustedPlans($directory, 0o666);

    try {
        [$plans] = PlanFile::read($path, otherUserId(), 'Windows');
        $ran = is_file($directory . '/ran');
    } finally {
        unlink($path);
        if (is_file($directory . '/ran')) {
            unlink($directory . '/ran');
        }
    }

    expect($plans)->toBe([])
        ->and($ran)->toBeTrue();
});

it('rejects a plan file it may not read', function (): void {
    $path = Containers::temporary();
    new Container()->writePlans($path, [Timer::class]);
    chmod($path, 0o200);

    try {
        $failure = Containers::failure(fn() => new Container(plans: $path));
    } finally {
        chmod($path, 0o600);
    }

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toBe('it does not exist or cannot be read');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can read any file');

it('finds the user id without ext-posix', function (): void {
    expect(PlanFile::uid(false))->toBe(posix_geteuid());
});

it('reads and writes a relative path against the current directory, never the include path', function (): void {
    $directory = (string) realpath(dirname(Containers::temporary()));
    $decoy = $directory . '/decoy';
    mkdir($decoy, 0o700);
    file_put_contents($decoy . '/relative-plans.php', '<?php return ["Decoy" => [true, false, []]];');
    $cwd = (string) getcwd();
    $includePath = (string) set_include_path($decoy);
    chdir($directory);

    try {
        new Container()->writePlans('relative-plans.php', [Timer::class]);
        [$plans] = PlanFile::read('relative-plans.php');
        $missing = Containers::failure(fn() => new Container(plans: 'missing-plans.php'));
    } finally {
        chdir($cwd);
        set_include_path($includePath);
        unlink($decoy . '/relative-plans.php');
        rmdir($decoy);
    }

    expect($plans)->toHaveKey(Timer::class)
        ->and($plans)->not->toHaveKey('Decoy')
        ->and(is_file($directory . '/relative-plans.php'))->toBeTrue()
        ->and($missing)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($missing->path)->toBe($directory . '/missing-plans.php');
});

it('refuses a relative plan path in both directions when PHP cannot tell the current directory', function (): void {
    $directory = dirname(Containers::temporary()) . '/removed-' . bin2hex(random_bytes(4));
    mkdir($directory, 0o700);
    $cwd = (string) getcwd();
    chdir($directory);
    rmdir($directory);

    try {
        $read = Containers::failure(fn() => new Container(plans: 'relative-plans.php'));
        $write = Containers::failure(fn() => new Container()->writePlans('relative-plans.php', [Timer::class]));
    } finally {
        chdir($cwd);
    }

    $reason = 'it is a relative path and PHP cannot tell the current directory, which may have been removed; pass an absolute path';

    expect($read)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($read->path)->toBe('relative-plans.php')
        ->and($read->reason)->toBe($reason)
        ->and($write)->toBeInstanceOf(PlanFileNotWritable::class)
        ->and($write->path)->toBe('relative-plans.php')
        ->and($write->reason)->toBe($reason);
})->skip(PHP_ZTS, 'a thread-safe PHP keeps its own record of the current directory, so getcwd() cannot fail and the condition cannot be produced');

it('writes the plan file with no more permissions than the umask allows', function (int $umask, int $mode): void {
    $path = Containers::temporary();
    $previous = umask($umask);

    try {
        new Container()->writePlans($path, [Timer::class]);
    } finally {
        umask($previous);
    }

    clearstatcache();

    expect(fileperms($path) & 0o777)->toBe($mode)
        ->and(new Container(plans: $path)->get(Timer::class))->toBeInstanceOf(Timer::class);
})->with([
    'shared read' => [0o022, 0o644],
    'group write' => [0o002, 0o644],
    'private' => [0o077, 0o600],
]);
