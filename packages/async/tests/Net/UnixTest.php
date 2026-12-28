<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Script;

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
