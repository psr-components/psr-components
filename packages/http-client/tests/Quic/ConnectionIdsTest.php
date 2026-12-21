<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\ConnectionIds;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Tests\Support\Quic\Cids;

it('sends with the initial peer connection ID until told otherwise', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));

    expect($ids->current())->toBe(Cids::cid(0));
    $ids->replaceInitial(Cids::cid(9));
    expect($ids->current())->toBe(Cids::cid(9));
});

it('keeps using the current ID when new ones are issued', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));

    expect($ids->add(Cids::frame(1)))->toBe([])
        ->and($ids->current())->toBe(Cids::cid(0));
});

it('accepts issued IDs up to the limit and rejects one more', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    foreach ([1, 2, 3] as $n) {
        $ids->add(Cids::frame($n));
    }

    expect(Cids::code(fn() => $ids->add(Cids::frame(4))))->toBe(TransportError::ConnectionIdLimitError->value);
});

it('honours a custom limit', function (): void {
    $ids = new ConnectionIds(Cids::cid(0), 2);
    $ids->add(Cids::frame(1));

    expect(Cids::code(fn() => $ids->add(Cids::frame(2))))->toBe(Cids::limit());
});

it('makes room by retiring IDs below retire_prior_to', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    foreach ([1, 2, 3] as $n) {
        $ids->add(Cids::frame($n));
    }

    $retired = $ids->add(Cids::frame(4, 2));

    expect($retired)->toEqual([new RetireConnectionId(0), new RetireConnectionId(1)])
        ->and($ids->current())->toBe(Cids::cid(2));
});

it('moves to the lowest unretired sequence when the current ID is retired', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(3));
    $ids->add(Cids::frame(2));

    $ids->add(Cids::frame(5, 3));

    expect($ids->current())->toBe(Cids::cid(3));
});

it('retires a sequence below the watermark at once and does not store it', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(5, 5));

    expect($ids->add(Cids::frame(2)))->toEqual([new RetireConnectionId(2)])
        ->and($ids->current())->toBe(Cids::cid(5))
        ->and($ids->resetToken(2))->toBeNull();
    foreach ([6, 7, 8] as $n) {
        $ids->add(Cids::frame($n));
    }
    expect($ids->resetToken(5))->toBe(Cids::token(5));
});

it('ignores an exact repeat of a stored frame', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(1));

    expect($ids->add(Cids::frame(1)))->toBe([])
        ->and($ids->resetToken(1))->toBe(Cids::token(1));
});

it('rejects a sequence reused with a different ID or token', function (NewConnectionId $frame): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(1));

    expect(Cids::code(fn() => $ids->add($frame)))->toBe(TransportError::ProtocolViolation->value);
})->with([
    'ID' => [new NewConnectionId(1, 0, str_repeat("\x77", 8), str_repeat("\x81", 16))],
    'token' => [new NewConnectionId(1, 0, str_repeat("\x01", 8), str_repeat("\x55", 16))],
]);

it('rejects an ID repeated under another sequence', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(1));

    expect(Cids::code(fn() => $ids->add(new NewConnectionId(2, 0, Cids::cid(1), Cids::token(2)))))
        ->toBe(TransportError::ProtocolViolation->value);
});

it('rejects NEW_CONNECTION_ID when the peer uses zero-length IDs', function (): void {
    $ids = new ConnectionIds('');

    expect(Cids::failure(fn() => $ids->add(Cids::frame(1)))?->getMessage())->toBeString()->not->toBe('')
        ->and(Cids::code(fn() => $ids->add(Cids::frame(1))))->toBe(TransportError::ProtocolViolation->value);
});

it('rejects NEW_CONNECTION_ID when the first server packet carries a zero-length source ID', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->replaceInitial('');

    expect(Cids::code(fn() => $ids->add(Cids::frame(1))))->toBe(TransportError::ProtocolViolation->value);
});

it('knows the sequence 0 reset token only after it is supplied', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));

    expect($ids->resetToken(0))->toBeNull();
    $ids->setInitialResetToken(Cids::token(0));
    expect($ids->resetToken(0))->toBe(Cids::token(0));
});

it('recognises a stateless reset only by a stored token at the tail', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->setInitialResetToken(Cids::token(0));
    $ids->add(Cids::frame(1));
    $random = new \Random\Randomizer(new \Random\Engine\Mt19937(7));

    $reset = $random->getBytes(5) . ' ' . $random->getBytes(20) . Cids::token(0);
    $forged = $random->getBytes(40) . Cids::token(7);

    expect($ids->isStatelessReset($reset))->toBeTrue()
        ->and($ids->isStatelessReset($random->getBytes(5) . Cids::token(0) . $random->getBytes(20)))->toBeFalse()
        ->and($ids->isStatelessReset($forged))->toBeFalse()
        ->and($ids->isStatelessReset($random->getBytes(64)))->toBeFalse();
});

it('needs at least 21 bytes to be a stateless reset', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->setInitialResetToken(Cids::token(0));

    expect($ids->isStatelessReset(Cids::token(0)))->toBeFalse()
        ->and($ids->isStatelessReset('abcd' . Cids::token(0)))->toBeFalse()
        ->and($ids->isStatelessReset('abcde' . Cids::token(0)))->toBeTrue();
});

it('forgets the token of a retired ID', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(1));
    $ids->add(Cids::frame(2, 2));

    expect($ids->isStatelessReset(str_repeat('x', 8) . Cids::token(1)))->toBeFalse()
        ->and($ids->isStatelessReset(str_repeat('x', 8) . Cids::token(2)))->toBeTrue();
});

it('retires a sequence once however often the server repeats it, before and after the retirement is acknowledged', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $first = $ids->add(Cids::frame(5, 5));
    $retired = $ids->add(Cids::frame(2));
    $repeated = $ids->add(Cids::frame(2));
    $ids->retirementAcked(2);
    $ids->retirementAcked(0);
    $ids->retirementAcked(2);
    $ids->retirementAcked(7);

    expect($first)->toEqual([new RetireConnectionId(0)])
        ->and($retired)->toEqual([new RetireConnectionId(2)])
        ->and($repeated)->toBe([])
        ->and($ids->add(Cids::frame(2)))->toBe([])
        ->and($ids->add(Cids::frame(0)))->toBe([])
        ->and($ids->add(Cids::frame(1)))->toEqual([new RetireConnectionId(1)]);
});

it('allows twice its limit of unacknowledged retirements and closes with CONNECTION_ID_LIMIT_ERROR past that', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(100, 100));

    foreach (range(1, 7) as $n) {
        $ids->add(Cids::frame($n));
    }

    $error = Cids::failure(static fn() => $ids->add(Cids::frame(8)));
    $acked = new ConnectionIds(Cids::cid(0));
    $acked->add(Cids::frame(100, 100));

    foreach (range(1, 7) as $n) {
        $acked->add(Cids::frame($n));
    }

    $acked->retirementAcked(4);

    expect($error?->getCode())->toBe(Cids::limit())
        ->and($error?->getMessage())->toBe('The server had this client retire more than 8 connection IDs without acknowledging the retirements; close the connection.')
        ->and($acked->add(Cids::frame(8)))->toEqual([new RetireConnectionId(8)])
        ->and(Cids::code(static fn() => $acked->add(Cids::frame(9))))->toBe(Cids::limit());
});

it('remembers twice its limit of acknowledged retirements above a sequence it never saw, then forgets the lowest', function (int $acknowledged, array $late): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(100, 100));
    $ids->retirementAcked(0);

    foreach (range(2, $acknowledged + 1) as $n) {
        $ids->add(Cids::frame($n));
        $ids->retirementAcked($n);
    }

    expect($ids->add(Cids::frame(1)))->toEqual($late)
        ->and($ids->add(Cids::frame(2)))->toBe([]);
})->with([
    'at twice the limit' => [8, [new RetireConnectionId(1)]],
    'past twice the limit' => [9, []],
]);

it('never moves the retirement floor backwards when a late acknowledgement is forgotten', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->add(Cids::frame(100, 100));
    $ids->retirementAcked(0);
    $ids->add(Cids::frame(1));

    foreach (range(2, 10) as $n) {
        $ids->add(Cids::frame($n));
        $ids->retirementAcked($n);
    }

    $ids->retirementAcked(1);
    $ids->add(Cids::frame(11));

    foreach (range(12, 19) as $n) {
        $ids->add(Cids::frame($n));
        $ids->retirementAcked($n);
    }

    expect($ids->add(Cids::frame(5)))->toBe([]);
});

it('checks only the reset token of the connection ID in use, never one of an ID it has not used', function (): void {
    $ids = new ConnectionIds(Cids::cid(0));
    $ids->setInitialResetToken(Cids::token(0));
    $ids->add(Cids::frame(1));
    $ids->add(Cids::frame(2));
    $before = [$ids->isStatelessReset(str_repeat('x', 8) . Cids::token(0)), $ids->isStatelessReset(str_repeat('x', 8) . Cids::token(1)), $ids->isStatelessReset(str_repeat('x', 8) . Cids::token(2))];
    $ids->add(Cids::frame(3, 1));

    expect($before)->toBe([true, false, false])
        ->and($ids->current())->toBe(Cids::cid(1))
        ->and($ids->isStatelessReset(str_repeat('x', 8) . Cids::token(0)))->toBeFalse()
        ->and($ids->isStatelessReset(str_repeat('x', 8) . Cids::token(1)))->toBeTrue()
        ->and($ids->isStatelessReset(str_repeat('x', 8) . Cids::token(2)))->toBeFalse()
        ->and($ids->isStatelessReset(str_repeat('x', 8) . Cids::token(3)))->toBeFalse();
});
