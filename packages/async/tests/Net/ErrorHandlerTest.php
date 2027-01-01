<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Certificates;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Paths;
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

it('reads and closes after a TLS write found the peer gone under an application handler that returns true, and calls it for nothing', function (Closure $run, Closure $pair): void {
    [$seen, $warnings] = Handled::warnings(static fn(): mixed => $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        $b->write('last');
        $b->close();
        $seen = [Sockets::lose(static fn() => $a->write('x')) instanceof ConnectionLost];

        try {
            $seen[] = $a->read(timeout: 1);
        } catch (ConnectionLost $lost) {
            $seen[] = $lost::class;
        }

        $a->close();

        return $seen;
    }));

    expect($seen)->toBe([true, OPENSSL_VERSION_NUMBER >= 0x40000000 ? ConnectionLost::class : 'last'])->and($warnings)->toBe([]);
})->with(Carriers::only('tls'))->skip(!extension_loaded('openssl'), 'ext-openssl is not loaded');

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

it('throws TlsFailed from a server handshake on bytes that are not TLS under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$failed, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?TlsFailed {
        $certificate = Certificates::issue(['localhost']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $raw = Tls::dial((int) $listener->port);
        fwrite($raw, "GET / HTTP/1.1\r\n\r\n");
        $server = $listener->accept(timeout: 1);
        $listener->close();

        try {
            $server?->secure(new TlsServer(new Certificate($certificate->chain, $certificate->key)), timeout: 1);
        } catch (TlsFailed $failed) {
            return $failed;
        } finally {
            fclose($raw);
        }

        return null;
    }));

    expect($failed)->toBeInstanceOf(TlsFailed::class)->and($warnings)->toBe([]);
})->with(Backends::runners())->skip(!extension_loaded('openssl'), 'ext-openssl is not loaded');

it('reads a ClientHello that arrives in pieces under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$alpn, $warnings] = Handled::warnings(static fn(): mixed => $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $certificate = Certificates::issue(['localhost']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $relay = Tls::relay($scope, (int) $listener->port, hold: 50, pause: 0.01);
        $raw = Tls::dial((int) $relay->port);
        $client = $scope->spawn(static fn(): bool => Tls::connect($raw, ['peer_name' => 'localhost', 'cafile' => $certificate->chain, 'alpn_protocols' => 'h2']));
        $server = $listener->accept(timeout: 1);
        $listener->close();
        $server?->secure(new TlsServer(new Certificate($certificate->chain, $certificate->key), alpn: ['h2']), timeout: 1);
        $client->await();

        return $server?->tls?->alpn;
    }, timeout: 2)));

    expect($alpn)->toBe('h2')->and($warnings)->toBe([]);
})->with(Backends::runners())->skip(!extension_loaded('openssl'), 'ext-openssl is not loaded');

it('answers false for a send to a full buffer under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$seen, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        $udp = Sockets::datagram($near);
        $datagram = str_repeat('d', 1_200);
        $sent = 0;

        while ($udp->send($datagram, timeout: 0)) {
            ++$sent;
        }

        $seen = [$sent > 0, $udp->send($datagram, timeout: 0.01)];
        $udp->close();
        fclose($far);

        return $seen;
    }));

    expect($seen)->toBe([true, false])->and($warnings)->toBe([]);
})->with(Backends::runners());

it('refuses a datagram too long to send under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$refused, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?InvalidOption {
        $udp = Udp::bind('127.0.0.1', 0);

        try {
            $udp->send(str_repeat('x', 70_000), $udp->local, timeout: 1);
        } catch (InvalidOption $refused) {
            return $refused;
        } finally {
            $udp->close();
        }

        return null;
    }));

    expect($refused?->option)->toBe('datagram')->and($warnings)->toBe([]);
})->with(Backends::runners());

it('throws PeerUnreachable for a send the system refuses under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$failed, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?PeerUnreachable {
        $udp = Udp::bind('127.0.0.1', 0);

        try {
            $udp->send('x', '[::1]:9', timeout: 1);
        } catch (PeerUnreachable $failed) {
            return $failed;
        } finally {
            $udp->close();
        }

        return null;
    }));

    expect($failed)->toBeInstanceOf(PeerUnreachable::class)->and($warnings)->toBe([]);
})->with(Backends::runners());

it('throws ConnectFailed for a UDP destination refused at once under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$failed, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?ConnectFailed {
        try {
            Udp::connect('fe80::1%nozone9', 53);
        } catch (ConnectFailed $failed) {
            return $failed;
        }

        return null;
    }));

    expect($failed)->toBeInstanceOf(ConnectFailed::class)->and($warnings)->toBe([]);
})->with(Backends::runners());

it('throws ListenFailed for a UDP address it cannot bind under an application handler that returns true, and calls it for nothing', function (Closure $run): void {
    [$failed, $warnings] = Handled::warnings(static fn(): mixed => $run(static function (): ?ListenFailed {
        try {
            Udp::bind('192.0.2.9', 0);
        } catch (ListenFailed $failed) {
            return $failed;
        }

        return null;
    }));

    expect($failed?->address)->toBe('192.0.2.9:0')->and($warnings)->toBe([]);
})->with(Backends::runners());

it('receives a datagram, finds an empty socket and reports a refused peer under an application handler that returns true, and calls it for nothing', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$seen, $warnings] = Handled::warnings(static fn(): mixed => $path(static fn(): mixed => $run(static function () use ($ready): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);
        $a->send('x', $b->local);
        $seen = [$b->receiveFrom(timeout: 1)[0] ?? null, $b->receive(timeout: 0)];
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr($closed->local, (int) strrpos($closed->local, ':') + 1);
        $closed->close();
        $c = $ready(Udp::connect('127.0.0.1', $port));

        $c->send('y');

        try {
            $seen[] = $c->receive(timeout: 0.05);
        } catch (PeerUnreachable $unreachable) {
            $seen[] = $unreachable::class;
        }

        $a->close();
        $b->close();
        $c->close();

        return $seen;
    })));

    expect($seen)->toBe(['x', null, PeerUnreachable::class])->and($warnings)->toBe([]);
})->with(Paths::all())->with(Backends::runners());
