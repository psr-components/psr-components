<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Core;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;

final class LateInitials
{
    private function __construct(public readonly Core $client, public readonly string $initial) {}

    public static function afterHandshake(): self
    {
        $client = TestServer::core();
        $server = new TestServer();
        $server->receive((string) $client->transmit(0), 10 * Link::MS);
        $initial = null;

        while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
            $client->receive($datagram, 20 * Link::MS);

            foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
                if ((Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial) {
                    $initial ??= $packet;
                }
            }
        }

        while ($client->transmit(20 * Link::MS) !== null) {
        }

        return new self($client, (string) $initial);
    }

    public function variant(int $n): string
    {
        return substr($this->initial, 0, -1) . \chr(\ord($this->initial[-1]) ^ $n);
    }

    public function resends(string $initial, int $at): int
    {
        $this->client->receive($initial, $at);
        $sent = 0;

        while ($this->client->transmit($at) !== null) {
            ++$sent;
        }

        return $sent;
    }
}
