<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\NewReno;
use PsrComponents\Http\Client\Internal\Quic\Php\Recovery;
use PsrComponents\Http\Client\Internal\Quic\Php\Rtt;
use PsrComponents\Http\Client\Internal\Quic\Php\SentPacket;
use PsrComponents\Http\Client\Internal\Quic\Php\Space;

final class Recoveries
{
    public const int MS = 1_000_000;

    /**
     * @return array{Recovery, Rtt, NewReno}
     */
    public static function create(): array
    {
        $rtt = new Rtt();
        $cc = new NewReno();

        return [new Recovery($rtt, $cc, 25 * self::MS), $rtt, $cc];
    }

    /**
     * @param list<object> $frames
     */
    public static function packet(int $number, int $time, Space $space = Space::Application, bool $ackEliciting = true, ?bool $inFlight = null, array $frames = []): SentPacket
    {
        return new SentPacket($number, $space, $time, 1_200, $ackEliciting, $inFlight ?? $ackEliciting, $frames);
    }

    /**
     * @param array<int, int> $times packet number => time sent
     * @param list<int> $ackOnly
     */
    public static function send(Recovery $recovery, array $times, Space $space = Space::Application, array $ackOnly = []): void
    {
        foreach ($times as $number => $time) {
            $recovery->sent(self::packet($number, $time, $space, !\in_array($number, $ackOnly, true)));
        }
    }

    /**
     * @param list<int> $numbers
     * @param array{int, int, int}|null $ecn
     */
    public static function ack(array $numbers, int $delay = 0, ?array $ecn = null): Ack
    {
        rsort($numbers);
        $ranges = [];
        foreach ($numbers as $number) {
            $last = array_key_last($ranges);
            if (null !== $last && $ranges[$last][0] === $number + 1) {
                $ranges[$last][0] = $number;
            } else {
                $ranges[] = [$number, $number];
            }
        }

        return new Ack($numbers[0], $delay, $ranges, $ecn);
    }

    /**
     * @param list<SentPacket> $packets
     * @return list<int>
     */
    public static function numbers(array $packets): array
    {
        return array_map(static fn(SentPacket $packet): int => $packet->number, $packets);
    }
}
