<?php

declare(strict_types=1);

use PsrComponents\Async\Channel;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Internal\ClientHello;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Internal\Warnings;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Certificate;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\TlsServer;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Certificates;
use PsrComponents\Async\Tests\Support\Hellos;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Tls;
use PsrComponents\Async\Tests\Support\Traces;
use PsrComponents\Async\Tests\Support\Watched;

beforeEach(function (): void {
    if (!extension_loaded('openssl')) {
        $this->markTestSkipped('ext-openssl is not loaded');
    }
});

it('picks the certificate for the name in a ClientHello that arrives in two segments', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key), ['b.test' => new Certificate($b->chain, $b->key)], ['h2']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $relay = Tls::relay($scope, (int) $listener->port, hold: 100, pause: 0.03);
        $serving = $scope->spawn(static function () use ($listener, $tls): array {
            $connection = $listener->accept(timeout: 2);
            $began = hrtime(true);
            $connection?->secure($tls, timeout: 2);

            return [$connection?->tls?->alpn, (hrtime(true) - $began) >= 20_000_000];
        });
        $raw = Tls::dial((int) $relay->port);
        $verified = Tls::connect($raw, ['peer_name' => 'b.test', 'cafile' => $b->both, 'alpn_protocols' => 'h2']);

        return [$verified, ...$serving->await()];
    }, timeout: 2));

    expect($seen)->toBe([true, 'h2', true]);
})->with(Backends::runners());

it('gives up at the timeout of the handshake on a ClientHello that never finishes, without spinning', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Certificates::issue(['a.test']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $raw = Tls::dial((int) $listener->port);
        fwrite($raw, substr(Hellos::record('b.test', ['h2'], padding: 600), 0, 100));
        $connection = $listener->accept(timeout: 2);
        $before = getrusage();
        $began = hrtime(true);

        try {
            $connection?->secure(new TlsServer(new Certificate($a->chain, $a->key)), timeout: 0.2);
        } catch (TimedOut $timedOut) {
            $after = getrusage();
            $cpu = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) * 1_000_000 + $after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec'];

            return [$timedOut->operation, (hrtime(true) - $began) >= 200_000_000, (hrtime(true) - $began) < 2_000_000_000, $cpu < 50_000];
        }

        return [];
    });

    expect($seen)->toBe(['handshake', true, true, true]);
})->with(Backends::runners());

it('hands a ClientHello that stalls past its patience to OpenSSL with the default certificate', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key), ['b.test' => new Certificate($b->chain, $b->key)]);
        [$listener, $port] = Tls::listen();
        $relay = Tls::relay($scope, $port, hold: 100, pause: 0.5);
        $raw = Tls::dial((int) $relay->port);
        $accepted = Tls::accept($listener);
        expect($accepted)->not->toBeFalse();
        $server = Sockets::adopt($accepted, new StreamOperations(patience: 300_000_000));
        $began = hrtime(true);
        $counts = $scope->spawn(static function () use ($began): array {
            Task::sleep(max(0, 30_000_000 - (hrtime(true) - $began)) / 1_000_000_000);
            $early = Watched::count();
            Task::sleep(max(0, 400_000_000 - (hrtime(true) - $began)) / 1_000_000_000);

            return [$early, Watched::count()];
        });
        $serving = $scope->spawn(static function () use ($server, $tls, $began): bool {
            $server->secure($tls, timeout: 5);

            return hrtime(true) - $began >= 500_000_000;
        });
        $client = Tls::connect($raw, ['peer_name' => 'b.test', 'verify_peer_name' => false, 'cafile' => $a->chain]);
        [$early, $late] = $counts->await();

        return [$serving->await(), $client, $late - $early];
    }, timeout: 10));

    expect($seen)->toBe([true, true, 1]);
})->with(Backends::runners());

it('times the patience of a ClientHello from its first byte, so a client that starts late still gets the certificate for its name and the readable-hello check', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $names = ['b.test' => new Certificate($b->chain, $b->key)];
        $seen = [];

        foreach (['shares h2' => 'h2', 'shares none' => 'spdy/3'] as $case => $offered) {
            [$listener, $port] = Tls::listen();
            $raw = Tls::dial($port);
            $accepted = Tls::accept($listener);
            expect($accepted)->not->toBeFalse();
            $server = Sockets::adopt($accepted, new StreamOperations(patience: 50_000_000));
            $started = new Channel(1);
            $serving = $scope->spawn(static function () use ($server, $a, $names, $started): string {
                $started->send(hrtime(true));

                try {
                    $server->secure(new TlsServer(new Certificate($a->chain, $a->key), $names, ['h2']), timeout: 2);

                    return 'agreed ' . var_export($server->tls?->alpn, true);
                } catch (TlsFailed $failed) {
                    return $failed->getMessage();
                }
            });
            $began = $started->receive();
            Task::sleep(max(0, 150_000_000 - (hrtime(true) - $began)) / 1_000_000_000);
            $verified = Tls::connect($raw, ['peer_name' => 'b.test', 'cafile' => $b->both, 'alpn_protocols' => $offered]);
            $outcome = $serving->await();
            fclose($raw);
            $seen[$case] = [$verified, str_contains($outcome, 'the client offered only spdy/3') ? 'refused before the handshake' : $outcome];
        }

        return $seen;
    }, timeout: 3));

    expect($seen)->toBe([
        'shares h2' => [true, "agreed 'h2'"],
        'shares none' => [false, 'refused before the handshake'],
    ]);
})->with(Backends::runners());

it('waits for the first byte of a ClientHello until the timeout of the handshake alone, without spinning', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Certificates::issue(['a.test']);
        [$listener, $port] = Tls::listen();
        $raw = Tls::dial($port);
        $accepted = Tls::accept($listener);
        expect($accepted)->not->toBeFalse();
        $server = Sockets::adopt($accepted, new StreamOperations(patience: 50_000_000));
        $before = getrusage();
        $began = hrtime(true);

        try {
            $server->secure(new TlsServer(new Certificate($a->chain, $a->key)), timeout: 0.2);
        } catch (TimedOut $timedOut) {
            $after = getrusage();
            $cpu = ($after['ru_utime.tv_sec'] - $before['ru_utime.tv_sec']) * 1_000_000 + $after['ru_utime.tv_usec'] - $before['ru_utime.tv_usec'];
            fclose($raw);

            return [$timedOut->operation, (hrtime(true) - $began) >= 200_000_000, (hrtime(true) - $began) < 2_000_000_000, $cpu < 50_000];
        }

        return [];
    });

    expect($seen)->toBe(['handshake', true, true, true]);
})->with(Backends::runners());

it('serves the certificate for an exact name, for a wildcard, and the default otherwise', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test', 'c.test', 'x.y.c.test']);
        $b = Certificates::issue(['b.test']);
        $c = Certificates::issue(['*.c.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key), ['b.test' => new Certificate($b->chain, $b->key), '*.C.test' => new Certificate($c->chain, $c->key)]);
        $seen = [];

        foreach (['b.test' => $b, 'X.c.test' => $c, 'a.test' => $a, 'c.test' => $a, 'x.y.c.test' => $a, 'no name' => $a] as $name => $expected) {
            $ssl = $name === 'no name'
                ? ['SNI_enabled' => false, 'peer_name' => 'a.test', 'cafile' => $expected->chain]
                : ['peer_name' => $name, 'cafile' => $expected->chain];
            [$verified] = Tls::against($scope, $tls, $ssl);
            $seen[$name] = $verified;
        }

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe(['b.test' => true, 'X.c.test' => true, 'a.test' => true, 'c.test' => true, 'x.y.c.test' => true, 'no name' => true]);
})->with(Backends::runners());

it('picks the first of its own protocols that the client offered', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        [$verified, $info, $raw] = Tls::against($scope, new TlsServer(new Certificate($a->chain, $a->key), alpn: ['h2', 'http/1.1']), ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => 'http/1.1,h2']);

        return [$verified, $info instanceof TlsInfo ? $info->alpn : $info, stream_get_meta_data($raw)['crypto']['alpn_protocol'] ?? null];
    }, timeout: 2));

    expect($seen)->toBe([true, 'h2', 'h2']);
})->with(Backends::runners());

it('completes with no protocol when the client offers none, or the server names none', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $certificate = new Certificate($a->chain, $a->key);
        [$verified, $info] = Tls::against($scope, new TlsServer($certificate, alpn: ['h2']), ['peer_name' => 'a.test', 'cafile' => $a->chain]);
        $seen = [$verified, $info instanceof TlsInfo ? [$info->version, $info->alpn] : $info];
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $listener->close();
        $scope->spawn(static fn() => $server?->secure(new TlsServer($certificate), timeout: 1));
        $client->secure(new TlsClient('a.test', ['h2'], $a->chain), timeout: 1);
        $seen[] = [$client->tls?->version, $client->tls?->alpn];

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([true, ['TLSv1.3', null], ['TLSv1.3', null]]);
})->with(Backends::runners());

it('refuses, before the handshake, a client that shares no protocol', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        [$verified, $failed, , $server] = Tls::against($scope, new TlsServer(new Certificate($a->chain, $a->key), alpn: ['h2', 'spdy/3']), ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => 'http/1.1']);
        $message = $failed instanceof TlsFailed ? $failed->getMessage() : '';

        try {
            $server->read(timeout: 0);
            $closed = false;
        } catch (SocketClosed) {
            $closed = true;
        }

        return [$verified, $failed instanceof TlsFailed, str_contains($message, 'h2, spdy/3'), str_contains($message, 'http/1.1'), $closed];
    }, timeout: 2));

    expect($seen)->toBe([false, true, true, true, true]);
})->with(Backends::runners());

it('falls back to the default certificate for a ClientHello it cannot use', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key), ['b.test' => new Certificate($b->chain, $b->key)]);
        $seen = [];

        foreach (['not a handshake record' => "GET / HTTP/1.1\r\nHost: b.test\r\n\r\n", 'nothing before the end' => ''] as $case => $bytes) {
            $listener = Tcp::listen('127.0.0.1', 0);
            $raw = Tls::dial((int) $listener->port);
            fwrite($raw, $bytes);

            if ($bytes === '') {
                fclose($raw);
            }

            $server = $listener->accept(timeout: 1);
            $listener->close();

            try {
                $server?->secure($tls, timeout: 1);
                $seen[$case] = 'secured';
            } catch (TlsFailed $failed) {
                $seen[$case] = $failed::class;
            }
        }

        $protocols = implode(',', array_map(static fn(int $i): string => str_pad((string) $i, 250, 'p'), range(1, 70)));
        [$verified, $info] = Tls::against($scope, $tls, ['peer_name' => 'b.test', 'verify_peer_name' => false, 'cafile' => $a->chain, 'alpn_protocols' => $protocols]);
        $seen['padded past one record'] = [$verified, $info instanceof TlsInfo ? $info->version : $info];

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([
        'not a handshake record' => TlsFailed::class,
        'nothing before the end' => TlsFailed::class,
        'padded past one record' => [true, 'TLSv1.3'],
    ]);
})->with(Backends::runners());

it('throws TlsFailed, never ConnectionLost, when a client resets the connection before it sends its hello, and closes', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Certificates::issue(['a.test']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $raw = Tls::dial((int) $listener->port);
        $server = $listener->accept(timeout: 1) ?? throw new RuntimeException('The listener accepted nothing.');
        $listener->close();
        $server->write('never read');
        expect(Sockets::arrived($raw, 'never read'))->toBeTrue();
        fclose($raw);
        $failed = null;

        try {
            $server->secure(new TlsServer(new Certificate($a->chain, $a->key)), timeout: 1);
        } catch (TlsFailed $failed) {
        }

        return [$failed?->peer === $server->remote, str_contains((string) $failed?->getMessage(), 'the client reset the connection before it sent its hello'), Tls::closed($server)];
    });

    expect($seen)->toBe([true, true, true]);
})->with(Backends::runners());

it('throws TlsFailed, never ConnectionLost, when a client resets the connection part-way through its hello, and closes', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Certificates::issue(['a.test']);
        [$listener, $port] = Tls::listen();
        $raw = Tls::dial($port);
        $accepted = Tls::accept($listener);
        expect($accepted)->not->toBeFalse();
        $server = Sockets::adopt($accepted, new StreamOperations(patience: 50_000_000));
        $server->write('never read');
        expect(Sockets::arrived($raw, 'never read'))->toBeTrue();
        fwrite($raw, substr(Hellos::record('a.test', ['h2'], padding: 600), 0, 100));
        fclose($raw);
        $failed = null;

        try {
            $server->secure(new TlsServer(new Certificate($a->chain, $a->key)), timeout: 2);
        } catch (TlsFailed $failed) {
        }

        return [$failed?->peer === $server->remote, Tls::closed($server)];
    });

    expect($seen)->toBe([true, true]);
})->with(Backends::runners());

it('ends a handshake that was waiting when another task closes the connection', function (Closure $run, bool $hello): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($hello): array {
        $a = Certificates::issue(['a.test']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $raw = Tls::dial((int) $listener->port);
        $server = $listener->accept(timeout: 1);
        $listener->close();
        $seen = [];
        $securing = $scope->spawn(static function () use ($server, $a, &$seen): void {
            try {
                $server?->secure(new TlsServer(new Certificate($a->chain, $a->key)), timeout: 2);
            } catch (SocketClosed $closed) {
                $seen[] = $closed::class;
            }
        });

        if ($hello) {
            stream_context_set_options($raw, ['ssl' => ['peer_name' => 'a.test', 'cafile' => $a->chain]]);
            @stream_socket_enable_crypto($raw, true, STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            expect(Io::readable($raw, 1))->toBeTrue();
        }

        $until = hrtime(true) + 1_000_000_000;

        while (Watched::count() === 0 && hrtime(true) < $until) {
            Task::sleep(0.001);
        }

        $seen[] = Watched::count();
        $server?->close();
        $securing->await();
        $seen[] = Watched::count();

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([1, SocketClosed::class, 0]);
})->with(Backends::runners())->with(['while it waits for the ClientHello' => [false], 'while it waits in the handshake proper' => [true]]);

it('keeps to TLS 1.2 with an AEAD suite and to TLS 1.3', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key));
        $ssl = ['peer_name' => 'a.test', 'cafile' => $a->chain];
        $seen = [];

        foreach (['TLS 1.3' => [[], STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT], 'TLS 1.2' => [[], STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT], 'CBC only' => [['ciphers' => 'ECDHE-ECDSA-AES128-SHA'], STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT], 'TLS 1.1' => [[], STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT]] as $case => [$extra, $methods]) {
            [$verified, $info] = Tls::against($scope, $tls, $ssl + $extra, $methods);
            $seen[$case] = $info instanceof TlsInfo ? [$verified, $info->version, preg_match('/GCM|CHACHA20/', $info->cipher) === 1 || $info->version === 'TLSv1.3'] : [$verified, $info instanceof TlsFailed];
        }

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([
        'TLS 1.3' => [true, 'TLSv1.3', true],
        'TLS 1.2' => [true, 'TLSv1.2', true],
        'CBC only' => [false, true],
        'TLS 1.1' => [false, true],
    ]);
})->with(Backends::runners());

it('secures both ends with the runtime\'s own classes', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1) ?? throw new RuntimeException('nothing accepted');
        $listener->close();
        $scope->spawn(static fn() => $server->secure(new TlsServer(new Certificate($a->chain, $a->key), alpn: ['h2', 'http/1.1']), timeout: 1));
        $client->secure(new TlsClient('a.test', ['http/1.1', 'h2'], $a->chain), timeout: 1);
        $client->write('ping');
        $heard = $server->read(timeout: 1);
        $server->write('pong');

        return [[$client->tls?->version, $client->tls?->cipher, $client->tls?->alpn] === [$server->tls?->version, $server->tls?->cipher, $server->tls?->alpn], $server->tls?->alpn, $heard, $client->read(timeout: 1)];
    }, timeout: 2));

    expect($seen)->toBe([true, 'h2', 'ping', 'pong']);
})->with(Backends::runners());

it('gives each of two interleaved server handshakes on one listener the certificate for its own name', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key), ['b.test' => new Certificate($b->chain, $b->key)], ['h2', 'http/1.1']);
        $listener = Tcp::listen('127.0.0.1', 0);
        [$first, $firstRaw] = Tls::behind($listener);
        [$second, $secondRaw] = Tls::behind($listener);
        $listener->close();
        $outcome = static function (Connection $connection) use ($tls): array {
            $connection->secure($tls, timeout: 2);

            return [$connection->tls?->version, $connection->tls?->alpn];
        };
        $firstServing = $scope->spawn(static fn(): array => $outcome($first));
        stream_set_blocking($firstRaw, false);
        stream_context_set_options($firstRaw, ['ssl' => ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => 'http/1.1']]);
        @stream_socket_enable_crypto($firstRaw, true, STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
        expect(Io::readable($firstRaw, 1))->toBeTrue();
        $secondServing = $scope->spawn(static fn(): array => $outcome($second));
        $secondVerified = Tls::connect($secondRaw, ['peer_name' => 'b.test', 'cafile' => $b->chain, 'alpn_protocols' => 'h2']);
        $secondServed = $secondServing->await();
        $firstVerified = Tls::connect($firstRaw, ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => 'http/1.1']);

        return [[$firstVerified, ...$firstServing->await()], [$secondVerified, ...$secondServed]];
    }, timeout: 2));

    expect($seen)->toBe([[true, 'TLSv1.3', 'http/1.1'], [true, 'TLSv1.3', 'h2']]);
})->with(Backends::runners());

it('lets a client-role handshake and a server-role handshake on one listener inherit nothing from each other', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $own = Certificates::issue(['a.test']);
        $far = Certificates::issue(['far.test']);
        $listener = Tcp::listen('127.0.0.1', 0);
        [$clientRole, $farServer] = Tls::behind($listener);
        [$serverRole, $farClient] = Tls::behind($listener);
        $listener->close();
        $farServing = $scope->spawn(static function () use ($farServer, $far, $own): array {
            stream_set_blocking($farServer, false);
            stream_context_set_options($farServer, ['ssl' => ['local_cert' => $far->both, 'verify_peer' => true, 'verify_peer_name' => false, 'cafile' => $own->chain, 'capture_peer_cert' => true]]);
            $warnings = [];
            $until = hrtime(true) + 2_000_000_000;

            do {
                [$served, $caught] = Warnings::collect(static fn(): int|bool => stream_socket_enable_crypto($farServer, true, STREAM_CRYPTO_METHOD_TLS_SERVER));
                array_push($warnings, ...$caught);
            } while ($served === 0 && hrtime(true) < $until && Io::readable($farServer, 1));

            return [$served, isset(stream_context_get_options($farServer)['ssl']['peer_certificate']), str_contains(implode(' ', $warnings), 'Could not get peer certificate')];
        });
        $clientDone = $scope->spawn(static function () use ($clientRole, $far): string {
            $clientRole->secure(new TlsClient('far.test', ['h2'], $far->chain), timeout: 2);

            return (string) $clientRole->tls?->version;
        });
        Task::pass();
        $farClientDone = $scope->spawn(static fn(): bool => Tls::connect($farClient, ['peer_name' => 'a.test', 'cafile' => $own->chain, 'alpn_protocols' => 'h2']));
        $serverRole->secure(new TlsServer(new Certificate($own->chain, $own->key)), timeout: 2);

        return [$clientDone->await(), $farServing->await(), [$serverRole->tls?->version, $serverRole->tls?->alpn], $farClientDone->await()];
    }, timeout: 2));

    expect($seen)->toBe(['TLSv1.3', [false, false, true], ['TLSv1.3', null], true]);
})->with(Backends::runners());

it('refuses to secure as a client a connection whose listener served TLS on another, and leaves it open', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $own = Certificates::issue(['a.test']);
        $listener = Tcp::listen('127.0.0.1', 0);
        [$serverRole, $farClient] = Tls::behind($listener);
        [$clientRole, $farServer] = Tls::behind($listener);
        $listener->close();
        $scope->spawn(static fn() => $serverRole->secure(new TlsServer(new Certificate($own->chain, $own->key)), timeout: 2));
        $seen = [Tls::connect($farClient, ['peer_name' => 'a.test', 'cafile' => $own->chain])];

        try {
            $clientRole->secure(new TlsClient('a.test', caFile: $own->chain), timeout: 1);
            $seen[] = 'secured';
        } catch (InvalidOption $error) {
            $seen[] = [$error->option, str_contains($error->getMessage(), 'local_cert'), str_contains($error->getMessage(), 'listener of its own')];
        }

        $seen[] = Io::readable($farServer, 0.05) ? (string) fread($farServer, 65_536) : 'nothing sent';
        $clientRole->write('plain', timeout: 1);
        $seen[] = Io::readable($farServer, 1) ? fread($farServer, 5) : 'nothing arrived';

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([true, ['tls', true, true], 'nothing sent', 'plain']);
})->with(Backends::runners());

it('negotiates no protocol for a server that names none after a sibling on its listener named some', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $certificate = new Certificate($a->chain, $a->key);
        $listener = Tcp::listen('127.0.0.1', 0);
        [$first, $firstRaw] = Tls::behind($listener);
        [$second, $secondRaw] = Tls::behind($listener);
        $listener->close();
        $seen = [];

        foreach ([[$first, $firstRaw, ['h2']], [$second, $secondRaw, []]] as [$server, $raw, $alpn]) {
            $serving = $scope->spawn(static function () use ($server, $certificate, $alpn): ?string {
                $server->secure(new TlsServer($certificate, alpn: $alpn), timeout: 2);

                return $server->tls?->alpn;
            });
            $verified = Tls::connect($raw, ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => 'h2']);
            $seen[] = [$verified, $serving->await(), stream_get_meta_data($raw)['crypto']['alpn_protocol'] ?? null];
        }

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([[true, 'h2', 'h2'], [true, null, null]]);
})->with(Backends::runners());

it('throws TimedOut naming the handshake from a timeout of 0 without suspending, and closes', function (Closure $run, bool $hello): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($hello): array {
        $a = Certificates::issue(['a.test']);
        [$listener, $port] = Tls::listen();
        $raw = Tls::dial($port);
        $accepted = Tls::accept($listener);
        expect($accepted)->not->toBeFalse();

        if ($hello) {
            stream_context_set_options($raw, ['ssl' => ['peer_name' => 'a.test', 'cafile' => $a->chain]]);
            @stream_socket_enable_crypto($raw, true, STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
            $until = hrtime(true) + 1_000_000_000;

            while (ClientHello::span((string) stream_socket_recvfrom($accepted, ClientHello::LONGEST, STREAM_PEEK)) !== strlen((string) stream_socket_recvfrom($accepted, ClientHello::LONGEST, STREAM_PEEK)) && hrtime(true) < $until) {
                Task::sleep(0.001);
            }
        }

        $server = Sockets::adopt($accepted);

        $runs = 0;
        $done = false;
        $scope->spawn(static function () use (&$runs, &$done): void {
            while (!$done) {
                ++$runs;
                Task::pass();
            }
        });

        try {
            $server->secure(new TlsServer(new Certificate($a->chain, $a->key)), timeout: 0);
            $seen = ['secured'];
        } catch (TimedOut $timedOut) {
            $seen = [$timedOut->operation, $timedOut->seconds];
        }

        $seen[] = $runs;
        $done = true;

        try {
            $server->read(timeout: 0);
        } catch (SocketClosed) {
            $seen[] = 'closed';
        }

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe(['handshake', 0.0, 0, 'closed']);
})->with(Backends::runners())->with(['with nothing sent' => [false], 'with a whole ClientHello waiting' => [true]]);

dataset('unreadable hellos', ['split across two records' => ['split'], 'held past its patience' => ['held']]);

it('closes a connection whose hello it could not read when no protocol was agreed, and keeps one that agreed', function (Closure $run, string $delivery): void {
    $seen = $run(static function () use ($delivery): array {
        $a = Certificates::issue(['a.test']);
        $certificate = new Certificate($a->chain, $a->key);
        $seen = [];

        foreach ([
            'none in common' => [['h2'], 'spdy/3'],
            'one in common' => [['h2'], 'spdy/3,h2'],
            'client offers none' => [['h2'], null],
            'server names none, client offers one' => [[], 'spdy/3'],
            'neither names one' => [[], null],
        ] as $case => [$alpn, $offered]) {
            $seen[$case] = Scope::open(static function (Scope $scope) use ($delivery, $certificate, $a, $alpn, $offered): array {
                [$listener, $port] = Tls::listen();
                $relay = $delivery === 'split' ? Tls::relay($scope, $port, split: true) : Tls::relay($scope, $port, hold: 100, pause: 0.15);
                $raw = Tls::dial((int) $relay->port);
                $accepted = Tls::accept($listener);
                expect($accepted)->not->toBeFalse();
                $server = Sockets::adopt($accepted, new StreamOperations(patience: $delivery === 'split' ? ClientHello::PATIENCE : 50_000_000));
                $serving = $scope->spawn(static function () use ($server, $alpn, $certificate): string {
                    try {
                        $server->secure(new TlsServer($certificate, alpn: $alpn), timeout: 2);

                        return 'agreed ' . var_export($server->tls?->alpn, true);
                    } catch (TlsFailed $failed) {
                        return $failed->getMessage();
                    }
                });
                Tls::connect($raw, ['peer_name' => 'a.test', 'cafile' => $a->chain] + ($offered === null ? [] : ['alpn_protocols' => $offered]));
                $outcome = $serving->await();

                try {
                    $server->read(timeout: 0);
                    $closed = false;
                } catch (SocketClosed) {
                    $closed = true;
                }

                return [str_contains($outcome, "the client's hello could not be read and no protocol was agreed") ? 'refused' : $outcome, $closed];
            }, timeout: 2);
        }

        return $seen;
    });

    expect($seen)->toBe([
        'none in common' => ['refused', true],
        'one in common' => ["agreed 'h2'", false],
        'client offers none' => ['refused', true],
        'server names none, client offers one' => ['agreed NULL', false],
        'neither names one' => ['agreed NULL', false],
    ]);
})->with(Backends::runners())->with('unreadable hellos');

it('quotes the protocols a client offered with every byte outside printable ASCII escaped, at most eight, each cut at 32 bytes', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $offered = ["a\nb", "\x1b[31m", str_repeat('z', 255), 'p4', 'p5', 'p6', 'p7', 'p8', 'p9'];
        [, $failed] = Tls::against($scope, new TlsServer(new Certificate($a->chain, $a->key), alpn: ['h2']), ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => implode(',', $offered)]);
        $message = $failed instanceof TlsFailed ? $failed->getMessage() : '';

        return [
            str_contains($message, 'offered only a\\x0ab, \\x1b[31m, ' . str_repeat('z', 32) . '…, p4, p5, p6, p7, p8 and 1 more and this server'),
            preg_match('/[^\x20-\x7e]/', str_replace('…', '', $message)),
            str_contains($message, str_repeat('z', 33)),
        ];
    }, timeout: 2));

    expect($seen)->toBe([true, 0, false]);
})->with(Backends::runners());

it('reads PHP\'s own line breaks in an OpenSSL failure as spaces', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Certificates::issue(['a.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->key));
        $seen = [];

        foreach (['http request' => "GET / HTTP/1.1\r\nHost: a.test\r\n\r\n", 'unexpected message' => "\x17\x03\x03\x00\x05hello"] as $case => $bytes) {
            $listener = Tcp::listen('127.0.0.1', 0);
            $raw = Tls::dial((int) $listener->port);
            fwrite($raw, $bytes);
            $server = $listener->accept(timeout: 1);
            $listener->close();

            try {
                $server?->secure($tls, timeout: 1);
                $seen[$case] = 'secured';
            } catch (TlsFailed $failed) {
                $message = $failed->getMessage();
                $seen[$case] = [str_contains($message, 'OpenSSL Error messages: error:'), str_contains($message, '\x0a'), str_contains($message, $case)];
            }

            fclose($raw);
        }

        return $seen;
    });

    expect($seen)->toBe(['http request' => [true, false, true], 'unexpected message' => [true, false, true]]);
})->with(Backends::runners());

it('serves certificates whose keys are encrypted, by default and by name', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->encrypted('open-sesame-7f3a'), 'open-sesame-7f3a'), ['b.test' => new Certificate($b->chain, $b->encrypted('another-door-22c4'), 'another-door-22c4')]);
        $seen = [];

        foreach (['a.test' => $a, 'b.test' => $b] as $name => $expected) {
            [$verified, $info] = Tls::against($scope, $tls, ['peer_name' => $name, 'cafile' => $expected->chain]);
            $seen[$name] = [$verified, $info instanceof TlsInfo ? $info->version : $info];
        }

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe(['a.test' => [true, 'TLSv1.3'], 'b.test' => [true, 'TLSv1.3']]);
})->with(Backends::runners());

it('finds a string in the arguments of a trace: alone, in an array, in the dump of a TLS value object and in a previous exception, and not in a Certificate', function (): void {
    $issued = Certificates::issue(['a.test']);
    $throw = static function (mixed $argument, ?Throwable $previous = null): ?RuntimeException {
        try {
            (static function (mixed $argument) use ($previous): never {
                throw new RuntimeException('thrown', 0, $previous);
            })($argument);
        } catch (RuntimeException $thrown) {
            return $thrown;
        }
    };
    [$alone, $nested, $dumped, $chained, $wrapped] = Traces::kept(static fn(): array => [
        $throw('a needle here'),
        $throw(['a' => ['b' => ['a needle here']]]),
        $throw(new TlsClient('a.test', caFile: $issued->chain)),
        $throw(1, $throw('a needle here')),
        $throw(new TlsServer(new Certificate($issued->chain, $issued->encrypted('a needle here'), 'a needle here'))),
    ]);

    expect(Traces::showing($alone, 'needle'))->not->toBe([])
        ->and(Traces::showing($nested, 'needle'))->not->toBe([])
        ->and(Traces::showing($dumped, $issued->chain))->not->toBe([])
        ->and(Traces::showing($chained, 'needle'))->not->toBe([])
        ->and(Traces::showing($wrapped, $issued->chain))->not->toBe([])
        ->and(Traces::showing($wrapped, 'needle'))->toBe([])
        ->and(Traces::arguments($alone))->toBeGreaterThan(0);
});

it('keeps the passphrases of its certificates out of the arguments in the trace of every exception a handshake can end in', function (Closure $run, Closure $way, string $expected): void {
    $seen = Traces::kept(static fn(): mixed => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($way): array {
        $a = Certificates::issue(['a.test']);
        $b = Certificates::issue(['b.test']);
        $tls = new TlsServer(new Certificate($a->chain, $a->encrypted('open-sesame-7f3a'), 'open-sesame-7f3a'), ['b.test' => new Certificate($b->chain, $b->encrypted('another-door-22c4'), 'another-door-22c4')], ['h2']);
        $thrown = $way($scope, $tls, $a);

        return [$thrown instanceof Throwable ? $thrown::class : null, Traces::arguments($thrown) > 0, Traces::showing($thrown, 'open-sesame-7f3a'), Traces::showing($thrown, 'another-door-22c4')];
    }, timeout: 5)));

    expect($seen)->toBe([$expected, true, [], []]);
})->with(Backends::runners())->with([
    'refused before the handshake, for a client that shares no protocol' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static fn(mixed $raw): bool => Tls::connect($raw, ['peer_name' => 'a.test', 'cafile' => $a->chain, 'alpn_protocols' => 'http/1.1'])), TlsFailed::class],
    'failed in the handshake, by a client that does not trust the certificate' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static fn(mixed $raw): bool => Tls::connect($raw, ['peer_name' => 'b.test', 'cafile' => $a->chain, 'alpn_protocols' => 'h2'])), TlsFailed::class],
    'timed out while it waited for the ClientHello' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 0.05, static fn(): null => null), TimedOut::class],
    'timed out in the handshake proper' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 0.1, static function (mixed $raw) use ($a): void {
        Tls::hello($raw, 'a.test', $a->chain);
    }), TimedOut::class],
    'cancelled while it waited for the ClientHello' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static function (mixed $raw, Connection $server, Task $securing): void {
        Tls::parked();
        $securing->cancel();
    }), Cancelled::class],
    'cancelled in the handshake proper' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static function (mixed $raw, Connection $server, Task $securing) use ($a): void {
        Tls::hello($raw, 'a.test', $a->chain);
        Io::readable($raw, 1);
        Tls::parked();
        $securing->cancel();
    }), Cancelled::class],
    'closed by another task while it waited for the ClientHello' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static function (mixed $raw, Connection $server): void {
        Tls::parked();
        $server->close();
    }), SocketClosed::class],
    'closed by another task in the handshake proper' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static function (mixed $raw, Connection $server) use ($a): void {
        Tls::hello($raw, 'a.test', $a->chain);
        Io::readable($raw, 1);
        Tls::parked();
        $server->close();
    }), SocketClosed::class],
    'reset by its peer in the handshake proper' => [static fn(Scope $scope, TlsServer $tls, Certificates $a): ?Throwable => Tls::failing($scope, $tls, 2, static function (mixed $raw) use ($a): void {
        Tls::hello($raw, 'a.test', $a->chain);
        Io::readable($raw, 1);
        fclose($raw);
    }), TlsFailed::class],
    'refused as a client for a setting it inherits from a sibling that was secured as a server' => [static function (Scope $scope, TlsServer $tls, Certificates $a): ?Throwable {
        $listener = Tcp::listen('127.0.0.1', 0);
        $dialing = $scope->spawn(static function () use ($listener, $a): void {
            Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1)->secure(new TlsClient('a.test', ['h2'], $a->chain), timeout: 2);
        });
        $listener->accept(timeout: 1)?->secure($tls, timeout: 2);
        $dialing->await();
        $raw = Tls::dial((int) $listener->port);
        $second = $listener->accept(timeout: 1);
        $listener->close();

        try {
            $second?->secure(new TlsClient('a.test', caFile: $a->chain), timeout: 1);
        } catch (Throwable $thrown) {
            return $thrown;
        } finally {
            fclose($raw);
        }

        return null;
    }, InvalidOption::class],
]);
