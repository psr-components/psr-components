<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;

function interopEcho(QuicConnection $connection, string $payload): string
{
    Driver::until($connection, $connection->established(...), Deadline::in(5));
    $id = (int) $connection->openBidirectional();
    $connection->write($id, $payload, true);
    $received = '';
    Driver::until($connection, static function () use ($connection, $id, &$received): bool {
        $received .= $connection->read($id);

        return $connection->finished($id);
    }, Deadline::in(10));

    return $received;
}

it('completes a handshake over ChaCha20 only and exchanges data', function (): void {
    $payload = Pump::bytes(5, 20_000);
    [$received, $suites] = new Loop()->run(static function () use ($payload): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(CipherSuite::ChaCha20Poly1305Sha256, ipAddress: true)));
        $connection = PhpQuicConnection::connect(UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(suites: [CipherSuite::ChaCha20Poly1305Sha256]));
        $received = interopEcho($connection, $payload);

        return [$received, $udp->server->tls->offeredSuites];
    });

    expect($received === $payload)->toBeTrue()
        ->and($suites)->toBe([0x1303]);
});

it('initiates exactly one key update, after the given number of packets', function (): void {
    $payload = Pump::bytes(6, 160 * 1024);
    [$received, $phases] = new Loop()->run(static function () use ($payload): array {
        $udp = UdpServer::start();
        $connection = PhpQuicConnection::connect(UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(keyUpdateAfter: 50));
        $received = interopEcho($connection, $payload);

        return [$received, $udp->server->keys()->received];
    });

    expect($received === $payload)->toBeTrue()
        ->and($phases[0])->toBeFalse()
        ->and(count(array_filter(array_keys($phases), static fn(int $i): bool => $i > 0 && $phases[$i] !== $phases[$i - 1])))->toBe(1);
});

it('logs the secrets Wireshark needs for a connection', function (): void {
    [$lines, $random] = new Loop()->run(static function (): array {
        $lines = [];
        $udp = UdpServer::start();
        $connection = PhpQuicConnection::connect(UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(keyLog: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        return [$lines, $udp->server->tls->clientRandom];
    });

    expect($lines)->toHaveCount(4)
        ->and(array_map(static fn(string $line): string => explode(' ', $line)[0], $lines))->toBe(['CLIENT_HANDSHAKE_TRAFFIC_SECRET', 'SERVER_HANDSHAKE_TRAFFIC_SECRET', 'CLIENT_TRAFFIC_SECRET_0', 'SERVER_TRAFFIC_SECRET_0'])
        ->and(array_map(static fn(string $line): string => explode(' ', $line)[1], $lines))->each->toBe(bin2hex($random))
        ->and($lines)->each->toMatch('/^[A-Z_0-9]+ [0-9a-f]{64} [0-9a-f]{64}\n$/');
});

it('is never constructed outside the QUIC layer and the interop harness', function (): void {
    $allowed = ['Internal/Quic/Php/Interop.php', 'Internal/Quic/Php/PhpQuicConnection.php'];
    $root = realpath(__DIR__ . '/../../src');
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = substr((string) $file->getPathname(), \strlen((string) $root) + 1);

        if ($file->getExtension() === 'php' && !\in_array($relative, $allowed, true) && preg_match('/\bInterop\b/', (string) file_get_contents($file->getPathname())) === 1) {
            $offenders[] = $relative;
        }
    }

    expect($offenders)->toBe([]);
});
