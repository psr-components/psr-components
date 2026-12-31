<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;

it('completes a handshake over ChaCha20 only and exchanges data', function (): void {
    $payload = Pump::bytes(5, 20_000);
    [$received, $suites, $closed] = Tasks::run(static function () use ($payload): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(CipherSuite::ChaCha20Poly1305Sha256, ipAddress: true)));
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(suites: [CipherSuite::ChaCha20Poly1305Sha256]));
        $received = Pump::echo($connection, $payload);
        $connection->close(0);

        return [$received, $udp->server->tls->offeredSuites, $connection->closed()];
    });

    expect($received === $payload)->toBeTrue()
        ->and($suites)->toBe([0x1303])
        ->and($closed)->toBeTrue();
});

it('initiates exactly one key update, after the given number of packets', function (): void {
    $payload = Pump::bytes(6, 160 * 1024);
    [$received, $phases, $closed] = Tasks::run(static function () use ($payload): array {
        $udp = UdpServer::start();
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(keyUpdateAfter: 50));
        $received = Pump::echo($connection, $payload);
        $connection->close(0);

        return [$received, $udp->server->keys()->received, $connection->closed()];
    });

    expect($received === $payload)->toBeTrue()
        ->and($closed)->toBeTrue()
        ->and($phases[0])->toBeFalse()
        ->and(count(array_filter(array_keys($phases), static fn(int $i): bool => $i > 0 && $phases[$i] !== $phases[$i - 1])))->toBe(1);
});

it('closes with AEAD_LIMIT_REACHED at the integrity limit it is given', function (): void {
    [$failure, $close] = Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(integrityLimit: 2));
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });

        for ($forged = 0; $forged < 3; ++$forged) {
            $packet = $udp->server->seal([new Ping()]);
            $udp->deliver(substr_replace($packet, $packet[-1] ^ "\x01", -1, 1));
        }

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close instanceof ConnectionClose, 2.0);

        return [$failure, $udp->server->close?->code];
    });

    expect($failure?->getMessage())->toContain('AEAD_LIMIT_REACHED (0xf)')
        ->and($close)->toBe(0x0f);
});

it('logs the secrets Wireshark needs for a connection', function (): void {
    [$lines, $random, $closed] = Tasks::run(static function (): array {
        $lines = [];
        $udp = UdpServer::start();
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], interop: new Interop(keyLog: static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $connection->close(0);

        return [$lines, $udp->server->tls->clientRandom, $connection->closed()];
    });

    expect($lines)->toHaveCount(4)
        ->and($closed)->toBeTrue()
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
