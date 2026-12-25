<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\NewReno;
use PsrComponents\Http\Client\Internal\Quic\Php\Recovery;
use PsrComponents\Http\Client\Internal\Quic\Php\Rtt;
use PsrComponents\Http\Client\Internal\Quic\Php\SentPacket;
use PsrComponents\Http\Client\Internal\Quic\Php\Space;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Tests\Support\Quic\Recoveries;
use PsrComponents\Http\Client\Tests\Support\Quic\StreamPeers;

it('starts the RTT estimate at 100 ms', function (): void {
    $rtt = new Rtt();

    expect($rtt->smoothed())->toBe(100_000_000)
        ->and($rtt->variance())->toBe(50_000_000)
        ->and($rtt->min())->toBe(0)
        ->and($rtt->sampled())->toBeFalse()
        ->and($rtt->latest())->toBe(0);
});

it('takes the first RTT sample whole and ignores its ack delay', function (): void {
    $rtt = new Rtt();
    $rtt->sample(100_000_000, 30_000_000, true, 25_000_000);

    expect($rtt->smoothed())->toBe(100_000_000)
        ->and($rtt->variance())->toBe(50_000_000)
        ->and($rtt->min())->toBe(100_000_000)
        ->and($rtt->sampled())->toBeTrue()
        ->and($rtt->latest())->toBe(100_000_000);
});

it('smooths later RTT samples as RFC 9002 section 5.3 specifies', function (int $latest, int $ackDelay, bool $confirmed, int $smoothed, int $variance, int $min): void {
    $rtt = new Rtt();
    $rtt->sample(100_000_000, 0, false, 25_000_000);
    $rtt->sample($latest, $ackDelay, $confirmed, 25_000_000);

    expect($rtt->smoothed())->toBe($smoothed)
        ->and($rtt->variance())->toBe($variance)
        ->and($rtt->min())->toBe($min)
        ->and($rtt->latest())->toBe($latest);
})->with([
    'ack delay subtracted' => [120_000_000, 10_000_000, false, 101_250_000, 40_000_000, 100_000_000],
    'ack delay above max_ack_delay before confirmation' => [200_000_000, 50_000_000, false, 106_250_000, 50_000_000, 100_000_000],
    'ack delay capped by max_ack_delay after confirmation' => [200_000_000, 50_000_000, true, 109_375_000, 56_250_000, 100_000_000],
    'ack delay that would go below min_rtt' => [105_000_000, 10_000_000, false, 100_625_000, 38_750_000, 100_000_000],
    'a smaller sample lowers min_rtt' => [60_000_000, 0, false, 95_000_000, 47_500_000, 60_000_000],
]);

it('samples the RTT when the largest acknowledged is newly acknowledged', function (): void {
    [$recovery, $rtt] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0]);

    [$acked, $lost] = $recovery->acked(Space::Application, Recoveries::ack([0]), 100_000_000, true);

    expect(Recoveries::numbers($acked))->toBe([0])
        ->and($lost)->toBe([])
        ->and($rtt->latest())->toBe(100_000_000)
        ->and($rtt->smoothed())->toBe(100_000_000);
});

it('does not sample the RTT when the largest acknowledged was acknowledged before', function (): void {
    [$recovery, $rtt] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0, 1 => 0]);
    $recovery->acked(Space::Application, Recoveries::ack([1]), 50_000_000, true);

    [$acked] = $recovery->acked(Space::Application, Recoveries::ack([0, 1]), 400_000_000, true);

    expect(Recoveries::numbers($acked))->toBe([0])
        ->and($rtt->latest())->toBe(50_000_000)
        ->and($recovery->acked(Space::Application, Recoveries::ack([0, 1]), 500_000_000, true))->toBe([[], []]);
});

it('does not sample the RTT when only packets that are not ack eliciting are acknowledged', function (): void {
    [$recovery, $rtt, $cc] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], ackOnly: [0]);

    [$acked] = $recovery->acked(Space::Application, Recoveries::ack([0]), 100_000_000, true);

    expect(Recoveries::numbers($acked))->toBe([0])
        ->and($rtt->smoothed())->toBe(100_000_000)
        ->and($rtt->latest())->toBe(0)
        ->and($cc->bytesInFlight())->toBe(0);
});

it('scales the ack delay by the peer exponent and ignores it in Initial packets', function (Space $space, bool $confirmed, ?int $exponent, int $delay, int $smoothed): void {
    [$recovery, $rtt] = Recoveries::create();
    if (null !== $exponent) {
        $recovery->peerParameters($exponent, 25_000_000);
    }
    Recoveries::send($recovery, [0 => 0], $space);
    $recovery->acked($space, Recoveries::ack([0]), 100_000_000, $confirmed);
    Recoveries::send($recovery, [1 => 200_000_000], $space);

    $recovery->acked($space, Recoveries::ack([1], $delay), 350_000_000, $confirmed);

    expect($rtt->latest())->toBe(150_000_000)
        ->and($rtt->smoothed())->toBe($smoothed);
})->with([
    'Application, default exponent 3' => [Space::Application, false, null, 1_250, 105_000_000],
    'Handshake, default exponent 3' => [Space::Handshake, false, null, 1_250, 105_000_000],
    'Initial ignores the delay' => [Space::Initial, false, null, 1_250, 106_250_000],
    'exponent 0' => [Space::Application, false, 0, 10_000, 105_000_000],
    'exponent 10' => [Space::Application, false, 10, 10, 104_970_000],
    'an overflowing delay before confirmation' => [Space::Application, false, 20, (1 << 62) - 1, 106_250_000],
    'an overflowing delay after confirmation is capped' => [Space::Application, true, 20, (1 << 62) - 1, 103_125_000],
]);

it('closes with PROTOCOL_VIOLATION when the peer acknowledges a packet never sent', function (Space $space, array $numbers, ?array $ecn, int $frameType): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0, 1 => 0, 2 => 0], Space::Application);

    $error = StreamPeers::error(static fn() => $recovery->acked($space, Recoveries::ack($numbers, 0, $ecn), 100, true));

    expect($error->getCode())->toBe(TransportError::ProtocolViolation->value)
        ->and($error->frameType)->toBe($frameType)
        ->and($error->getMessage())->toContain('PROTOCOL_VIOLATION');
})->with([
    'above the largest sent' => [Space::Application, [3], null, 0x02],
    'above the largest sent, with ECN counts' => [Space::Application, [1, 5], [0, 0, 0], 0x03],
    'in a space with nothing sent' => [Space::Handshake, [0], null, 0x02],
]);

it('tracks at most 64 ACK-only packets in a space, forgets the oldest first, and accepts an acknowledgement that covers the forgotten ones', function (): void {
    [$recovery] = Recoveries::create();

    for ($number = 0; $number < 1_000; ++$number) {
        $recovery->sent(Recoveries::packet($number, 0, ackEliciting: false));
    }

    $tracked = $recovery->tracked();
    $timer = $recovery->timer(true);
    [$acked, $lost] = $recovery->acked(Space::Application, Recoveries::ack(range(0, 999)), 100, true);

    expect(Recovery::MAX_UNACKED_ACK_ONLY)->toBe(64)
        ->and($tracked)->toBe(64)
        ->and($timer)->toBeNull()
        ->and(array_map(static fn(SentPacket $packet): int => $packet->number, $acked))->toBe(range(936, 999))
        ->and($lost)->toBe([])
        ->and($recovery->tracked())->toBe(0)
        ->and($recovery->timer(true))->toBeNull();
});

it('arms its probe timer and detects loss with 1,000 unacknowledged ACK-only packets between two data packets as it does with none', function (): void {
    [$with] = Recoveries::create();
    [$without] = Recoveries::create();
    $with->sent(Recoveries::packet(0, 10));
    $without->sent(Recoveries::packet(0, 10));

    for ($number = 1; $number <= 1_000; ++$number) {
        $with->sent(Recoveries::packet($number, 20, ackEliciting: false));
    }

    $with->sent(Recoveries::packet(1_001, 30));
    $without->sent(Recoveries::packet(1_001, 30));
    $tracked = $with->tracked();
    $timers = [$with->timer(true), $without->timer(true)];
    $eliciting = static fn(array $packets): array => array_values(array_map(static fn(SentPacket $packet): int => $packet->number, array_filter($packets, static fn(SentPacket $packet): bool => $packet->ackEliciting)));
    $outcomes = array_map(static fn(Recovery $recovery): array => array_map($eliciting, $recovery->acked(Space::Application, Recoveries::ack([1_001]), 40, true)), [$with, $without]);

    expect($tracked)->toBe(66)
        ->and($timers[0])->toBe($timers[1])
        ->and($outcomes[0])->toBe($outcomes[1])
        ->and($outcomes[0])->toBe([[1_001], [0]]);
});

it('keeps every packet that is in flight whatever the ACK-only packets around it, and counts each space on its own', function (): void {
    [$recovery] = Recoveries::create();

    for ($number = 0; $number < 100; ++$number) {
        $recovery->sent(Recoveries::packet($number, 0, Space::Handshake, ackEliciting: false, inFlight: true));
        $recovery->sent(Recoveries::packet($number, 0, Space::Application, ackEliciting: false));
    }

    $padded = $recovery->tracked();

    for ($number = 100; $number < 200; ++$number) {
        $recovery->sent(Recoveries::packet($number, 0, Space::Handshake, ackEliciting: false));
    }

    $both = $recovery->tracked();
    [$acked] = $recovery->acked(Space::Application, Recoveries::ack(range(36, 67)), 100, true);

    for ($number = 100; $number < 132; ++$number) {
        $recovery->sent(Recoveries::packet($number, 0, Space::Application, ackEliciting: false));
    }

    $refilled = $recovery->tracked();
    $recovery->discard(Space::Handshake);

    for ($number = 200; $number < 210; ++$number) {
        $recovery->sent(Recoveries::packet($number, 0, Space::Handshake, ackEliciting: false));
    }

    expect($padded)->toBe(164)
        ->and($both)->toBe(228)
        ->and(\count($acked))->toBe(32)
        ->and($refilled)->toBe(228)
        ->and($recovery->tracked())->toBe(74);
});

it('declares a packet lost three packet numbers below the largest acknowledged', function (): void {
    [$recovery] = Recoveries::create();
    $ping = new Ping();
    $recovery->sent(Recoveries::packet(0, 0, frames: [$ping]));
    Recoveries::send($recovery, [1 => 0, 2 => 0, 3 => 0]);

    [$acked, $lost] = $recovery->acked(Space::Application, Recoveries::ack([3]), 10_000_000, true);

    expect(Recoveries::numbers($acked))->toBe([3])
        ->and(Recoveries::numbers($lost))->toBe([0])
        ->and($lost[0]->frames)->toBe([$ping])
        ->and($recovery->timer(true))->toBe(11_250_000);
});

it('declares packets lost once 9/8 of the RTT has passed', function (): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0, 1 => 0, 2 => 0, 3 => 0]);
    $recovery->acked(Space::Application, Recoveries::ack([3]), 10_000_000, true);

    expect($recovery->timeout(11_249_999, true, true))->toBe([[], 0, null]);

    [$lost, $probes, $space] = $recovery->timeout(11_250_000, true, true);

    expect(Recoveries::numbers($lost))->toBe([1, 2])
        ->and($probes)->toBe(0)
        ->and($space)->toBeNull()
        ->and($recovery->timer(true))->toBeNull();
});

it('measures the loss delay from the larger of the smoothed and latest RTT, at least 1 ms', function (int $first, int $sentAt, int $ackedAt, int $lossTime): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0]);
    $recovery->acked(Space::Application, Recoveries::ack([0]), $first, true);
    Recoveries::send($recovery, [1 => $sentAt, 2 => $sentAt]);

    [, $lost] = $recovery->acked(Space::Application, Recoveries::ack([2]), $ackedAt, true);

    expect($lost)->toBe([])
        ->and($recovery->timer(true))->toBe($lossTime);
})->with([
    'smoothed larger' => [80_000_000, 100_000_000, 120_000_000, 100_000_000 + 81_562_500],
    'latest larger' => [10_000_000, 100_000_000, 180_000_000, 100_000_000 + 90_000_000],
    'granularity floor' => [100_000, 1_000_000, 1_100_000, 1_000_000 + 1_000_000],
]);

it('arms the PTO from the initial RTT, adding max_ack_delay only for Application data', function (Space $space, int $timer): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], $space);

    expect($recovery->timer(true))->toBe($timer);
})->with([
    'Initial' => [Space::Initial, 300_000_000],
    'Handshake' => [Space::Handshake, 300_000_000],
    'Application' => [Space::Application, 325_000_000],
]);

it('computes the PTO as smoothed + max(4 x variance, 1 ms) + max_ack_delay', function (Space $space, int $sample, int $duration): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], $space);
    $recovery->acked($space, Recoveries::ack([0]), $sample, true);

    expect($recovery->timer(true))->toBeNull();

    Recoveries::send($recovery, [1 => 1_000_000_000], $space);

    expect($recovery->timer(true))->toBe(1_000_000_000 + $duration);
})->with([
    'Initial' => [Space::Initial, 100_000_000, 300_000_000],
    'Handshake' => [Space::Handshake, 100_000_000, 300_000_000],
    'Application' => [Space::Application, 100_000_000, 325_000_000],
    'Initial at the granularity floor' => [Space::Initial, 100_000, 1_100_000],
    'Application at the granularity floor' => [Space::Application, 100_000, 26_100_000],
]);

it('arms the PTO for Application data only once the handshake is confirmed', function (): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0]);

    expect($recovery->timer(false))->toBeNull()
        ->and($recovery->timeout(PHP_INT_MAX, false, true))->toBe([[], 0, null])
        ->and($recovery->timer(true))->toBe(325_000_000);
});

it('arms the PTO at the earlier of Initial and Handshake', function (): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], Space::Application);
    Recoveries::send($recovery, [0 => 100_000_000], Space::Handshake);
    Recoveries::send($recovery, [0 => 50_000_000], Space::Initial);

    expect($recovery->timer(false))->toBe(350_000_000);

    [$lost, $probes, $space] = $recovery->timeout(350_000_000, false, true);

    expect($lost)->toBe([])
        ->and($probes)->toBe(2)
        ->and($space)->toBe(Space::Initial);
});

it('doubles the PTO on each expiry', function (): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], Space::Handshake);

    expect($recovery->timeout(299_999_999, false, true))->toBe([[], 0, null])
        ->and($recovery->ptoCount())->toBe(0)
        ->and($recovery->timeout(300_000_000, false, true))->toBe([[], 2, Space::Handshake])
        ->and($recovery->ptoCount())->toBe(1)
        ->and($recovery->timer(false))->toBe(600_000_000)
        ->and($recovery->timeout(600_000_000, false, true))->toBe([[], 2, Space::Handshake])
        ->and($recovery->ptoCount())->toBe(2)
        ->and($recovery->timer(false))->toBe(1_200_000_000);
});

it('probes a silent handshake four times in its first five seconds', function (): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], Space::Initial);
    $probes = [];

    while (($timer = (int) $recovery->timer(false)) <= 5_000_000_000) {
        $recovery->timeout($timer, false, false);
        Recoveries::send($recovery, [count($probes) + 1 => $timer], Space::Initial);
        $probes[] = $timer;
    }

    expect($probes)->toBe([300_000_000, 900_000_000, 2_100_000_000, 4_500_000_000]);
});

it('caps the PTO backoff at 2^16 so a long gap never overflows', function (Space $space, bool $confirmed, int $timer): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], $space);

    for ($i = 0; $i < 100; ++$i) {
        $recovery->timeout(PHP_INT_MAX, $confirmed, true);
    }

    expect($recovery->ptoCount())->toBe(100)
        ->and($recovery->timer($confirmed))->toBe($timer);
})->with([
    'Handshake' => [Space::Handshake, false, 300_000_000 * 65_536],
    'Application' => [Space::Application, true, 325_000_000 * 65_536],
]);

it('clamps an RTT sample to one hour so a fully backed-off PTO stays an integer', function (int $sample, int $smoothed): void {
    [$recovery, $rtt] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0]);
    $recovery->acked(Space::Application, Recoveries::ack([0]), $sample, true);
    Recoveries::send($recovery, [1 => $sample]);

    for ($i = 0; $i < 100; ++$i) {
        $recovery->timeout(PHP_INT_MAX, true, true);
    }

    expect([$rtt->latest(), $rtt->smoothed()])->toBe([$smoothed, $smoothed])
        ->and($recovery->timer(true))->toBe($sample + ($smoothed + 4 * intdiv($smoothed, 2) + 25 * Recoveries::MS) * 65_536);
})->with([
    'just under the cap' => [Recovery::MAX_RTT - 1, Recovery::MAX_RTT - 1],
    'at the cap' => [Recovery::MAX_RTT, Recovery::MAX_RTT],
    'a hundred days' => [100 * 86_400 * 1_000 * Recoveries::MS, Recovery::MAX_RTT],
]);

it('arms the anti-deadlock PTO with nothing in flight before the server validates the address', function (): void {
    [$recovery] = Recoveries::create();

    expect($recovery->timer(false))->toBeNull()
        ->and($recovery->timeout(PHP_INT_MAX, false, false))->toBe([[], 0, null]);

    Recoveries::send($recovery, [0 => 0], Space::Initial);
    $recovery->acked(Space::Initial, Recoveries::ack([0]), 100_000_000, false);

    expect($recovery->timer(false))->toBe(400_000_000)
        ->and($recovery->timer(true))->toBeNull()
        ->and($recovery->timeout(400_000_000, false, false))->toBe([[], 1, Space::Initial])
        ->and($recovery->timer(false))->toBe(1_000_000_000)
        ->and($recovery->timeout(1_000_000_000, false, true))->toBe([[], 1, Space::Handshake])
        ->and($recovery->ptoCount())->toBe(2);

    Recoveries::send($recovery, [0 => 1_100_000_000], Space::Handshake);

    expect($recovery->timer(false))->toBe(1_100_000_000 + 4 * 300_000_000);

    $recovery->handshakeComplete();

    expect($recovery->ptoCount())->toBe(2);

    $recovery->acked(Space::Handshake, Recoveries::ack([0]), 1_200_000_000, false);

    expect($recovery->ptoCount())->toBe(0)
        ->and($recovery->timer(false))->toBeNull();
});

it('keeps probing with nothing in flight after a Handshake acknowledgement until the handshake is complete, without resetting the backoff', function (): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], Space::Handshake);
    $recovery->acked(Space::Handshake, Recoveries::ack([0]), 100_000_000, false);
    $first = (int) $recovery->timer(false);
    $probe = $recovery->timeout($first, false, true);
    Recoveries::send($recovery, [1 => $first], Space::Handshake);
    $recovery->acked(Space::Handshake, Recoveries::ack([1]), $first + 100_000_000, false);
    $second = $recovery->timer(false);
    $backoff = $recovery->ptoCount();
    $recovery->handshakeComplete();

    expect($first)->toBe(400_000_000)
        ->and($probe)->toBe([[], 1, Space::Handshake])
        ->and($backoff)->toBe(1)
        ->and($second)->toBe(500_000_000 + 2 * 250_000_000)
        ->and($recovery->ptoCount())->toBe(0)
        ->and($recovery->timer(false))->toBeNull();
});

it('resets the PTO backoff on an acknowledgment once the server has acknowledged a Handshake packet and the handshake is complete, or once it is confirmed', function (Space $space, bool $complete, bool $confirmed, int $ptoCount): void {
    [$recovery] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0], $space);
    $recovery->timeout(PHP_INT_MAX, true, true);

    if ($complete) {
        $recovery->handshakeComplete();
    }

    expect($recovery->ptoCount())->toBe(1);

    $recovery->acked($space, Recoveries::ack([0]), 1_100_000_000, $confirmed);

    expect($recovery->ptoCount())->toBe($ptoCount);
})->with([
    'Initial, complete' => [Space::Initial, true, false, 1],
    'Handshake, not complete' => [Space::Handshake, false, false, 1],
    'Handshake, complete' => [Space::Handshake, true, false, 0],
    'Application, complete' => [Space::Application, true, false, 1],
    'Application, confirmed' => [Space::Application, false, true, 0],
]);

it('removes a discarded space from bytes in flight and its timers', function (): void {
    [$recovery, , $cc] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0, 1 => 0], Space::Initial);
    $recovery->acked(Space::Initial, Recoveries::ack([1]), 10_000_000, false);
    Recoveries::send($recovery, [0 => 20_000_000], Space::Handshake);
    $recovery->timeout(11_249_999, false, true);

    expect($cc->bytesInFlight())->toBe(2_400)
        ->and($recovery->timer(false))->toBe(11_250_000);

    $recovery->discard(Space::Initial);

    expect($cc->bytesInFlight())->toBe(1_200)
        ->and($recovery->timer(false))->toBe(50_000_000)
        ->and($recovery->timeout(50_000_000, false, true))->toBe([[], 2, Space::Handshake])
        ->and($recovery->ptoCount())->toBe(1);

    $recovery->discard(Space::Handshake);

    expect($cc->bytesInFlight())->toBe(0)
        ->and($recovery->ptoCount())->toBe(0)
        ->and($recovery->timer(false))->toBe(50_000_000 + 30_000_000);
});

it('establishes persistent congestion only over a long enough run of lost ack-eliciting packets', function (array $times, array $ackOnly, array $acked, array $lost, int $window): void {
    [$recovery, , $cc] = Recoveries::create();
    Recoveries::send($recovery, array_filter($times, static fn(int $time): bool => $time < 10_000_000), ackOnly: $ackOnly);
    $recovery->acked(Space::Application, Recoveries::ack([0]), 10_000_000, true);
    Recoveries::send($recovery, array_filter($times, static fn(int $time): bool => $time >= 10_000_000), ackOnly: $ackOnly);

    [, $declared] = $recovery->acked(Space::Application, Recoveries::ack($acked), 220_000_000, true);

    expect(Recoveries::numbers($declared))->toBe($lost)
        ->and($cc->window())->toBe($window);
})->with([
    'longer than the duration' => [[0 => 0, 1 => 20_000_000, 2 => 100_000_000, 3 => 200_000_000, 4 => 210_000_000], [], [4], [1, 2, 3], 2_400],
    'within the duration' => [[0 => 0, 1 => 20_000_000, 2 => 100_000_000, 3 => 160_000_000, 4 => 210_000_000], [], [4], [1, 2, 3], 6_000],
    'an acknowledged packet between' => [[0 => 0, 1 => 20_000_000, 2 => 100_000_000, 3 => 200_000_000, 4 => 210_000_000], [], [2, 4], [1, 3], 6_000],
    'the first sent before the first RTT sample' => [[0 => 0, 1 => 5_000_000, 2 => 100_000_000, 3 => 180_000_000, 4 => 210_000_000], [], [4], [1, 2, 3], 6_000],
    'the last not ack eliciting' => [[0 => 0, 1 => 20_000_000, 2 => 100_000_000, 3 => 200_000_000, 4 => 210_000_000], [3], [4], [1, 2, 3], 6_000],
]);

it('does not establish persistent congestion before the first RTT sample', function (): void {
    [$recovery, $rtt, $cc] = Recoveries::create();
    Recoveries::send($recovery, [0 => 0, 1 => 4_000_000_000, 2 => 4_000_000_000, 3 => 4_000_000_000, 4 => 4_000_000_000, 5 => 4_010_000_000], ackOnly: [2, 3, 4, 5]);

    [$acked, $lost] = $recovery->acked(Space::Application, Recoveries::ack([5]), 4_020_000_000, true);

    expect(Recoveries::numbers($acked))->toBe([5])
        ->and(Recoveries::numbers($lost))->toBe([0, 1, 2])
        ->and($rtt->smoothed())->toBe(100_000_000)
        ->and($cc->window())->toBe(6_000);
});

it('starts NewReno with a 12,000-byte window that caps bytes in flight', function (): void {
    $cc = new NewReno();

    expect(NewReno::INITIAL_WINDOW)->toBe(min(10 * 1_200, max(2 * 1_200, 14_720)))
        ->and(NewReno::MINIMUM_WINDOW)->toBe(2_400)
        ->and($cc->window())->toBe(12_000)
        ->and($cc->bytesInFlight())->toBe(0)
        ->and($cc->canSend(12_000))->toBeTrue()
        ->and($cc->canSend(12_001))->toBeFalse();

    $cc->sent(Recoveries::packet(0, 0));
    $cc->sent(Recoveries::packet(1, 0, ackEliciting: false));

    expect($cc->bytesInFlight())->toBe(1_200)
        ->and($cc->canSend(10_800))->toBeTrue()
        ->and($cc->canSend(10_801))->toBeFalse();
});

it('grows the window by the bytes acknowledged in slow start', function (): void {
    $cc = new NewReno();
    $packets = array_map(static fn(int $n) => Recoveries::packet($n, 0), range(0, 9));
    array_walk($packets, $cc->sent(...));

    $cc->acked($packets);

    expect($cc->window())->toBe(24_000)
        ->and($cc->bytesInFlight())->toBe(0);
});

it('grows the window by the bytes acknowledged in slow start across several ACK frames', function (): void {
    $cc = new NewReno();
    $packets = array_map(static fn(int $n) => Recoveries::packet($n, 0), range(0, 9));
    array_walk($packets, $cc->sent(...));

    foreach (array_chunk($packets, 2) as $pair) {
        $cc->acked($pair);
    }

    expect($cc->window())->toBe(24_000)
        ->and($cc->bytesInFlight())->toBe(0);
});

it('does not grow a window the sender is not using', function (): void {
    $cc = new NewReno();
    for ($n = 0; $n < 20; ++$n) {
        $packet = Recoveries::packet($n, $n * 100);
        $cc->sent($packet);
        $cc->acked([$packet]);
    }

    expect($cc->window())->toBe(12_000);

    $full = array_map(static fn(int $n) => Recoveries::packet($n, 3_000), range(20, 29));
    array_walk($full, $cc->sent(...));
    $cc->acked($full);
    $lone = Recoveries::packet(30, 4_000);
    $cc->sent($lone);
    $cc->acked([$lone]);

    expect($cc->window())->toBe(24_000);
});

it('grows the window by one datagram per window acknowledged in congestion avoidance', function (): void {
    $cc = new NewReno();
    $first = Recoveries::packet(0, 0);
    $cc->sent($first);
    $cc->lost([$first], 100, false);

    expect($cc->window())->toBe(6_000);

    $packets = array_map(static fn(int $n) => Recoveries::packet($n, 200), range(1, 5));
    array_walk($packets, $cc->sent(...));
    $cc->acked($packets);

    expect($cc->window())->toBe(7_200);

    $packets = array_map(static fn(int $n) => Recoveries::packet($n, 300), range(6, 11));
    array_walk($packets, $cc->sent(...));
    $cc->acked(array_slice($packets, 0, 3));

    expect($cc->window())->toBe(7_200);

    $more = array_map(static fn(int $n) => Recoveries::packet($n, 400), range(12, 14));
    array_walk($more, $cc->sent(...));
    $cc->acked(array_slice($packets, 3));

    expect($cc->window())->toBe(8_400);
});

it('reduces the window once per recovery period, never below the minimum', function (): void {
    $cc = new NewReno();
    $packets = array_map(static fn(int $n) => Recoveries::packet($n, $n * 10), range(0, 9));
    array_walk($packets, $cc->sent(...));

    $cc->lost([$packets[0], $packets[1]], 100, false);

    expect($cc->window())->toBe(6_000)
        ->and($cc->bytesInFlight())->toBe(9_600);

    $cc->lost([$packets[2]], 150, false);
    $cc->acked([$packets[3], $packets[4]]);

    expect($cc->window())->toBe(6_000)
        ->and($cc->bytesInFlight())->toBe(6_000);

    $late = Recoveries::packet(10, 200);
    $cc->sent($late);
    $cc->lost([$late], 300, false);

    expect($cc->window())->toBe(3_000);

    $later = Recoveries::packet(11, 400);
    $cc->sent($later);
    $cc->lost([$later], 500, false);

    expect($cc->window())->toBe(2_400);
});

it('collapses to the minimum window on persistent congestion and leaves recovery', function (): void {
    $cc = new NewReno();
    $packets = array_map(static fn(int $n) => Recoveries::packet($n, 0), range(0, 9));
    array_walk($packets, $cc->sent(...));

    $cc->lost(array_slice($packets, 0, 3), 100, true);

    expect($cc->window())->toBe(2_400)
        ->and($cc->bytesInFlight())->toBe(8_400);

    $cc->acked([$packets[3]]);

    expect($cc->window())->toBe(3_600);
});

it('ignores packets that are not in flight', function (): void {
    $cc = new NewReno();
    $ackOnly = Recoveries::packet(0, 0, ackEliciting: false);
    $cc->sent($ackOnly);
    $cc->lost([$ackOnly], 100, false);
    $cc->acked([$ackOnly]);
    $cc->discard([$ackOnly]);

    expect($cc->window())->toBe(12_000)
        ->and($cc->bytesInFlight())->toBe(0);
});
