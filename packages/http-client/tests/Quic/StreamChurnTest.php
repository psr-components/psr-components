<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\StreamChurn;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;

it('keeps transport memory flat across 5,000 request streams on one connection', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);

    $next = StreamChurn::run($client, $server, $link, 0, 200);
    $next = StreamChurn::run($client, $server, $link, $next, 1_000);
    gc_collect_cycles();
    $early = memory_get_usage();

    $next = StreamChurn::run($client, $server, $link, $next, 5_000);
    gc_collect_cycles();
    $late = memory_get_usage();

    $stopped = array_map(static fn(int $index): int => $index << 2, range(0, 4_999, 7));

    expect($next)->toBe(5_000)
        ->and(array_filter($stopped, static fn(int $id): bool => null !== $client->stopReceived($id)))->toBe([])
        ->and($late - $early)->toBeLessThan(256 * 1_024)
        ->and($client->failure())->toBeNull();
});

it('keeps one STOP_SENDING and one RESET_STREAM queued per stream however often they are requested', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, 'partial', false);
    $link->run(static fn(): bool => 'partial' === ($server->streams()->data[$id] ?? ''), 1_000 * Link::MS);
    $server->streams()->controls = [];

    foreach (range(1, 100) as $_) {
        $client->stop($id, 0x10c);
        $client->reset($id, 0x10d);
    }

    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect($server->streams()->received(StopSending::class))->toHaveCount(1)
        ->and($server->streams()->received(ResetStream::class))->toHaveCount(1);
});

it('sends no second STOP_SENDING when the application stops a stream again after the first was sent', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, 'partial', false);
    $link->run(static fn(): bool => 'partial' === ($server->streams()->data[$id] ?? ''), $link->now + 1_000 * Link::MS);
    $server->streams()->controls = [];

    $client->stop($id, 0x10c);
    $first = $client->transmit($link->now);
    $client->stop($id, 0x10c);
    $second = $client->transmit($link->now);
    $server->receive((string) $first, $link->now);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect($first)->not->toBeNull()
        ->and($second)->toBeNull()
        ->and($server->streams()->received(StopSending::class))->toHaveCount(1)
        ->and($client->failure())->toBeNull();
});

it('accepts unidirectional streams past its initial 16 as the server finishes earlier ones', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $received = [];

    foreach (range(1, 100) as $number) {
        $id = $server->openUnidirectional('push ' . $number, $link->now);
        $link->run(static function () use ($client, $id, &$received): bool {
            $client->incoming();
            $received[$id] = ($received[$id] ?? '') . $client->read($id);

            return $client->finished($id);
        }, $link->now + 10_000 * Link::MS);
    }

    $unidirectional = array_filter($server->streams()->received(MaxStreams::class), static fn(MaxStreams $frame): bool => !$frame->bidi);

    expect($received)->toHaveCount(100)
        ->and($received[99 << 2 | 3])->toBe('push 100')
        ->and($unidirectional)->not->toBeEmpty()
        ->and($client->failure())->toBeNull();
});

it('holds a stream we reset after STOP_SENDING, and its code, until the RESET_STREAM is acknowledged', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $ids = [(int) $client->openBidirectional(), (int) $client->openBidirectional()];

    foreach ($ids as $id) {
        $client->write($id, 'partial', false);
    }

    $link->run(static fn(): bool => 'partial' === ($server->streams()->data[$ids[0]] ?? '') && 'partial' === ($server->streams()->data[$ids[1]] ?? ''), 1_000 * Link::MS);

    foreach ($ids as $id) {
        $server->stopStream($id, 0x10c, $link->now);
        $server->resetStream($id, 0x10d, $link->now);
    }

    $link->run(static function () use ($client, $ids): bool {
        foreach ($ids as $id) {
            $client->read($id);
        }

        return $client->finished($ids[0]) && $client->finished($ids[1]);
    }, $link->now + 1_000 * Link::MS);
    $link->run(static fn(): bool => 2 === \count($server->streams()->received(ResetStream::class)), $link->now + 1_000 * Link::MS);
    $client->read($ids[0]);
    $unacknowledged = $client->stopReceived($ids[0]);
    $link->run(static fn(): bool => false, $link->now + 500 * Link::MS);
    $client->read($ids[0]);
    $client->read($ids[1]);

    expect($unacknowledged)->toBe(0x10c)
        ->and($client->stopReceived($ids[0]))->toBeNull()
        ->and($client->stopReceived($ids[1]))->toBeNull();
});
