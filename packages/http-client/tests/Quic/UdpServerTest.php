<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Tests\Support\Quic\ClientSocket;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tls;

it('never starts on a port that another open UDP socket holds', function (): void {
    $result = Tasks::run(static function (): array {
        $held = [];

        for ($i = 0; $i < 300; ++$i) {
            [$socket] = Quietly::run(static fn() => stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND));

            if (!\is_resource($socket)) {
                $held = \array_slice($held, 16, null, true);

                break;
            }

            $name = (string) stream_socket_get_name($socket, false);
            $held[(int) substr($name, (int) strrpos($name, ':') + 1)] = $socket;
        }

        $server = UdpServer::testServer();
        $shared = [];

        for ($i = 0; $i < 500; ++$i) {
            $udp = UdpServer::start($server);

            if (isset($held[$udp->port])) {
                $shared[] = $udp->port;
            }

            $udp->stop();
        }

        return [$held !== [], $shared];
    });

    expect($result)->toBe([true, []]);
})->skip(PHP_OS_FAMILY !== 'Linux', 'only Linux gives a port-0 bind a port that another socket bound with SO_REUSEADDR holds');

it('reports a refusal when an earlier ICMP error is already waiting on the socket', function (): void {
    $refused = Tasks::run(static function (): bool {
        $udp = UdpServer::start(stallHandshake: true);
        $connection = $udp->connect(static fn(string $address, int $port, Tls $tls, array $alpn): PhpQuicConnection => PhpQuicConnection::connect($address, $address, $port, $tls, $alpn));
        Driver::until($connection, $connection->answered(...), Deadline::in(5));
        $udp->stop();
        $socket = ClientSocket::of($connection);
        Quietly::run(static fn(): int|false => stream_socket_sendto($socket, "\x00"));
        usleep(50_000);

        return UdpServer::refuse($connection);
    });

    expect($refused)->toBeTrue();
});
