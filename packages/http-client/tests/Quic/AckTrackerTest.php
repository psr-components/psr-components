<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\AckTracker;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Tests\Support\Quic\AckTrackers;

it('has nothing to acknowledge before a packet arrives', function (): void {
    $tracker = new AckTracker();

    expect($tracker->frame(0, 3))->toBeNull()
        ->and($tracker->due(25_000_000))->toBeNull();
});

it('builds ranges for in order, reordered, duplicated and gapped arrivals', function (array $arrivals, array $ranges): void {
    $frame = AckTrackers::with($arrivals)->frame(0, 3);

    expect($frame)->toBeInstanceOf(Ack::class)
        ->and($frame->ranges)->toBe($ranges)
        ->and($frame->largest)->toBe($ranges[0][1]);
})->with([
    'in order' => [[0, 1, 2, 3], [[0, 3]]],
    'reordered' => [[3, 1, 2, 0], [[0, 3]]],
    'gapped' => [[0, 1, 4, 5, 9], [[9, 9], [4, 5], [0, 1]]],
    'gap filled later' => [[0, 2, 1], [[0, 2]]],
    'extends a range below' => [[5, 4, 3], [[3, 5]]],
    'joins two ranges' => [[0, 1, 3, 4, 2], [[0, 4]]],
    'between ranges' => [[0, 10, 5], [[10, 10], [5, 5], [0, 0]]],
    'duplicates' => [[2, 2, 3, 3, 2], [[2, 3]]],
]);

it('reports duplicates', function (): void {
    $tracker = new AckTracker();

    expect($tracker->received(7, true, 0))->toBeTrue()
        ->and($tracker->received(7, true, 1))->toBeFalse()
        ->and($tracker->received(8, false, 2))->toBeTrue()
        ->and($tracker->received(8, false, 3))->toBeFalse();
});

it('scales the ack delay by the exponent in microseconds', function (): void {
    $tracker = new AckTracker();
    $tracker->received(1, true, 1_000_000);
    $tracker->received(2, true, 2_000_000);

    expect($tracker->frame(2_000_000 + 8_000_000, 3)->delay)->toBe(1000)
        ->and($tracker->frame(2_000_000 + 8_000, 3)->delay)->toBe(1)
        ->and($tracker->frame(2_000_000 + 7_999, 3)->delay)->toBe(0)
        ->and($tracker->frame(2_000_000 + 8_000_000, 0)->delay)->toBe(8000)
        ->and($tracker->frame(0, 3)->delay)->toBe(0);
});

it('measures the delay from the largest packet received', function (): void {
    $tracker = new AckTracker();
    $tracker->received(5, true, 1_000_000);
    $tracker->received(4, true, 9_000_000);

    expect($tracker->frame(1_000_000 + 16_000, 3)->delay)->toBe(2);
});

it('reports how long the largest packet waited for its keys as the ack delay, less one millisecond, whenever the ACK is sent', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 6_000_000_000, 5_854_000_000);

    expect($tracker->frame(6_000_000_000, 0)->delay)->toBe(5_853_000)
        ->and($tracker->frame(6_004_700_000, 0)->delay)->toBe(5_853_000)
        ->and($tracker->frame(6_004_700_000, 3)->delay)->toBe(5_853_000 >> 3);
});

it('reports no ack delay for a packet that waited a millisecond or less for its keys', function (int $held, int $delay): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 1_000_000, $held);

    expect($tracker->frame(9_000_000, 0)->delay)->toBe($delay);
})->with([
    'just under a millisecond' => [999_999, 0],
    'a millisecond' => [1_000_000, 0],
    'a microsecond more' => [1_001_000, 1],
]);

it('measures the ack delay from arrival again once the largest packet is one that did not wait for keys', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 1_000_000_000, 500_000_000);
    $tracker->received(2, true, 1_000_000_000, 0);
    $tracker->received(1, true, 1_000_008_000, 700_000_000);

    expect($tracker->frame(1_000_016_000, 3)->delay)->toBe(2);
});

it('is due at the first unacknowledged packet plus max ack delay', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 100);

    expect($tracker->due(25_000_000))->toBe(100 + 25_000_000);
});

it('is due immediately after two ack eliciting packets', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 100);
    $tracker->received(1, true, 200);

    expect($tracker->due(25_000_000))->toBe(200);
});

it('is due immediately for an out of order packet', function (array $arrivals): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 10);
    $tracker->sent();
    foreach ($arrivals as $time => $number) {
        $tracker->received($number, true, $time);
    }

    expect($tracker->due(25_000_000))->toBe(array_key_last($arrivals));
})->with([
    'gap' => [[50 => 3]],
]);

it('is due immediately for a packet that arrives late', function (): void {
    $tracker = AckTrackers::with([0, 3], 10);
    $tracker->sent();
    $tracker->received(2, true, 50);

    expect($tracker->due(25_000_000))->toBe(50);
});

it('is not due for packets that are not ack eliciting', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, false, 0);
    $tracker->received(1, false, 1);
    $tracker->received(5, false, 2);

    expect($tracker->due(25_000_000))->toBeNull()
        ->and($tracker->frame(3, 3))->toBeInstanceOf(Ack::class);
});

it('is no longer due once an ACK is sent', function (): void {
    $tracker = AckTrackers::with([0, 1, 5]);
    $tracker->sent();

    expect($tracker->due(25_000_000))->toBeNull()
        ->and($tracker->frame(0, 3)->ranges)->toBe([[5, 5], [0, 1]]);

    $tracker->received(6, true, 500);

    expect($tracker->due(25_000_000))->toBe(500 + 25_000_000);
});

it('reports a packet that elicited no ACK only while the reported largest is at most max_ack_delay old or every ack-eliciting packet it covers is known acknowledged', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, true, 0);
    $tracker->sent();
    $tracker->received(1, false, 10_000_000);

    expect($tracker->unreported(35_000_000, 25_000_000))->toBeTrue()
        ->and($tracker->unreported(35_000_001, 25_000_000))->toBeFalse();

    $tracker->acknowledged(0);

    expect($tracker->unreported(1_000_000_000, 25_000_000))->toBeTrue();

    $tracker->sent();

    expect($tracker->unreported(1_000_000_000, 25_000_000))->toBeFalse();
});

it('reports packets that elicited no ACK however old they are when it has received no ack-eliciting packet', function (): void {
    $tracker = new AckTracker();
    $tracker->received(0, false, 0);
    $tracker->received(1, false, 1_000_000);

    expect($tracker->unreported(5_000_000_000, 0))->toBeTrue();
});

it('counts the acknowledgement of an ack-eliciting packet as unconfirmed until the peer has seen an ACK that covers it', function (): void {
    $tracker = new AckTracker();
    $empty = $tracker->unconfirmed();
    $tracker->received(0, false, 0);
    $ackOnly = $tracker->unconfirmed();
    $tracker->received(1, true, 0);
    $tracker->sent();
    $sent = $tracker->unconfirmed();
    $tracker->acknowledged(0);
    $below = $tracker->unconfirmed();
    $tracker->acknowledged(1);

    expect([$empty, $ackOnly, $sent, $below, $tracker->unconfirmed()])->toBe([false, false, true, true, false]);
});

it('keeps at most 64 ranges and drops the oldest', function (): void {
    $tracker = new AckTracker();
    for ($i = 0; $i < 64; ++$i) {
        $tracker->received($i * 2, false, 0);
    }

    expect($tracker->frame(0, 3)->ranges)->toHaveCount(64)
        ->and($tracker->frame(0, 3)->ranges[63])->toBe([0, 0]);

    $tracker->received(128, false, 0);
    $ranges = $tracker->frame(0, 3)->ranges;

    expect($ranges)->toHaveCount(64)
        ->and($ranges[0])->toBe([128, 128])
        ->and($ranges[63])->toBe([2, 2])
        ->and($tracker->received(0, true, 0))->toBeFalse();
});

it('prunes ranges the peer has seen', function (): void {
    $tracker = AckTrackers::with([0, 1, 2, 5, 6, 7, 10]);
    $tracker->acknowledged(6);

    expect($tracker->frame(0, 3)->ranges)->toBe([[10, 10], [7, 7]])
        ->and($tracker->received(5, true, 0))->toBeFalse()
        ->and($tracker->received(8, true, 0))->toBeTrue();

    $tracker->acknowledged(100);

    expect($tracker->frame(0, 3))->toBeNull();
});

it('ignores a prune below everything tracked', function (): void {
    $tracker = AckTrackers::with([4, 5]);
    $tracker->acknowledged(2);

    expect($tracker->frame(0, 3)->ranges)->toBe([[4, 5]]);
});
