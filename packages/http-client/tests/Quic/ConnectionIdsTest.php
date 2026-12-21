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

    $reset = $random->getBytes(5) . ' ' . $random->getBytes(20) . Cids::token(1);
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
