<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

function extLifetimeServer(): UdpServer
{
    return UdpServer::start(accept: static fn(): TestServer => UdpServer::testServer());
}

function extLifetimeConnect(UdpServer $udp): Connection
{
    return Connection::connect(UdpServer::HOST, $udp->port, UdpServer::HOST, ['h3'], [
        'maxIdleTimeout' => 30_000,
        'initialMaxData' => 16_777_216,
        'initialMaxStreamDataBidiLocal' => 4_194_304,
        'initialMaxStreamDataBidiRemote' => 0,
        'initialMaxStreamDataUni' => 1_048_576,
        'initialMaxStreamsBidi' => 0,
        'initialMaxStreamsUni' => 16,
        'ackDelayExponent' => 3,
        'maxAckDelay' => 25,
        'activeConnectionIdLimit' => 4,
    ]);
}

/** @param Closure(Connection): bool $done */
function extLifetimeDrive(Connection $connection, Closure $done): void
{
    $deadline = Deadline::in(5);
    $connection->process();

    while (!$done($connection)) {
        if ($deadline->passed()) {
            throw new RuntimeException('The extension connection did not reach the expected state within five seconds.');
        }

        $timer = $connection->nextTimer();

        try {
            Loop::running()->readable($connection->socket(), $timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
        } catch (Failure) {
        }

        $connection->process();
    }
}

function extLifetimePaused(UdpServer $udp): Connection
{
    $connection = extLifetimeConnect($udp);
    extLifetimeDrive($connection, static fn(Connection $connection): bool => $connection->pendingCertificates() !== null);

    return $connection;
}

function extLifetimeHandshake(UdpServer $udp): bool
{
    $connection = extLifetimePaused($udp);
    $connection->verdict(null);
    extLifetimeDrive($connection, static fn(Connection $connection): bool => $connection->established());
    $established = $connection->established() && $connection->alpn() === 'h3';
    $connection->close(0x100);

    return $established;
}

it('frees a connection whose handshake waits for a verdict', function (): void {
    [$chain, $fresh] = new Loop()->run(static function (): array {
        $udp = extLifetimeServer();
        $connection = extLifetimePaused($udp);
        $chain = $connection->pendingCertificates();
        unset($connection);
        gc_collect_cycles();

        return [$chain, extLifetimeHandshake($udp)];
    });

    expect($chain)->toBeArray()->not->toBeEmpty()
        ->and($fresh)->toBeTrue();
})->skip(!extension_loaded('psr_http'), 'needs the psr_http extension');

it('frees a connection that accepted its chain before it processed again', function (): void {
    [$pending, $fresh] = new Loop()->run(static function (): array {
        $udp = extLifetimeServer();
        $connection = extLifetimePaused($udp);
        $connection->verdict(null);
        $pending = $connection->pendingCertificates();
        unset($connection);
        gc_collect_cycles();

        return [$pending, extLifetimeHandshake($udp)];
    });

    expect($pending)->toBeNull()
        ->and($fresh)->toBeTrue();
})->skip(!extension_loaded('psr_http'), 'needs the psr_http extension');

it('fails the handshake for good after a rejecting verdict and sends the alert to the server', function (): void {
    [$closed, $thrown, $again, $close, $established, $fresh] = new Loop()->run(static function (): array {
        $udp = extLifetimeServer();
        $connection = extLifetimePaused($udp);
        $connection->verdict(48, 'no');
        $closed = $connection->closed();
        $thrown = null;

        try {
            $connection->process();
        } catch (Exception $caught) {
            $thrown = $caught;
        }

        $again = null;

        try {
            $connection->established();
        } catch (Exception $caught) {
            $again = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);
        $close = $udp->server->close;
        $established = $udp->server->complete;
        unset($connection);
        gc_collect_cycles();

        return [$closed, $thrown, $again, $close, $established, extLifetimeHandshake($udp)];
    });

    expect($closed)->toBeTrue()
        ->and([$thrown?->event, $thrown?->alert, $thrown?->reason])->toBe([Exception::HANDSHAKE, 48, 'no'])
        ->and([$again?->event, $again?->alert, $again?->reason])->toBe([Exception::HANDSHAKE, 48, 'no'])
        ->and($close)->toEqual(new ConnectionClose(false, 0x130, $close?->frameType ?? -1, $close?->reason ?? ''))
        ->and($established)->toBeFalse()
        ->and($fresh)->toBeTrue();
})->skip(!extension_loaded('psr_http'), 'needs the psr_http extension');

it('sends the alert of each rejecting verdict as CRYPTO_ERROR', function (int $alert): void {
    $close = new Loop()->run(static function () use ($alert): ?ConnectionClose {
        $udp = extLifetimeServer();
        $connection = extLifetimePaused($udp);
        $connection->verdict($alert, 'rejected');
        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);

        return $udp->server->close;
    });

    expect([$close?->application, $close?->code])->toBe([false, 0x100 + $alert]);
})->with([40, 42, 43, 44, 45, 46, 48, 51, 80])->skip(!extension_loaded('psr_http'), 'needs the psr_http extension');

it('refuses a second verdict', function (): void {
    $message = new Loop()->run(static function (): string {
        $udp = extLifetimeServer();
        $connection = extLifetimePaused($udp);
        $connection->verdict(null);

        try {
            $connection->verdict(48, 'too late');
        } catch (LogicException $caught) {
            return $caught->getMessage();
        }

        return 'no exception';
    });

    expect($message)->toBe('There is no certificate chain waiting for a verdict; call verdict() only after pendingCertificates() returned one.');
})->skip(!extension_loaded('psr_http'), 'needs the psr_http extension');

it('holds the handshake while a chain waits for a verdict, however long the server keeps answering', function (): void {
    [$rounds, $seconds, $states, $established] = new Loop()->run(static function (): array {
        $udp = extLifetimeServer();
        $connection = extLifetimePaused($udp);
        $chain = $connection->pendingCertificates();
        $started = hrtime(true);
        $rounds = 0;
        $states = [];

        while ($rounds < 100 || hrtime(true) - $started < 1_000_000_000) {
            try {
                Loop::running()->readable($connection->socket(), Deadline::in(0.01));
            } catch (Failure) {
            }

            $connection->process();
            ++$rounds;
            $states[] = [$connection->established(), $connection->pendingCertificates() === $chain, $udp->server->complete, $udp->server->oneRttReceived, $udp->server->app?->data ?? []];
        }

        $seconds = (hrtime(true) - $started) / 1e9;
        $connection->verdict(null);
        extLifetimeDrive($connection, static fn(Connection $connection): bool => $connection->established());
        $established = [$connection->established(), $connection->alpn()];
        $connection->close(0x100);

        return [$rounds, $seconds, array_values(array_unique(array_map(serialize(...), $states))), $established];
    });

    expect($rounds)->toBeGreaterThanOrEqual(100)
        ->and($seconds)->toBeGreaterThanOrEqual(1.0)
        ->and($states)->toBe([serialize([false, true, false, 0, []])])
        ->and($established)->toBe([true, 'h3']);
})->skip(!extension_loaded('psr_http'), 'needs the psr_http extension');
