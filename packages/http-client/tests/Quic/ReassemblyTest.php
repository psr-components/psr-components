<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\Reassembly;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;

it('reads in order data as it arrives', function (): void {
    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $r->add(0, 'abc');

    expect($r->read())->toBe('abc')
        ->and($r->readOffset())->toBe(3)
        ->and($r->read())->toBe('')
        ->and($r->buffered())->toBe(0);

    $r->add(3, 'def');

    expect($r->read())->toBe('def')->and($r->readOffset())->toBe(6);
});

it('holds out of order data until the gap is filled', function (): void {
    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $r->add(5, 'fgh');

    expect($r->read())->toBe('')
        ->and($r->buffered())->toBe(3);

    $r->add(0, 'abcde');

    expect($r->read())->toBe('abcdefgh')->and($r->buffered())->toBe(0);
});

it('drops duplicates and bytes already read', function (): void {
    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $r->add(0, 'abcd');
    $r->read();
    $r->add(0, 'abcd');
    $r->add(2, 'cdef');
    $r->add(1, '');

    expect($r->buffered())->toBe(2)
        ->and($r->read())->toBe('ef');
});

it('keeps the first bytes when overlapping data differs', function (): void {
    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $r->add(2, 'CD');
    $r->add(0, 'abXYef');
    $r->add(3, 'zzzzzzz');

    expect($r->read())->toBe('abCDefzzzz');
});

it('fills a gap between two chunks', function (): void {
    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $r->add(0, 'aa');
    $r->add(6, 'cc');
    $r->add(1, 'bbbbbbb');

    expect($r->read())->toBe('aabbbbcc')->and($r->readOffset())->toBe(8);
});

it('reassembles random splits into the original bytes', function (int $seed): void {
    $rng = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
    $original = $rng->getBytes(5000);
    $chunks = [];
    for ($i = 0; $i < 120; ++$i) {
        $offset = $rng->getInt(0, 4999);
        $chunks[] = [$offset, substr($original, $offset, $rng->getInt(1, 400))];
    }
    for ($offset = 0; $offset < 5000; $offset += 700) {
        $chunks[] = [$offset, substr($original, $offset, 700)];
    }
    $chunks = $rng->shuffleArray($chunks);

    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $out = '';
    foreach ($chunks as [$offset, $data]) {
        $r->add($offset, $data);
        $out .= $r->read();
    }

    expect($out)->toBe($original)->and($r->buffered())->toBe(0);
})->with(range(1, 25));

it('accepts data ending exactly at the limit and rejects one byte past it', function (): void {
    $r = new Reassembly(65_536, TransportError::CryptoBufferExceeded);
    $r->add(0, str_repeat('a', 65_536));

    expect($r->buffered())->toBe(65_536);

    $r->add(65_536 - 1, 'a');

    try {
        $r->add(65_536, 'a');
        $this->fail('expected a ProtocolError');
    } catch (ProtocolError $e) {
        expect($e->getCode())->toBe(TransportError::CryptoBufferExceeded->value);
    }
});

it('measures the limit from the read offset', function (): void {
    $r = new Reassembly(10, TransportError::FlowControlError);
    $r->add(0, str_repeat('a', 10));
    $r->read();
    $r->add(10, str_repeat('b', 10));

    expect($r->buffered())->toBe(10)
        ->and(fn() => $r->add(15, str_repeat('c', 6)))->toThrow(ProtocolError::class)
        ->and(fn() => $r->add(100, 'x'))->toThrow(ProtocolError::class);
});

it('raises the error code it was given', function (): void {
    $r = new Reassembly(4, TransportError::FlowControlError);

    try {
        $r->add(0, 'abcde');
        $this->fail('expected a ProtocolError');
    } catch (ProtocolError $e) {
        expect($e->getCode())->toBe(0x03);
    }
});
