<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Script;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Unseen;

it('connects, accepts and echoes, and names each end as the system does', function (Closure $run): void {
    $path = Carriers::path();
    $seen = $run(static function () use ($path): array {
        $listener = Unix::listen($path);
        $client = Unix::connect($path, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $client->write('ping');
        $server?->write((string) $server->read());
        $seen = [$client->read(), $listener->local, $listener->port, $client->local, $client->remote, $server?->local, $server?->remote];
        $client->close();
        $listener->close();

        return $seen;
    });

    expect($seen)->toBe(['ping', $path, null, '', $path, $path, '']);
})->with(Backends::runners());

it('carries its one path with no answer yet when a connect to it times out after 0.05 s', function (Closure $run): void {
    $seen = $run(static function (): array {
        try {
            Unix::connect('/tmp/psr-async-never-answers.sock', timeout: 0.05);
        } catch (TimedOut $error) {
            return [$error->operation, $error->seconds, $error->answers];
        }

        return ['connected'];
    });

    expect($seen)->toBe(['connect', 0.05, ['/tmp/psr-async-never-answers.sock' => null]]);
})->with(Scripted::runners(['/tmp/psr-async-never-answers.sock' => Scripted::dead()]));

it('throws ConnectFailed keyed by the path when nothing is there', function (Closure $run): void {
    $path = Carriers::path();
    $run(static function () use ($path): void {
        expect(static fn() => Unix::connect($path, timeout: 1))->toThrow(static function (ConnectFailed $failed) use ($path): void {
            expect($failed->port)->toBeNull()
                ->and(array_keys($failed->answers))->toBe([$path])
                ->and($failed->answers[$path])->not->toBe('');
        });
    });
})->with(Backends::runners());

it('throws ListenFailed on a path that exists, and leaves the file there', function (Closure $run): void {
    $path = Carriers::path();
    touch($path);

    try {
        $run(static function () use ($path): void {
            expect(static fn() => Unix::listen($path))->toThrow(static function (ListenFailed $failed) use ($path): void {
                expect($failed->address)->toBe($path);
            });
        });

        expect(file_exists($path))->toBeTrue();
    } finally {
        @unlink($path);
    }
})->with(Backends::runners());

it('refuses a path of 104 bytes', function (): void {
    $path = '/tmp/' . str_repeat('p', 99);

    expect(static fn() => Unix::listen($path))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('path');
    })
        ->and(static fn() => Unix::connect($path, timeout: 1))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('path');
        });
});

it('answers a connect with a timeout of 0 with its connection, since a Unix connect needs no wait, and the listener accepts it', function (Closure $run): void {
    $path = Carriers::path();
    $seen = $run(static function () use ($path): array {
        $listener = Unix::listen($path);
        $client = Unix::connect($path, timeout: 0);
        $server = $listener->accept(timeout: 1);
        $client->write('ping');
        $heard = $server?->read(timeout: 1);
        $server?->write('pong');
        $seen = [$heard, $client->read(timeout: 1)];
        $client->close();
        $server?->close();
        $listener->close();

        return $seen;
    });

    expect($seen)->toBe(['ping', 'pong']);
})->with(Backends::runners());

it('refuses a backlog below 1', function (): void {
    expect(static fn() => Unix::listen(Carriers::path(), backlog: 0))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('backlog');
    });
});

it('works outside a runtime', function (): void {
    $listener = Unix::listen(Carriers::path());
    $client = Unix::connect($listener->local, timeout: 1);
    $server = $listener->accept(timeout: 1);
    $client->write('outside');

    expect($server?->read())->toBe('outside');

    $listener->close();
});

it('removes the file it made when the listener closes', function (Closure $run): void {
    $path = Carriers::path();
    $seen = $run(static function () use ($path): array {
        $listener = Unix::listen($path);
        $seen = [file_exists($path)];
        $listener->close();
        $listener->close();
        $seen[] = file_exists($path);

        return $seen;
    });

    expect($seen)->toBe([true, false]);
})->with(Backends::runners());

it('removes the socket it made, and no file of that name elsewhere, when the working directory changed after it listened on a relative path', function (Closure $run): void {
    $base = Carriers::path();
    $before = (string) getcwd();
    mkdir("{$base}/a", recursive: true);
    mkdir("{$base}/b");

    try {
        $seen = $run(static function () use ($base): array {
            chdir("{$base}/a");
            $listener = Unix::listen('s');
            touch("{$base}/b/s");
            chdir("{$base}/b");
            $seen = [$listener->local, file_exists("{$base}/a/s")];
            $listener->close();

            return [...$seen, file_exists("{$base}/a/s"), file_exists("{$base}/b/s")];
        });
    } finally {
        chdir($before);
        @unlink("{$base}/a/s");
        @unlink("{$base}/b/s");
        rmdir("{$base}/a");
        rmdir("{$base}/b");
        rmdir($base);
    }

    expect($seen)->toBe(['s', true, false, true]);
})->with(Backends::runners())->skip(ZEND_THREAD_SAFE, 'on a thread-safe build chdir() does not move the process, so a relative path cannot be aimed at a temporary directory');

it('leaves the file at its path when that is no longer the socket it made', function (Closure $run): void {
    $path = Carriers::path();
    $seen = $run(static function () use ($path): array {
        $first = Unix::listen($path);
        unlink($path);
        $second = Unix::listen($path);
        $first->close();
        $seen = [file_exists($path)];
        $client = Unix::connect($path, timeout: 1);
        $seen[] = $second->accept(timeout: 1)?->remote;
        $client->close();
        $second->close();
        $seen[] = file_exists($path);

        return $seen;
    });

    expect($seen)->toBe([true, '', false]);
})->with(Backends::runners());

it('removes nothing when a listener that never identified its file closes, although nothing is at its path', function (): void {
    Unseen::$unlinked = [];
    stream_wrapper_register('unseen', Unseen::class);

    try {
        [$near] = Pairs::sockets();
        $socket = new StreamOperations()->adopt($near, 'unseen://listener');
        $made = $socket->made;
        $socket->close();
    } finally {
        stream_wrapper_unregister('unseen');
    }

    expect($made)->toBeNull()->and(Unseen::$unlinked)->toBe([]);
});

it('takes a path PHP would read as a URL for the path the system binds, and reaches no stream wrapper with it', function (Closure $run): void {
    $base = Carriers::path();
    $before = (string) getcwd();
    mkdir($base);
    chdir($base);

    try {
        [$seen, $warnings] = Handled::warnings(static fn(): mixed => $run(static function () use ($base): array {
            $listener = Unix::listen('data:x');
            $seen = [$listener->local, file_exists("{$base}/data:x")];
            $listener->close();
            $seen[] = file_exists("{$base}/data:x");

            try {
                Unix::listen('ftp://127.0.0.1:1/x');
                $seen[] = 'listening';
            } catch (ListenFailed $failed) {
                $seen[] = $failed->address;
            }

            return $seen;
        }));
    } finally {
        chdir($before);
        @unlink("{$base}/data:x");
        rmdir($base);
    }

    expect($seen)->toBe(['data:x', true, false, 'ftp://127.0.0.1:1/x'])->and($warnings)->toBe([]);
})->with(Backends::runners())->skip(ZEND_THREAD_SAFE, 'on a thread-safe build chdir() does not move the process, so a relative path cannot be aimed at a temporary directory');

it('reports the name a client bound as its remote name, and shows it escaped when it says the connection was lost', function (Closure $run): void {
    $path = Carriers::path();
    $name = "{$path}c\nFAKE: admin logged in\x1b[31m";

    try {
        $seen = $run(static function () use ($path, $name): array {
            $listener = Unix::listen($path);
            $client = socket_create(AF_UNIX, SOCK_STREAM, 0);
            expect($client)->not->toBeFalse()->and(socket_bind($client, $name))->toBeTrue()->and(socket_connect($client, $path))->toBeTrue();
            $server = $listener->accept(timeout: 1);
            socket_close($client);
            $lost = Sockets::lose(static fn() => $server?->write('x'));
            $server?->close();
            $listener->close();

            return [$server?->remote, $lost?->remote, $lost?->getMessage()];
        });
    } finally {
        @unlink($name);
    }

    expect($seen[0])->toBe($name)
        ->and($seen[1])->toBe($name)
        ->and($seen[2])->toContain("The connection to {$path}c\\x0aFAKE: admin logged in\\x1b[31m was lost")->not->toContain("\n")->not->toContain("\x1b");
})->with(Backends::runners())->skip(!function_exists('socket_create'), 'needs ext-sockets to bind a client\'s name');

it('lets a forked child accept on the listener it inherited, and removes the file only when the parent closes it', function (): void {
    $script = <<<'PHP'
        use PsrComponents\Async\Net\Unix;
        use PsrComponents\Async\Tests\Support\Carriers;
        use PsrComponents\Async\Tests\Support\Forks;

        $path = Carriers::path();
        $listener = Unix::listen($path);
        $pid = pcntl_fork();

        if ($pid === 0) {
            $accepted = $listener->accept(timeout: 2);
            $accepted?->write('child heard ' . $accepted->read(timeout: 2));
            $listener->close();
            exit(0);
        }

        $client = Unix::connect($path, timeout: 2);
        $client->write('hello');
        echo $client->read(timeout: 2), "\n";
        Forks::reap($pid);
        echo 'after a child closed its copy: ', file_exists($path) ? 'kept' : 'removed', "\n";
        $pid = pcntl_fork();

        if ($pid === 0) {
            exit(0);
        }

        Forks::reap($pid);
        echo 'after a child exited holding it: ', file_exists($path) ? 'kept' : 'removed', "\n";
        $client = Unix::connect($path, timeout: 2);
        $accepted = $listener->accept(timeout: 2);
        $client->write('parent');
        echo 'parent heard ', $accepted?->read(timeout: 2), "\n";
        $listener->close();
        echo 'after the parent closed it: ', file_exists($path) ? 'kept' : 'removed', "\n";
        PHP;
    [$status, $stdout, $stderr] = Script::run($script);

    expect([$status, $stdout, $stderr])->toBe([0, "child heard hello\nafter a child closed its copy: kept\nafter a child exited holding it: kept\nparent heard parent\nafter the parent closed it: removed\n", '']);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');
