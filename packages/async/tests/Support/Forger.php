<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use RuntimeException;
use Socket;

final class Forger
{
    public static function unavailable(): ?string
    {
        if (PHP_OS_FAMILY === 'Linux' && \extension_loaded('sockets')) {
            $raw = @socket_create(AF_INET, SOCK_RAW, IPPROTO_ICMP);

            if ($raw instanceof Socket) {
                socket_close($raw);

                return null;
            }
        }

        return 'needs a raw socket: root on Linux with ext-sockets';
    }

    public static function tooBig(string $local, string $remote, int $mtu = 65_535): void
    {
        [$source, $from] = self::split($local);
        [$destination, $to] = self::split($remote);
        $ip = pack('CCnnnCCn', 0x45, 0, 28, 0, 0x4000, 64, 17, 0) . $source . $destination;
        $ip = substr_replace($ip, pack('n', self::sum($ip)), 10, 2);
        $quoted = $ip . pack('nnnn', $from, $to, 8, 0);
        $message = pack('CCnnn', 3, 4, 0, 0, $mtu) . $quoted;
        $message = substr_replace($message, pack('n', self::sum($message)), 2, 2);
        $raw = socket_create(AF_INET, SOCK_RAW, IPPROTO_ICMP);

        if (!$raw instanceof Socket) {
            throw new RuntimeException('The raw socket could not be made; skip with Forger::unavailable() first.');
        }

        try {
            if (socket_sendto($raw, $message, \strlen($message), 0, '127.0.0.1', 0) !== \strlen($message)) {
                throw new RuntimeException('The raw socket did not send the forged ICMP message whole.');
            }
        } finally {
            socket_close($raw);
        }
    }

    public static function datagram(string $from, string $to, string $payload, bool $good): void
    {
        [$source, $sourcePort] = self::split($from);
        [$destination, $destinationPort] = self::split($to);
        $length = 8 + \strlen($payload);
        $packet = pack('nnnn', $sourcePort, $destinationPort, $length, 0) . $payload;
        $check = self::sum($source . $destination . pack('CCn', 0, 17, $length) . $packet);
        $check = $check === 0 ? 0xFFFF : $check;
        $mask = $check === 0x5555 ? 0xAAAA : 0x5555;
        $packet = substr_replace($packet, pack('n', $good ? $check : $check ^ $mask), 6, 2);
        $raw = socket_create(AF_INET, SOCK_RAW, SOL_UDP);

        if (!$raw instanceof Socket) {
            throw new RuntimeException('The raw socket could not be made; skip with Forger::unavailable() first.');
        }

        try {
            if (!socket_bind($raw, '127.0.0.1') || socket_sendto($raw, $packet, \strlen($packet), 0, '127.0.0.1', 0) !== \strlen($packet)) {
                throw new RuntimeException('The raw socket did not send the forged UDP datagram whole.');
            }
        } finally {
            socket_close($raw);
        }
    }

    /** @return array{string, int} */
    private static function split(string $label): array
    {
        $colon = (int) strrpos($label, ':');
        $address = inet_pton(substr($label, 0, $colon));

        if ($address === false || \strlen($address) !== 4) {
            throw new RuntimeException(\sprintf('%s is not an IPv4 host:port label.', $label));
        }

        return [$address, (int) substr($label, $colon + 1)];
    }

    private static function sum(string $bytes): int
    {
        $total = 0;

        foreach (array_values((array) unpack('n*', str_pad($bytes, \strlen($bytes) + \strlen($bytes) % 2, "\0"))) as $word) {
            $total += (int) $word;
        }

        while ($total > 0xFFFF) {
            $total = ($total & 0xFFFF) + ($total >> 16);
        }

        return ~$total & 0xFFFF;
    }
}
