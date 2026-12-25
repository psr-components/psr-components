<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\ConnectionIds;
use PsrComponents\Http\Client\Internal\Quic\Php\Core;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewToken;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\NewReno;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketSpace;
use PsrComponents\Http\Client\Internal\Quic\Php\Space;
use PsrComponents\Http\Client\Internal\Quic\Php\Transfer;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;

it('echoes a 1 MiB body on one bidirectional stream byte for byte', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);

    expect($client->openBidirectional())->toBeNull()
        ->and($link->run(static fn(): bool => $client->established(), 1_000 * Link::MS))->toBeTrue();

    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes(1, 1 << 20));

    expect($pump->id)->toBe(0)
        ->and($link->run($pump->step(...), 30_000 * Link::MS))->toBeTrue()
        ->and(strlen($pump->received))->toBe(1 << 20)
        ->and($pump->received === $pump->payload)->toBeTrue()
        ->and($server->streams()->data[0] === $pump->payload)->toBeTrue()
        ->and($server->streams()->received(StreamsBlocked::class))->toBe([])
        ->and($client->failure())->toBeNull();

    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect($client->read(0))->toBe('')
        ->and($client->finished(0))->toBeTrue()
        ->and($client->writable(0))->toBe(0)
        ->and($client->write(0, 'more', false))->toBe(0)
        ->and($client->resetReceived(0))->toBeNull()
        ->and($client->stopReceived(0))->toBeNull();
});

it('echoes 20 concurrent bidirectional streams', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $pumps = [];

    for ($index = 0; $index < 20; ++$index) {
        $pumps[] = new Pump($client, (int) $client->openBidirectional(), Pump::bytes($index + 10, 30_000 + $index * 1_000), 4_096);
    }

    expect($link->run(Pump::all($pumps), 30_000 * Link::MS))->toBeTrue()
        ->and(array_map(static fn(Pump $pump): int => $pump->id, $pumps))->toBe(range(0, 76, 4));

    foreach ($pumps as $pump) {
        expect($pump->received === $pump->payload)->toBeTrue()
            ->and($server->streams()->data[$pump->id] === $pump->payload)->toBeTrue();
    }
});

it('surfaces a server unidirectional stream through incoming()', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $id = $server->openUnidirectional('a server push', $link->now);
    $incoming = [];
    $received = '';

    expect($link->run(static function () use ($client, &$incoming, &$received): bool {
        array_push($incoming, ...$client->incoming());

        foreach ($incoming as $stream) {
            $received .= $client->read($stream);
        }

        return $incoming !== [] && $client->finished($incoming[0]);
    }, 1_000 * Link::MS))->toBeTrue()
        ->and($id)->toBe(3)
        ->and($incoming)->toBe([3])
        ->and($received)->toBe('a server push')
        ->and($client->incoming())->toBe([]);
});

it('reads a server stream whose last short packet never shares a datagram behind a full 1-RTT packet', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $payload = Pump::bytes(7, 1_100);
    $id = $server->openUnidirectional($payload, $link->now);
    $read = '';

    expect($link->run(static function () use ($client, $id, &$read): bool {
        $read .= $client->read($id);

        return $client->finished($id);
    }, $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($read === $payload)->toBeTrue()
        ->and(array_filter($server->datagramTypes, static fn(array $types): bool => in_array('Application', array_slice($types, 0, -1), true)))->toBe([]);
});

it('leaves a server stream it has not seen closed until the server opens it', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);

    expect($client->read(7))->toBe('')
        ->and($client->finished(7))->toBeFalse()
        ->and($client->resetReceived(7))->toBeNull()
        ->and($client->stopReceived(7))->toBeNull()
        ->and($client->read(4 * 16 + 3))->toBe('')
        ->and($client->incoming())->toBe([]);

    $ids = [$server->openUnidirectional('three', $link->now), $server->openUnidirectional('seven', $link->now)];
    $incoming = [];
    $received = [];

    expect($link->run(static function () use ($client, &$incoming, &$received): bool {
        array_push($incoming, ...$client->incoming());

        foreach ($incoming as $id) {
            $received[$id] = ($received[$id] ?? '') . $client->read($id);
        }

        return \count($incoming) === 2 && $client->finished(3) && $client->finished(7);
    }, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($ids)->toBe([3, 7])
        ->and($incoming)->toBe([3, 7])
        ->and($received)->toBe([3 => 'three', 7 => 'seven'])
        ->and($server->streams()->received(MaxStreams::class))->toBe([]);
});

it('elicits acknowledgements for its ACK-only packets so Recovery stays bounded during a long download', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $payload = Pump::bytes(3, 1 << 20);
    $id = $server->openUnidirectional(substr($payload, 0, 4_096), $link->now, false);
    $sent = 4_096;
    $read = '';

    expect($link->run(static function () use ($client, $server, $link, $id, $payload, &$sent, &$read): bool {
        $read .= $client->read($id);

        if (strlen($read) === $sent && $sent < strlen($payload)) {
            $server->write($id, substr($payload, $sent, 4_096), $sent + 4_096 === strlen($payload), $link->now);
            $sent += 4_096;
        }

        return $client->finished($id);
    }, $link->now + 60_000 * Link::MS))->toBeTrue();

    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect($read === $payload)->toBeTrue()
        ->and(count($link->sent['up']))->toBeGreaterThan(200)
        ->and($client->tracked())->toBeLessThanOrEqual(64);
});

it('transfers 1 MiB intact under loss, reordering and duplication', function (int $seed): void {
    $client = TestServer::core();
    $server = new TestServer();
    $impairments = ['loss' => 0.1, 'reorder' => 0.05, 'duplicate' => 0.02];
    $link = new Link($client, $server, $seed, 10 * Link::MS, $impairments, $impairments);

    expect($link->run(static fn(): bool => $client->established(), 10_000 * Link::MS))->toBeTrue();

    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes($seed, 1 << 20));

    expect($link->run($pump->step(...), 300_000 * Link::MS))->toBeTrue()
        ->and($pump->received === $pump->payload)->toBeTrue()
        ->and($server->streams()->data[0] === $pump->payload)->toBeTrue()
        ->and($link->lost['up'])->toBeGreaterThan(0)
        ->and($link->lost['down'])->toBeGreaterThan(0)
        ->and($client->losses())->toBeGreaterThan(0)
        ->and($client->failure())->toBeNull();
})->with([1, 2, 3]);

it('never lets the server send past the window while the application reads nothing, then resumes', function (TransportParameters $local, int $length): void {
    $client = TestServer::core(local: $local);
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $payload = Pump::bytes(5, $length);
    $id = $server->openUnidirectional($payload, $link->now);
    $window = min($local->initialMaxStreamDataUni, $local->initialMaxData);
    $link->run(static fn(): bool => false, $link->now + 2_000 * Link::MS);

    expect($server->streams()->sentTo[$id])->toBe($window)
        ->and($server->streams()->received(MaxStreamData::class))->toBe([])
        ->and($server->streams()->received(MaxData::class))->toBe([]);

    $read = '';
    $excess = [];

    expect($link->run(static function () use ($client, $server, $id, $local, &$read, &$excess): bool {
        $read .= $client->read($id);

        foreach ($server->streams()->controls as $frame) {
            if (($frame instanceof MaxStreamData && $frame->maximum > strlen($read) + $local->initialMaxStreamDataUni) || ($frame instanceof MaxData && $frame->maximum > strlen($read) + $local->initialMaxData)) {
                $excess[] = $frame;
            }
        }

        return $client->finished($id);
    }, $link->now + 60_000 * Link::MS))->toBeTrue()
        ->and($read === $payload)->toBeTrue()
        ->and($excess)->toBe([])
        ->and($server->streams()->received($local->initialMaxData < $local->initialMaxStreamDataUni ? MaxData::class : MaxStreamData::class))->not->toBe([]);
})->with([
    'the stream window' => [TransportParameters::client(TestServer::CLIENT_SCID), 3 << 20],
    'the connection window' => [TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxData' => 262_144]), 1 << 20],
]);

it('closes with FLOW_CONTROL_ERROR when the server sends past the window', function (TransportParameters $local, Stream $frame): void {
    $client = TestServer::core(local: $local);
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $server->send('Application', $frame, $link->now);

    expect($link->run(static fn(): bool => $server->close !== null, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(TransportError::FlowControlError->value)
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and(static fn(): string => $client->read(3))->toThrow(Failure::class);
})->with([
    'the stream window' => [TransportParameters::client(TestServer::CLIENT_SCID), new Stream(3, 1_048_576, 'x', false)],
    'the connection window' => [TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxData' => 1_000]), new Stream(3, 0, str_repeat('x', 1_001), false)],
]);

it('surfaces a RESET_STREAM from the server through resetReceived()', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $id = $server->openUnidirectional('partial', $link->now, false);
    $link->run(static fn(): bool => in_array($id, $client->incoming(), true), $link->now + 1_000 * Link::MS);
    $server->resetStream($id, 0x10c, $link->now);

    expect($link->run(static fn(): bool => $client->resetReceived($id) !== null, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($client->resetReceived($id))->toBe(0x10c)
        ->and($client->finished($id))->toBeTrue()
        ->and($client->read($id))->toBe('');
});

it('surfaces a STOP_SENDING from the server through stopReceived() and resets the stream with its code', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, 'hello', false);
    $link->run(static fn(): bool => ($server->streams()->data[$id] ?? '') === 'hello', $link->now + 1_000 * Link::MS);
    $server->stopStream($id, 0x10b, $link->now);

    expect($link->run(static fn(): bool => $server->streams()->received(ResetStream::class) !== [], $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($client->stopReceived($id))->toBe(0x10b)
        ->and($server->streams()->received(ResetStream::class))->toEqual([new ResetStream($id, 0x10b, 5)])
        ->and($client->writable($id))->toBe(0)
        ->and($client->write($id, 'more', false))->toBe(0);
});

it('delivers our RESET_STREAM and STOP_SENDING to the server', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $reset = (int) $client->openBidirectional();
    $stopped = (int) $client->openBidirectional();
    $client->write($reset, 'abc', false);
    $client->write($stopped, 'echo me', false);
    $link->run(static fn(): bool => ($server->streams()->data[$stopped] ?? '') === 'echo me', $link->now + 1_000 * Link::MS);
    $client->reset($reset, 0x101);
    $client->stop($stopped, 0x102);

    expect($link->run(static fn(): bool => $server->streams()->received(ResetStream::class) !== [] && $server->streams()->received(StopSending::class) !== [], $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($server->streams()->received(ResetStream::class))->toEqual([new ResetStream($reset, 0x101, 3)])
        ->and($server->streams()->received(StopSending::class))->toEqual([new StopSending($stopped, 0x102)]);
});

it('acknowledges every ack-eliciting packet within 25 ms of receiving it', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes(9, 1 << 19));
    $link->run($pump->step(...), 30_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect(array_keys($server->ackLatency))->toEqualCanonicalizing(array_keys($server->sentAt))
        ->and(max($server->ackLatency))->toBeLessThanOrEqual(20 * Link::MS + 25 * Link::MS);
});

it('delays the ACK of a lone packet by max_ack_delay and acknowledges two packets at once', function (int $packets, int $latency): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
    $before = array_keys($server->sentAt);

    for ($packet = 0; $packet < $packets; ++$packet) {
        $server->send('Application', new Ping(), $link->now);
    }

    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
    $pings = array_values(array_diff(array_keys($server->sentAt), $before));

    expect($pings)->toHaveCount($packets)
        ->and(array_map(static fn(int $number): int => $server->ackLatency[$number], $pings))->toBe(array_fill(0, $packets, $latency));
})->with([
    'one packet' => [1, 45 * Link::MS],
    'two packets' => [2, 20 * Link::MS],
]);

it('carries the stream data of its oldest unacknowledged packet in a probe, not a PING', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $after = null;
    $server->drop = static function (array $frames) use (&$after): bool {
        if ($after !== null) {
            if (array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding)) {
                $after[] = $frames;
            }

            return false;
        }

        if (!array_any($frames, static fn(object $frame): bool => $frame instanceof Stream)) {
            return false;
        }

        $after = [];

        return true;
    };
    $id = (int) $client->openBidirectional();
    $client->write($id, 'GET /', true);

    expect($link->run(static fn(): bool => ($server->streams()->data[$id] ?? '') === 'GET /', $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($after[0] ?? [])->toContainEqual(new Stream($id, 0, 'GET /', true));
});

it('carries the stream data of its oldest unacknowledged packet in both probes of a pair, so losing the first still delivers it', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $drops = 0;
    $after = [];
    $server->drop = static function (array $frames) use (&$drops, &$after): bool {
        $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding);

        if ($drops === 2) {
            if ($eliciting) {
                $after[] = $frames;
            }

            return false;
        }

        if ($drops === 0 ? array_any($frames, static fn(object $frame): bool => $frame instanceof Stream) : $eliciting) {
            ++$drops;

            return true;
        }

        return false;
    };
    $id = (int) $client->openBidirectional();
    $client->write($id, 'GET /', true);

    expect($link->run(static fn(): bool => ($server->streams()->data[$id] ?? '') === 'GET /', $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($drops)->toBe(2)
        ->and($after[0] ?? [])->toContainEqual(new Stream($id, 0, 'GET /', true));
});

it('carries the stream data of its oldest unacknowledged packet in both probes while other streams have new data to send', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 200 * Link::MS);
    $now = $link->now;
    $request = (int) $client->openBidirectional();
    $client->write($request, 'GET /', true);
    $client->transmit($now);
    $uploads = [(int) $client->openUnidirectional(), (int) $client->openBidirectional(), (int) $client->openBidirectional()];

    foreach ($uploads as $id) {
        $client->write($id, str_repeat('u', 50_000), false);
    }

    while ($client->transmit($now) !== null) {
    }

    $timeout = (int) $client->timer();
    $client->expire($timeout);
    $probes = [];
    $server->drop = static function (array $frames) use (&$probes): bool {
        $probes[] = $frames;

        return true;
    };
    $server->receive((string) $client->transmit($timeout), $timeout);
    $server->receive((string) $client->transmit($timeout), $timeout);

    expect($probes)->toHaveCount(2)
        ->and($probes[0])->toContainEqual(new Stream($request, 0, 'GET /', true))
        ->and($probes[1])->toContainEqual(new Stream($request, 0, 'GET /', true));
});

it('leaves a stale ACK-only packet out of its next ack-eliciting packet while its acknowledgement of an ack-eliciting packet may have been lost', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 200 * Link::MS);
    $now = $link->now;
    $server->openUnidirectional('push', $now);
    $client->receive((string) $server->transmit($now), $now);
    $lost = $client->transmit($now + 25 * Link::MS);
    $id = (int) $client->openUnidirectional();
    $client->write($id, 'a', false);
    $server->receive((string) $client->transmit($now + 30 * Link::MS), $now + 30 * Link::MS);
    $client->receive((string) $server->transmit($now + 30 * Link::MS), $now + 40 * Link::MS);
    $quiet = $client->transmit($now + 40 * Link::MS);
    $client->write($id, 'b', false);
    $frames = [];
    $server->drop = static function (array $received) use (&$frames): bool {
        $frames = $received;

        return false;
    };
    $server->receive((string) $client->transmit($now + 1_000 * Link::MS), $now + 1_000 * Link::MS);

    expect($lost)->not->toBeNull()
        ->and($quiet)->toBeNull()
        ->and($frames)->toContainEqual(new Stream($id, 1, 'b', false))
        ->and(array_values(array_filter($frames, static fn(object $frame): bool => $frame instanceof Ack)))->toBe([]);
});

it('retransmits a lost frame', function (string $class, Closure $scenario, ?TransportParameters $local = null, ?Closure $parameters = null): void {
    $client = TestServer::core(local: $local);
    $server = new TestServer(parameters: $parameters);
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->drop = TestServer::dropFirst($class);
    $work = $scenario($client, $server, $link);

    expect($link->run(static function () use ($work, $server, $class): bool {
        $work();

        return $server->streams()->received($class) !== [];
    }, $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($link->run(static fn(): bool => $client->losses() > 0, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($server->dropped)->toBe(1)
        ->and($client->failure())->toBeNull();
})->with([
    'MAX_DATA' => [MaxData::class, static function (Core $client, TestServer $server, Link $link): Closure {
        $id = $server->openUnidirectional(str_repeat('d', 200_000), $link->now);

        return static fn(): string => $client->read($id);
    }, TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxData' => 65_536])],
    'MAX_STREAM_DATA' => [MaxStreamData::class, static function (Core $client, TestServer $server, Link $link): Closure {
        $id = $server->openUnidirectional(str_repeat('d', 200_000), $link->now);

        return static fn(): string => $client->read($id);
    }, TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxStreamDataUni' => 65_536])],
    'MAX_STREAMS' => [MaxStreams::class, static function (Core $client, TestServer $server, Link $link): Closure {
        $ids = [$server->openUnidirectional('a', $link->now), $server->openUnidirectional('b', $link->now)];

        return static fn(): array => array_map($client->read(...), $ids);
    }, TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxStreamsUni' => 2])],
    'RESET_STREAM' => [ResetStream::class, static function (Core $client): Closure {
        $id = (int) $client->openBidirectional();
        $client->write($id, 'abc', false);
        $client->reset($id, 7);

        return static fn(): null => null;
    }],
    'STOP_SENDING' => [StopSending::class, static function (Core $client): Closure {
        $id = (int) $client->openBidirectional();
        $client->write($id, 'abc', false);
        $client->stop($id, 7);

        return static fn(): null => null;
    }],
    'STREAM_DATA_BLOCKED' => [StreamDataBlocked::class, static function (Core $client, TestServer $server, Link $link): Closure {
        $server->read(false, $link->now);
        $client->write((int) $client->openBidirectional(), str_repeat('w', 2_000), false);

        return static fn(): null => null;
    }, null, static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamDataBidiRemote' => 1_000])],
    'DATA_BLOCKED' => [DataBlocked::class, static function (Core $client, TestServer $server, Link $link): Closure {
        $server->read(false, $link->now);
        $client->write((int) $client->openBidirectional(), str_repeat('w', 2_000), false);

        return static fn(): null => null;
    }, null, static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxData' => 1_000])],
    'STREAMS_BLOCKED' => [StreamsBlocked::class, static function (Core $client): Closure {
        $client->openBidirectional();
        $client->openBidirectional();

        return static fn(): null => null;
    }, null, static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => 1])],
    'RETIRE_CONNECTION_ID' => [RetireConnectionId::class, static function (Core $client, TestServer $server, Link $link): Closure {
        $server->send('Application', new NewConnectionId(1, 1, 'server02', 'reset token 4567'), $link->now);

        return static fn(): null => null;
    }],
]);

it('resends a lost RESET_STREAM or STOP_SENDING only while the stream still needs it', function (Closure $scenario, bool $resent): void {
    $space = new PacketSpace(Space::Application);
    $transfer = new Transfer(TransportParameters::client(TestServer::CLIENT_SCID), $space, new ConnectionIds(TestServer::CLIENT_DCID, 2));
    $transfer->establish(new TransportParameters(initialMaxData: 1 << 20, initialMaxStreamDataBidiLocal: 1 << 18, initialMaxStreamDataBidiRemote: 1 << 18, initialMaxStreamsBidi: 10));
    $id = (int) $transfer->openBidirectional();
    $transfer->write($id, 'partial', false);
    $frame = $scenario($transfer, $id);

    while ($space->nextControl(1_000) !== null) {
    }

    $transfer->lost($frame);

    expect($space->nextControl(1_000))->toEqual($resent ? $frame : null);
})->with([
    'a RESET_STREAM not yet acknowledged' => [static function (Transfer $transfer, int $id): ResetStream {
        $transfer->reset($id, 0x10c);

        return new ResetStream($id, 0x10c, 7);
    }, true],
    'a RESET_STREAM already acknowledged' => [static function (Transfer $transfer, int $id): ResetStream {
        $transfer->reset($id, 0x10c);
        $transfer->acked(new ResetStream($id, 0x10c, 7));

        return new ResetStream($id, 0x10c, 7);
    }, false],
    'a RESET_STREAM of a released stream' => [static function (Transfer $transfer, int $id): ResetStream {
        $transfer->reset($id, 0x10c);
        $transfer->acked(new ResetStream($id, 0x10c, 7));
        $transfer->frame(new Stream($id, 0, 'reply', true));
        $transfer->read($id);
        $transfer->flow();

        return new ResetStream($id, 0x10c, 7);
    }, false],
    'a STOP_SENDING the stream still needs' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->stop($id, 0x10c);

        return new StopSending($id, 0x10c);
    }, true],
    'a STOP_SENDING after the server reset the stream' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->stop($id, 0x10c);
        $transfer->frame(new ResetStream($id, 0x10d, 3));

        return new StopSending($id, 0x10c);
    }, false],
    'a STOP_SENDING after the server sent all its data' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->stop($id, 0x10c);
        $transfer->frame(new Stream($id, 0, 'reply', true));

        return new StopSending($id, 0x10c);
    }, false],
    'a STOP_SENDING after the server sent its final byte but not every byte below it' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->stop($id, 0x10c);
        $transfer->frame(new Stream($id, 3, 'ly', true));

        return new StopSending($id, 0x10c);
    }, true],
    'a STOP_SENDING already acknowledged' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->stop($id, 0x10c);
        $transfer->acked(new StopSending($id, 0x10c));

        return new StopSending($id, 0x10c);
    }, false],
    'a STOP_SENDING acknowledged after the server sent its final byte but not every byte below it' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->stop($id, 0x10c);
        $transfer->frame(new Stream($id, 3, 'ly', true));
        $transfer->acked(new StopSending($id, 0x10c));

        return new StopSending($id, 0x10c);
    }, false],
    'a STOP_SENDING made after an out-of-order final byte' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->frame(new Stream($id, 3, 'ly', true));
        $transfer->stop($id, 0x10c);

        return new StopSending($id, 0x10c);
    }, true],
    'a STOP_SENDING made after every byte arrived' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->frame(new Stream($id, 3, 'ly', true));
        $transfer->frame(new Stream($id, 0, 'rep', false));
        $transfer->stop($id, 0x10c);

        return new StopSending($id, 0x10c);
    }, false],
    'a STOP_SENDING after the server filled a gap below bytes that arrived before the stop, which a stopped stream does not remember' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->frame(new Stream($id, 3, 'ly', true));
        $transfer->stop($id, 0x10c);
        $transfer->frame(new Stream($id, 0, 'rep', false));

        return new StopSending($id, 0x10c);
    }, true],
    'a STOP_SENDING of a released stream' => [static function (Transfer $transfer, int $id): StopSending {
        $transfer->reset($id, 0x10c);
        $transfer->acked(new ResetStream($id, 0x10c, 7));
        $transfer->stop($id, 0x10d);
        $transfer->frame(new Stream($id, 0, 'reply', true));
        $transfer->flow();

        return new StopSending($id, 0x10d);
    }, false],
]);

it('resends a lost MAX_DATA or MAX_STREAM_DATA with the current limit, never a stale one', function (string $class, TransportParameters $local, int $window): void {
    $client = TestServer::core(local: $local);
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->drop = TestServer::dropFirst($class);
    $id = $server->openUnidirectional(str_repeat('a', $window / 2), $link->now, false);
    $read = '';
    $link->run(static function () use ($client, $id, &$read): bool {
        $read .= $client->read($id);

        return $read !== '';
    }, $link->now + 1_000 * Link::MS);
    $server->write($id, str_repeat('b', $window / 2), false, $link->now);
    $link->run(static function () use ($client, $id, &$read): bool {
        $read .= $client->read($id);

        return false;
    }, $link->now + 2_000 * Link::MS);
    $limits = array_map(static fn(MaxData|MaxStreamData $frame): int => $frame->maximum, $server->streams()->received($class));
    $sorted = $limits;
    sort($sorted);

    expect(strlen($read))->toBe($window)
        ->and($server->dropped)->toBe(1)
        ->and($client->losses())->toBeGreaterThan(0)
        ->and($limits)->toBe($sorted)
        ->and($limits)->not->toContain($window / 2 + $window)
        ->and(max($limits))->toBe(2 * $window);
})->with([
    'MAX_DATA' => [MaxData::class, TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxData' => 16_384]), 16_384],
    'MAX_STREAM_DATA' => [MaxStreamData::class, TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['initialMaxStreamDataUni' => 16_384]), 16_384],
]);

it('answers PATH_CHALLENGE with PATH_RESPONSE and does not retransmit a lost PATH_RESPONSE', function (bool $lose): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->drop = $lose ? TestServer::dropFirst(PathResponse::class) : null;
    $server->send('Application', new PathChallenge('8 bytes!'), $link->now);
    $link->run(static fn(): bool => false, $link->now + 3_000 * Link::MS);

    expect($server->streams()->received(PathResponse::class))->toEqual($lose ? [] : [new PathResponse('8 bytes!')])
        ->and($server->dropped)->toBe($lose ? 1 : 0)
        ->and($client->failure())->toBeNull();
})->with(['answered' => [false], 'lost' => [true]]);

it('moves to a new connection ID the server issues and retires the old one', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->send('Application', new NewConnectionId(1, 1, 'server02', 'reset token 4567'), $link->now);
    $link->run(static fn(): bool => $server->streams()->received(RetireConnectionId::class) !== [], $link->now + 1_000 * Link::MS);
    $client->write((int) $client->openBidirectional(), 'after', true);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect($server->streams()->received(RetireConnectionId::class))->toEqual([new RetireConnectionId(0)])
        ->and(end($server->applicationDcids))->toBe('server02')
        ->and($server->streams()->data[0] ?? '')->toBe('after');
});

it('sends one RETIRE_CONNECTION_ID per sequence however often the server repeats a retired one', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->send('Application', new NewConnectionId(5, 5, 'server05', 'reset token 0005'), $link->now);

    for ($repeat = 0; $repeat < 50; ++$repeat) {
        $server->send('Application', new NewConnectionId(2, 0, 'server02', 'reset token 0002'), $link->now);
    }

    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect($server->streams()->received(RetireConnectionId::class))->toEqual([new RetireConnectionId(0), new RetireConnectionId(2)])
        ->and($client->failure())->toBeNull();
});

it('queues one RETIRE_CONNECTION_ID per sequence', function (): void {
    $space = new PacketSpace(Space::Application);
    $space->queue(new RetireConnectionId(3));
    $space->queue(new RetireConnectionId(4));
    $space->queue(new RetireConnectionId(3));

    expect([$space->nextControl(100), $space->nextControl(100), $space->nextControl(100)])->toEqual([new RetireConnectionId(3), new RetireConnectionId(4), null]);
});

it('only acknowledges NEW_TOKEN and PING', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
    $before = array_keys($server->sentAt);
    $server->send('Application', new NewToken('a token'), $link->now);
    $server->send('Application', new Ping(), $link->now);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect(array_values(array_intersect_key($server->ackLatency, array_flip(array_diff(array_keys($server->sentAt), $before)))))->toHaveCount(2)
        ->and($server->streams()->controls)->toBe([])
        ->and($client->failure())->toBeNull();
});

it("takes the server's max_ack_delay into its probe timeout", function (): void {
    $pto = static function (int $maxAckDelay): int {
        $client = TestServer::core();
        $server = new TestServer(parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['maxAckDelay' => $maxAckDelay]));
        $link = new Link($client, $server);
        $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
        $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
        $client->write((int) $client->openBidirectional(), 'x', false);

        expect($client->transmit($link->now))->not->toBeNull()
            ->and($client->transmit($link->now))->toBeNull();

        return (int) $client->timer() - $link->now;
    };

    expect($pto(100) - $pto(20))->toBe(80 * Link::MS);
});

it('sends no more than the congestion window before an acknowledgement arrives', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
    $client->write((int) $client->openBidirectional(), str_repeat('c', 100_000), false);
    $sent = 0;

    while (($datagram = $client->transmit($link->now)) !== null) {
        $sent += strlen($datagram);
    }

    expect($sent)->toBeLessThanOrEqual(NewReno::INITIAL_WINDOW)
        ->and($sent)->toBeGreaterThan(NewReno::INITIAL_WINDOW - NewReno::MAX_DATAGRAM_SIZE);
});

it('accepts writes up to the flow-control credit and becomes writable again as the server reads', function (): void {
    $client = TestServer::core();
    $server = new TestServer(parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamDataBidiRemote' => 1_000]));
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $server->read(false, $link->now);
    $id = (int) $client->openBidirectional();

    expect($client->writable($id))->toBe(1_000)
        ->and($client->write($id, str_repeat('w', 1_500), false))->toBe(1_000)
        ->and($client->writable($id))->toBe(0);

    $link->run(static fn(): bool => false, $link->now + 500 * Link::MS);
    $server->read(true, $link->now);

    expect($link->run(static fn(): bool => $client->writable($id) > 0, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($client->writable($id))->toBe(1_000);
});

it('accepts no more stream data than its send buffer holds unacknowledged across streams, and more as the server acknowledges in order', function (): void {
    $transfer = new Transfer(TransportParameters::client(TestServer::CLIENT_SCID), new PacketSpace(Space::Application), new ConnectionIds(TestServer::CLIENT_DCID, 2));
    $transfer->establish(new TransportParameters(initialMaxData: VarInt::MAX, initialMaxStreamDataBidiRemote: VarInt::MAX, initialMaxStreamsBidi: 10));
    $first = (int) $transfer->openBidirectional();
    $second = (int) $transfer->openBidirectional();
    $bytes = str_repeat('b', 700_000);

    expect(Transfer::SEND_BUFFER)->toBe(1_048_576)
        ->and($transfer->writable($first))->toBe(1_048_576)
        ->and($transfer->write($first, $bytes, false))->toBe(700_000)
        ->and($transfer->writable($second))->toBe(348_576)
        ->and($transfer->write($second, $bytes, true))->toBe(348_576)
        ->and([$transfer->writable($first), $transfer->writable($second)])->toBe([0, 0])
        ->and($transfer->write($first, 'more', false))->toBe(0)
        ->and($transfer->write($second, 'the stream is not finished: its last bytes did not fit', true))->toBe(0);

    $transfer->acked(new Stream($first, 0, str_repeat('b', 1_000), false));

    expect([$transfer->writable($first), $transfer->writable($second)])->toBe([1_000, 1_000]);

    $transfer->acked(new Stream($first, 5_000, str_repeat('b', 1_000), false));

    expect([$transfer->writable($first), $transfer->writable($second)])->toBe([1_000, 1_000]);

    $transfer->acked(new Stream($first, 1_000, str_repeat('b', 4_000), false));

    expect([$transfer->writable($first), $transfer->writable($second)])->toBe([6_000, 6_000])
        ->and($transfer->write($second, str_repeat('b', 10_000), false))->toBe(6_000);
});

it('gives the send buffer back when a stream that holds it is reset or stopped', function (): void {
    $transfer = new Transfer(TransportParameters::client(TestServer::CLIENT_SCID), new PacketSpace(Space::Application), new ConnectionIds(TestServer::CLIENT_DCID, 2));
    $transfer->establish(new TransportParameters(initialMaxData: VarInt::MAX, initialMaxStreamDataBidiRemote: VarInt::MAX, initialMaxStreamsBidi: 10));
    [$first, $second, $third] = [(int) $transfer->openBidirectional(), (int) $transfer->openBidirectional(), (int) $transfer->openBidirectional()];
    $transfer->write($first, str_repeat('b', 700_000), false);
    $transfer->write($second, str_repeat('b', 348_576), false);
    $transfer->acked(new Stream($first, 0, str_repeat('b', 100_000), false));

    expect($transfer->writable($third))->toBe(100_000);

    $transfer->reset($first, 0x10c);

    expect($transfer->writable($third))->toBe(700_000)
        ->and($transfer->writable($first))->toBe(0);

    $transfer->acked(new Stream($first, 100_000, str_repeat('b', 100_000), false));
    $transfer->reset($first, 0x10c);

    expect($transfer->writable($third))->toBe(700_000);

    $transfer->frame(new StopSending($second, 0x10c));

    expect($transfer->writable($third))->toBe(1_048_576);

    $transfer->frame(new StopSending($second, 0x10c));

    expect($transfer->writable($third))->toBe(1_048_576)
        ->and($transfer->write($third, str_repeat('b', 2_000_000), false))->toBe(1_048_576);
});

it('opens another stream once the server raises MAX_STREAMS', function (): void {
    $client = TestServer::core();
    $server = new TestServer(parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => 1]));
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $pump = new Pump($client, (int) $client->openBidirectional(), 'one');
    $next = null;

    expect($client->openBidirectional())->toBeNull()
        ->and($link->run(static function () use ($client, $pump, &$next): bool {
            $pump->step();
            $next ??= $client->openBidirectional();

            return $next !== null;
        }, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($pump->received)->toBe('one')
        ->and($next)->toBe(4);
});

it('rejects stream calls for streams the client cannot use', function (Closure $call): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $client->openUnidirectional();

    expect(static fn(): mixed => $call($client))->toThrow(LogicException::class);
})->with([
    'a write to a stream not opened' => [static fn(Core $client): int => $client->write(0, 'x', false)],
    'a write to a server unidirectional stream' => [static fn(Core $client): int => $client->write(3, 'x', false)],
    'a read from our unidirectional stream' => [static fn(Core $client): string => $client->read(2)],
]);
