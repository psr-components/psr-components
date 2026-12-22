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

    expect($next)->toBe(5_000)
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

it('forgets the STOP_SENDING code of a stream once the stream is released and the code was read', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, 'partial', false);
    $link->run(static fn(): bool => 'partial' === ($server->streams()->data[$id] ?? ''), 1_000 * Link::MS);
    $server->stopStream($id, 0x10c, $link->now);
    $held = null;
    $link->run(static function () use ($client, $id, &$held): bool {
        $held ??= $client->stopReceived($id);

        return null !== $held;
    }, $link->now + 1_000 * Link::MS);
    $server->resetStream($id, 0x10d, $link->now);
    $link->run(static function () use ($client, $id): bool {
        $client->read($id);

        return $client->finished($id);
    }, $link->now + 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
    $client->read($id);

    expect($held)->toBe(0x10c)
        ->and($client->stopReceived($id))->toBeNull();
});

it('keeps the STOP_SENDING code of a released stream until it is read', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, 'partial', false);
    $link->run(static fn(): bool => 'partial' === ($server->streams()->data[$id] ?? ''), 1_000 * Link::MS);
    $server->stopStream($id, 0x10c, $link->now);
    $server->resetStream($id, 0x10d, $link->now);
    $link->run(static function () use ($client, $id): bool {
        $client->read($id);

        return $client->finished($id);
    }, $link->now + 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);
    $client->read($id);

    expect($client->stopReceived($id))->toBe(0x10c)
        ->and($client->stopReceived($id))->toBe(0x10c);
});
