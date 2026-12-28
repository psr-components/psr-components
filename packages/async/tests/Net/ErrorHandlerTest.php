<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Certificates;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Tls;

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

it('throws ConnectionLost for a TLS reset under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$lost, $warnings] = Handled::warnings(static fn(): mixed => $run(static fn(): ?ConnectionLost => Scope::open(static function (Scope $scope): ?ConnectionLost {
        $certificate = Certificates::issue(['localhost']);
        [$client, $peer, $copying, $leg] = Tls::throughRelay($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $copying->cancel();
        $client->write('never forwarded', timeout: 1);
        $leg->read(1, timeout: 1);
        $leg->close();

        try {
            $client->read(timeout: 1);
        } catch (ConnectionLost $lost) {
            return $lost;
        } finally {
            $client->close();
            fclose($peer);
        }

        return null;
    })));

    expect($lost)->toBeInstanceOf(ConnectionLost::class)->and($warnings)->toBe([]);
})->with(Backends::runners())->skip(!extension_loaded('openssl'), 'ext-openssl is not loaded');

it('throws ConnectionLost for a TLS write to a peer that is gone under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$lost, $warnings] = Handled::warnings(static fn(): mixed => $run(static fn(): ?ConnectionLost => Scope::open(static function (Scope $scope): ?ConnectionLost {
        $certificate = Certificates::issue(['localhost']);
        [$client, $peer, $copying, $leg] = Tls::throughRelay($scope, new TlsClient('localhost', caFile: $certificate->both), ['local_cert' => $certificate->both]);
        $copying->cancel();
        $leg->close();
        $lost = Sockets::lose(static fn() => $client->write('x', timeout: 1));
        $client->close();
        fclose($peer);

        return $lost;
    })));

    expect($lost)->toBeInstanceOf(ConnectionLost::class)->and($warnings)->toBe([]);
})->with(Backends::runners())->skip(!extension_loaded('openssl'), 'ext-openssl is not loaded');

it('throws TlsFailed carrying the handshake\'s warnings under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$failed, $warnings] = Handled::warnings(static fn(): mixed => $run(static fn(): ?TlsFailed => Scope::open(static function (Scope $scope): ?TlsFailed {
        $certificate = Certificates::issue(['localhost']);
        [$client] = Tls::pair($scope, ['local_cert' => $certificate->both]);

        try {
            $client->secure(new TlsClient('localhost'), timeout: 1);
        } catch (TlsFailed $failed) {
            return $failed;
        }

        return null;
    })));

    expect($failed)->toBeInstanceOf(TlsFailed::class)
        ->and($failed?->getMessage())->toContain('certificate verify failed')
        ->and($warnings)->toBe([]);
})->with(Backends::runners())->skip(!extension_loaded('openssl'), 'ext-openssl is not loaded');
