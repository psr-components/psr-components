<?php

declare(strict_types=1);

use Override;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\Tests\Support\Quic\Containers;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;

beforeEach(function (): void {
    if (getenv('QUIC_INTEROP') !== '1') {
        $this->markTestSkipped('QUIC_INTEROP is not set to 1. Set QUIC_INTEROP=1 with Docker running to run the QUIC interop tests against aioquic, Caddy, nginx and quiche.');
    }

    if (!Containers::available()) {
        $this->markTestSkipped('Docker is not available. Install and start Docker, and set QUIC_INTEROP=1, to run the QUIC interop tests against aioquic, Caddy, nginx and quiche.');
    }
});

afterEach(fn() => Containers::stopAll());

it('completes a handshake with aioquic, verifying its certificate, and agrees on hq-interop', function (): void {
    $server = Containers::aioquic([]);
    $result = new Loop()->run(static function () use ($server): array {
        $connection = $server->connect(['hq-interop']);
        Driver::until($connection, $connection->established(...), Deadline::in(10));
        $result = [$connection->established(), $connection->alpn()];
        $connection->close(0);

        return $result;
    });

    expect($result)->toBe([true, 'hq-interop']);
})->group('interop-quic');

it('fetches a 9 MiB file from aioquic over hq-interop, past the stream and connection credit thresholds, then 10 files at once on the same connection', function (): void {
    $large = Pump::bytes(15, 9 * 1_048_576);
    $small = array_map(static fn(int $i): string => Pump::bytes(100 + $i, 50_000 + $i), range(0, 9));
    $files = ['large.bin' => $large];

    foreach ($small as $i => $content) {
        $files['file-' . $i . '.bin'] = $content;
    }

    $server = Containers::aioquic($files);
    [$first, $concurrent, $streams] = new Loop()->run(static function () use ($server): array {
        $connection = $server->connect(['hq-interop']);
        Driver::until($connection, $connection->established(...), Deadline::in(10));
        $fetch = static function (array $paths) use ($connection): array {
            $bodies = [];

            foreach ($paths as $path) {
                $id = $connection->openBidirectional() ?? throw new RuntimeException('aioquic allowed no further bidirectional stream.');
                $request = 'GET ' . $path . "\r\n";

                if ($connection->write($id, $request, true) !== \strlen($request)) {
                    throw new RuntimeException('The request for ' . $path . ' did not fit the stream window.');
                }

                $bodies[$id] = '';
            }

            Driver::until($connection, static function () use ($connection, &$bodies): bool {
                $finished = true;

                foreach (array_keys($bodies) as $id) {
                    $bodies[$id] .= $connection->read($id);
                    $finished = $finished && $connection->finished($id);
                }

                return $finished;
            }, Deadline::in(30));

            return $bodies;
        };
        $first = $fetch(['/large.bin']);
        $concurrent = $fetch(array_map(static fn(int $i): string => '/file-' . $i . '.bin', range(0, 9)));
        $connection->close(0);

        return [array_values($first), array_values($concurrent), [...array_keys($first), ...array_keys($concurrent)]];
    });

    expect(\count($first))->toBe(1)
        ->and($first[0] === $large)->toBeTrue()
        ->and(\count($concurrent))->toBe(10)
        ->and(array_map(static fn(int $i): bool => $concurrent[$i] === $small[$i], range(0, 9)))->toBe(array_fill(0, 10, true))
        ->and($streams)->toBe(range(0, 40, 4));
})->group('interop-quic');

it('completes a handshake with Caddy, verifying its certificate, and agrees on h3', function (): void {
    $server = Containers::caddy();
    $result = new Loop()->run(static function () use ($server): array {
        $connection = $server->connect(['h3']);
        Driver::until($connection, $connection->established(...), Deadline::in(10));
        $result = [$connection->established(), $connection->alpn()];
        $connection->close(0x100);

        return $result;
    });

    expect($result)->toBe([true, 'h3']);
})->group('interop-quic');

it('exchanges HTTP/3 control streams with Caddy, closes with H3_NO_ERROR and hears nothing more', function (): void {
    $server = Containers::caddy();
    $udp = null;
    $kept = static function (string $host, int $port) use (&$udp): Datagrams {
        $udp = UdpDatagrams::open($host, $port);

        return new class ($udp) implements Datagrams {
            public function __construct(private readonly Datagrams $inner) {}

            #[Override]
            public function socket()
            {
                return $this->inner->socket();
            }

            #[Override]
            public function send(string $datagram): void
            {
                $this->inner->send($datagram);
            }

            #[Override]
            public function receive(): ?string
            {
                return $this->inner->receive();
            }

            #[Override]
            public function close(): void {}
        };
    };
    [$control, $settings, $closed, $quiet] = new Loop()->run(static function () use ($server, $kept, &$udp): array {
        $connection = $server->connect(['h3'], $kept);
        Driver::until($connection, $connection->established(...), Deadline::in(10));
        $control = $connection->openUnidirectional() ?? throw new RuntimeException('Caddy allowed no unidirectional stream.');
        $connection->write($control, "\x00\x04\x00");
        $streams = [];
        Driver::until($connection, static function () use ($connection, &$streams): bool {
            foreach ($connection->incoming() as $id) {
                $streams[$id] = '';
            }

            foreach (array_keys($streams) as $id) {
                $streams[$id] .= $connection->read($id);
            }

            return array_any($streams, static fn(string $bytes): bool => \strlen($bytes) >= 2);
        }, Deadline::in(10));
        $connection->close(0x100);
        $closed = $connection->closed();
        $settings = array_find_key($streams, static fn(string $bytes): bool => \strlen($bytes) >= 2);

        $quiet = Containers::quiet($connection->socket(), 1.0);
        $udp?->close();

        return [$control, [$settings, substr($streams[$settings] ?? '', 0, 2)], $closed, $quiet];
    });

    expect($control)->toBe(2)
        ->and($settings)->toBe([3, "\x00\x04"])
        ->and($closed)->toBeTrue()
        ->and($quiet)->toBeTrue();
})->group('interop-quic');
