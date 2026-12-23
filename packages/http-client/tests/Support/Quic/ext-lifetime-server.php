<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$servers = [
    'trusted' => static fn(): TestServer => UdpServer::testServer(),
    'no-alpn' => static fn(): TestServer => new TestServer(new Tls13Server(ipAddress: true, alpn: null)),
    'pushing' => static fn(): TestServer => UdpServer::testServer(),
    'closing' => static fn(): TestServer => UdpServer::testServer(),
    'resetting' => static fn(): TestServer => UdpServer::testServer(),
    'idle' => static fn(): TestServer => UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['maxIdleTimeout' => 200])),
    'window' => static fn(): TestServer => UdpServer::testServer(),
    'limit' => static fn(): TestServer => UdpServer::testServer(),
    'versions' => static fn(): TestServer => new TestServer(versions: [0x0a0a0a0a, 0xff00001d]),
    'h2' => static fn(): TestServer => new TestServer(new Tls13Server(ipAddress: true, alpn: 'h2')),
];
$pushed = new WeakMap();
$once = static function (Closure $then) use ($pushed): Closure {
    return static function (TestServer $server, int $now) use ($pushed, $then): ?int {
        if ($server->handshakeDoneAcked && !isset($pushed[$server])) {
            $pushed[$server] = true;
            $server->openUnidirectional('buffered before the failure', $now, false);
            $then($server, $now);
        }

        return null;
    };
};
$hooks = [
    'pushing' => static function (TestServer $server, int $now) use ($pushed): ?int {
        if ($server->complete && !isset($pushed[$server])) {
            $pushed[$server] = true;
            $server->openUnidirectional('pushed by the server', $now);
        }

        return null;
    },
    'closing' => $once(static fn(TestServer $server, int $now) => $server->shutdown(new ConnectionClose(true, 0x100, 0, 'closing with data buffered'), $now)),
    'resetting' => $once(static fn(TestServer $server) => $server->forget()),
    'idle' => $once(static fn() => null),
    'window' => $once(static fn(TestServer $server, int $now) => $server->send('Application', new Stream(7, 1_048_576, 'x', false), $now)),
    'limit' => $once(static fn(TestServer $server, int $now) => $server->send('Application', new Stream(67, 0, 'x', false), $now)),
];

$closing = static function () use ($once): UdpServer {
    $udp = null;
    $udp = UdpServer::start(UdpServer::testServer(), $once(static function () use (&$udp): void {
        Loop::running()->spawn(static function () use (&$udp): void {
            Loop::running()->sleep(0.01);
            $udp?->stop();
        });
    }));

    return $udp;
};

$taken = [];
$distinct = static function (Closure $start) use (&$taken): int {
    while (\in_array(($udp = $start())->port, $taken, true)) {
        $udp->stop();
    }

    return $taken[] = $udp->port;
};

new Loop()->run(static function () use ($servers, $hooks, $closing, $distinct): void {
    $ports = [];

    foreach ($servers as $name => $accept) {
        $ports[$name] = $distinct(static fn(): UdpServer => UdpServer::start($accept(), $hooks[$name] ?? null, $accept));
    }

    $ports['unreachable'] = array_map(static fn(): int => $distinct($closing), range(1, 4));

    fwrite(STDOUT, json_encode($ports, JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
    stream_set_blocking(STDIN, false);
    $deadline = Deadline::in(120);

    while (!$deadline->passed()) {
        try {
            Loop::running()->readable(STDIN, Deadline::in(1));
        } catch (Failure) {
        }

        if (fread(STDIN, 1) === '' && feof(STDIN)) {
            break;
        }
    }

    exit(0);
});
