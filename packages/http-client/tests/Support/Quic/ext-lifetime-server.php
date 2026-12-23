<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$servers = [
    'trusted' => static fn(): TestServer => UdpServer::testServer(),
    'no-alpn' => static fn(): TestServer => new TestServer(new Tls13Server(ipAddress: true, alpn: null)),
    'pushing' => static fn(): TestServer => UdpServer::testServer(),
];
$pushed = new WeakMap();
$hooks = [
    'pushing' => static function (TestServer $server, int $now) use ($pushed): ?int {
        if ($server->complete && !isset($pushed[$server])) {
            $pushed[$server] = true;
            $server->openUnidirectional('pushed by the server', $now);
        }

        return null;
    },
];

new Loop()->run(static function () use ($servers, $hooks): void {
    $ports = [];

    foreach ($servers as $name => $accept) {
        $ports[$name] = UdpServer::start($accept(), $hooks[$name] ?? null, $accept)->port;
    }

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
