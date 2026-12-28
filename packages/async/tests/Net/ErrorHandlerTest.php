<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Sockets;

it('throws ConnectFailed for a refused connect under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$failed, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?ConnectFailed {
        $listener = Tcp::listen('127.0.0.1', 0);
        $port = (int) $listener->port;
        $listener->close();

        try {
            Tcp::connect('127.0.0.1', $port, timeout: 1);
        } catch (ConnectFailed $failed) {
            return $failed;
        }

        return null;
    }));

    expect($failed)->toBeInstanceOf(ConnectFailed::class)->and($warnings)->toBe([]);
})->with(Backends::runners());

it('throws ConnectionLost for a reset under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$lost, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?ConnectionLost {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $listener->close();
        $client->write('never read');
        $server?->read(1, timeout: 1);
        $server?->close();

        try {
            $client->read(timeout: 1);
        } catch (ConnectionLost $lost) {
            return $lost;
        } finally {
            $client->close();
        }

        return null;
    }));

    expect($lost)->toBeInstanceOf(ConnectionLost::class)->and($warnings)->toBe([]);
})->with(Backends::runners());

it('throws ConnectionLost for a write to a peer that is gone under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$lost, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?ConnectionLost {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $listener->accept(timeout: 1)?->close();
        $listener->close();
        $lost = Sockets::lose(static fn() => $client->write('x'));
        $client->close();

        return $lost;
    }));

    expect($lost)->toBeInstanceOf(ConnectionLost::class)->and($warnings)->toBe([]);
})->with(Backends::runners());

it('answers an accept with nothing pending under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$accepted, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $accepted = [$listener->accept(timeout: 0), $listener->accept(timeout: 0.01)];
        $listener->close();

        return $accepted;
    }));

    expect($accepted)->toBe([null, null])->and($warnings)->toBe([]);
})->with(Backends::runners());

it('closes a Unix listener whose file is already gone under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    $path = Carriers::path();
    [$gone, $warnings] = Handled::warnings(static fn(): mixed => $run(static function () use ($path): bool {
        $listener = Unix::listen($path);
        unlink($path);
        $listener->close();

        return !file_exists($path);
    }));

    expect($gone)->toBeTrue()->and($warnings)->toBe([]);
})->with(Backends::runners());
