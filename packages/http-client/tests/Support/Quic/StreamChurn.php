<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Core;
use RuntimeException;

final class StreamChurn
{
    private const int BATCH = 50;

    private const int STOP_EVERY = 7;

    public static function run(Core $client, TestServer $server, Link $link, int $from, int $to): int
    {
        $started = $from;
        $pending = [];
        $acted = [];

        while ($started < $to || $pending !== []) {
            while ($started < $to && \count($pending) < self::BATCH && ($id = $client->openBidirectional()) !== null) {
                $special = 0 === $started % self::STOP_EVERY;
                $client->write($id, 'request ' . $started, !$special);
                $pending[$id] = $special;
                ++$started;
            }

            $done = $link->run(static function () use ($client, $server, $link, $started, $to, &$pending, &$acted): bool {
                foreach ($pending as $id => $special) {
                    if ($special && !isset($acted[$id]) && '' !== ($server->streams()->data[$id] ?? '')) {
                        $acted[$id] = true;
                        $server->stopStream($id, 0x10c, $link->now);
                        $server->resetStream($id, 0x10d, $link->now);
                    }

                    $client->read($id);

                    if ($client->finished($id)) {
                        unset($pending[$id], $acted[$id]);
                        self::forget($server, $id);
                    }
                }

                return $pending === [] || $started < $to && $client->availableBidirectional() > 0 && \count($pending) < self::BATCH;
            }, $link->now + 60_000 * Link::MS);

            if (!$done) {
                throw new RuntimeException('The link stalled with streams outstanding.');
            }
        }

        $link->run(static fn(): bool => false, $link->now + 500 * Link::MS);
        self::clear($link);

        return $started;
    }

    private static function clear(Link $link): void
    {
        $link->sent = ['up' => [], 'down' => []];
        $link->server->sentAt = \array_slice($link->server->sentAt, -256, null, true);
        $link->server->datagramTypes = [];
        $link->server->ackLatency = [];
        $link->server->applicationDcids = [];
        $link->server->acked['Application'] = [];
        $link->server->streams()->controls = [];
        $link->server->streams()->data = [];
        $link->server->streams()->finished = [];
        $link->server->streams()->sentTo = [];
    }

    private static function forget(TestServer $server, int $id): void
    {
        unset($server->streams()->data[$id], $server->streams()->finished[$id]);
    }
}
