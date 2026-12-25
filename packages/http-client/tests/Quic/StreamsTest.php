<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\FlowCredit;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\Reassembly;
use PsrComponents\Http\Client\Internal\Quic\Php\ReceiveStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Role;
use PsrComponents\Http\Client\Internal\Quic\Php\SendStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Streams;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Tests\Support\Quic\StreamPeers;

it('numbers streams as RFC 9000 section 2.1 assigns them', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $server = new Streams(Role::Server, StreamPeers::params(), StreamPeers::params());

    expect([$client->openBidirectional(), $client->openBidirectional(), $client->openBidirectional()])->toBe([0, 4, 8])
        ->and([$client->openUnidirectional(), $client->openUnidirectional()])->toBe([2, 6])
        ->and([$server->openBidirectional(), $server->openBidirectional()])->toBe([1, 5])
        ->and([$server->openUnidirectional(), $server->openUnidirectional()])->toBe([3, 7]);
});

it('opens no stream past the peer limit until MAX_STREAMS raises it', function (): void {
    $client = StreamPeers::client(StreamPeers::params(streams: 2));

    expect($client->openBidirectional())->toBe(0)
        ->and($client->openBidirectional())->toBe(4)
        ->and($client->openBidirectional())->toBeNull()
        ->and($client->openUnidirectional())->toBe(2)
        ->and($client->openUnidirectional())->toBe(6)
        ->and($client->openUnidirectional())->toBeNull()
        ->and($client->blocked())->toEqual([new StreamsBlocked(2, true), new StreamsBlocked(2, false)])
        ->and($client->blocked())->toBe([]);

    $client->maxStreams(new MaxStreams(1, true));
    $client->maxStreams(new MaxStreams(3, true));

    expect($client->openBidirectional())->toBe(8)
        ->and($client->openBidirectional())->toBeNull()
        ->and($client->openUnidirectional())->toBeNull()
        ->and($client->blocked())->toEqual([new StreamsBlocked(3, true)]);

    $client->maxStreams(new MaxStreams(4, false));

    expect($client->openUnidirectional())->toBe(10);
});

it('closes with the RFC 9000 error for a stream frame the peer may not send', function (Closure $abuse, TransportError $error): void {
    $client = StreamPeers::client(StreamPeers::params());
    $client->openBidirectional();
    $client->openUnidirectional();

    expect(StreamPeers::error(static fn() => $abuse($client))->getCode())->toBe($error->value);
})->with([
    'STREAM on a stream we only send on' => [static fn(Streams $s) => $s->receive(2), TransportError::StreamStateError],
    'STREAM on our unidirectional stream not yet opened' => [static fn(Streams $s) => $s->receive(6), TransportError::StreamStateError],
    'STREAM on our bidirectional stream not yet opened' => [static fn(Streams $s) => $s->receive(4), TransportError::StreamStateError],
    'MAX_STREAM_DATA on our stream not yet opened' => [static fn(Streams $s) => $s->send(8), TransportError::StreamStateError],
    'MAX_STREAM_DATA or STOP_SENDING on a stream we only receive on' => [static fn(Streams $s) => $s->send(3), TransportError::StreamStateError],
    'a peer bidirectional stream beyond our limit of zero' => [static fn(Streams $s) => $s->receive(1), TransportError::StreamLimitError],
    'STOP_SENDING on a peer bidirectional stream beyond our limit' => [static fn(Streams $s) => $s->send(1), TransportError::StreamLimitError],
    'a peer unidirectional stream one past our limit of 16' => [static fn(Streams $s) => $s->receive(16 << 2 | 3), TransportError::StreamLimitError],
]);

it('accepts the last peer stream our limit allows', function (): void {
    $client = StreamPeers::client(StreamPeers::params());

    expect($client->receive(15 << 2 | 3))->toBeInstanceOf(ReceiveStream::class)
        ->and($client->incoming())->toHaveCount(16);
});

it('implicitly opens lower numbered peer streams of the same type', function (): void {
    $client = StreamPeers::client(StreamPeers::params());

    expect($client->receive(11)?->id)->toBe(11)
        ->and($client->incoming())->toBe([3, 7, 11])
        ->and($client->incoming())->toBe([])
        ->and($client->receive(7)?->id)->toBe(7)
        ->and($client->incoming())->toBe([]);

    $server = new Streams(Role::Server, StreamPeers::params(), TransportParameters::client('client01'));

    expect($server->send(8)?->id)->toBe(8)
        ->and($server->receive(2)?->id)->toBe(2)
        ->and($server->incoming())->toBe([0, 4, 8, 2])
        ->and($server->receive(4)?->id)->toBe(4)
        ->and($server->incoming())->toBe([]);
});

it('closes with FINAL_SIZE_ERROR when the peer breaks the final size rules', function (Closure $abuse): void {
    $stream = new ReceiveStream(3, 1000);

    expect(StreamPeers::error(static fn() => $abuse($stream))->getCode())->toBe(TransportError::FinalSizeError->value);
})->with([
    'data past a FIN' => [static function (ReceiveStream $r): void {
        $r->data(new Stream(3, 0, 'abcd', true));
        $r->data(new Stream(3, 4, 'e', false));
    }],
    'a FIN that raises the final size' => [static function (ReceiveStream $r): void {
        $r->data(new Stream(3, 0, 'abcd', true));
        $r->data(new Stream(3, 0, 'abcde', true));
    }],
    'a FIN that lowers the final size' => [static function (ReceiveStream $r): void {
        $r->data(new Stream(3, 0, 'abcd', true));
        $r->data(new Stream(3, 0, 'abc', true));
    }],
    'a FIN below data already received' => [static function (ReceiveStream $r): void {
        $r->data(new Stream(3, 10, 'xx', false));
        $r->data(new Stream(3, 0, 'abc', true));
    }],
    'a reset that changes the final size' => [static function (ReceiveStream $r): void {
        $r->data(new Stream(3, 0, 'abcd', true));
        $r->reset(new ResetStream(3, 0, 5));
    }],
    'a reset below data already received' => [static function (ReceiveStream $r): void {
        $r->data(new Stream(3, 10, 'xx', false));
        $r->reset(new ResetStream(3, 0, 5));
    }],
    'data past the final size of a reset' => [static function (ReceiveStream $r): void {
        $r->reset(new ResetStream(3, 0, 5));
        $r->data(new Stream(3, 5, 'x', false));
    }],
]);

it('accepts repeated data and a repeated final size', function (): void {
    $stream = new ReceiveStream(3, 1000);

    expect($stream->data(new Stream(3, 0, 'abcd', true)))->toBe(4)
        ->and($stream->data(new Stream(3, 0, 'abcd', true)))->toBe(0)
        ->and($stream->data(new Stream(3, 1, 'bc', false)))->toBe(0)
        ->and($stream->finished())->toBeFalse()
        ->and($stream->read())->toBe('abcd')
        ->and($stream->finished())->toBeTrue()
        ->and($stream->update())->toBeNull();
});

it('closes with FLOW_CONTROL_ERROR when the peer writes past our stream window', function (): void {
    $stream = new ReceiveStream(3, 1000);
    $stream->data(new Stream(3, 0, str_repeat('a', 1000), false));

    expect(StreamPeers::error(static fn() => $stream->data(new Stream(3, 1000, 'a', false)))->getCode())->toBe(TransportError::FlowControlError->value)
        ->and(StreamPeers::error(static fn() => $stream->data(new Stream(3, 1001, '', true)))->getCode())->toBe(TransportError::FlowControlError->value)
        ->and(StreamPeers::error(static fn() => new ReceiveStream(3, 1000)->reset(new ResetStream(3, 0, 1001)))->getCode())->toBe(TransportError::FlowControlError->value);
});

it('never advertises more than what was read plus the window', function (): void {
    $stream = new ReceiveStream(3, 1000);
    $stream->data(new Stream(3, 0, str_repeat('a', 1000), false));

    expect($stream->update())->toBeNull()
        ->and($stream->consumed())->toBe(0);

    $stream = new ReceiveStream(3, 1000);
    $stream->data(new Stream(3, 0, str_repeat('a', 499), false));
    $stream->read();

    expect($stream->update())->toBeNull();

    $stream->data(new Stream(3, 499, 'b', false));
    $stream->read();

    expect($stream->update())->toEqual(new MaxStreamData(3, 1500))
        ->and($stream->update())->toBeNull()
        ->and($stream->data(new Stream(3, 500, str_repeat('c', 1000), false)))->toBe(1000)
        ->and(StreamPeers::error(static fn() => $stream->data(new Stream(3, 1500, 'd', false)))->getCode())->toBe(TransportError::FlowControlError->value);
});

it('keeps MAX_DATA and MAX_STREAM_DATA still while the application reads nothing', function (): void {
    $client = new Streams(Role::Client, StreamPeers::params(data: 3000, streamData: 2000), StreamPeers::params());
    $first = $client->receive(3) ?? throw new LogicException();
    $second = $client->receive(7) ?? throw new LogicException();
    $client->connectionData($first->data(new Stream(3, 0, str_repeat('a', 2000), false)));
    $client->connectionData($second->data(new Stream(7, 0, str_repeat('b', 1000), false)));

    expect($client->updates())->toBe([])
        ->and(StreamPeers::error(static fn() => $client->connectionData($second->data(new Stream(7, 1000, 'b', false))))->getCode())->toBe(TransportError::FlowControlError->value)
        ->and($first->read())->toBe(str_repeat('a', 2000))
        ->and($client->updates())->toEqual([new MaxStreamData(3, 4000), new MaxData(5000)])
        ->and($client->updates())->toBe([]);
});

it('limits a writer by stream and connection credit and resumes when either rises', function (): void {
    $client = StreamPeers::client(StreamPeers::params(data: 3000, streamData: 2000));
    $first = $client->send($client->openBidirectional() ?? 0) ?? throw new LogicException();
    $second = $client->send($client->openUnidirectional() ?? 0) ?? throw new LogicException();

    expect($first->write(str_repeat('a', 2500), false))->toBe(2000)
        ->and($client->blocked())->toEqual([new StreamDataBlocked(0, 2000)])
        ->and($second->write(str_repeat('b', 1500), false))->toBe(1000)
        ->and($client->blocked())->toEqual([new DataBlocked(3000)])
        ->and($client->blocked())->toBe([]);

    $client->send(0)?->credit(4000);

    expect($first->write('a', false))->toBe(0)
        ->and($client->blocked())->toBe([]);

    $client->maxData(new MaxData(2000));
    $client->maxData(new MaxData(4000));

    expect($first->write(str_repeat('a', 500), false))->toBe(500)
        ->and($second->write(str_repeat('b', 600), false))->toBe(500)
        ->and($client->blocked())->toEqual([new DataBlocked(4000)])
        ->and($second->write('', true))->toBe(0);

    $frames = [];
    while (($frame = $first->next(1000)) !== null) {
        $frames[] = $frame;
    }

    expect(implode('', array_map(static fn(Stream $f): string => $f->data, $frames)))->toBe(str_repeat('a', 2500))
        ->and($second->next(5000))->toEqual(new Stream(2, 0, str_repeat('b', 1500), true));
});

it('reports a stream as blocked once per limit', function (): void {
    $stream = new SendStream(4, 10, new FlowCredit(1000));

    expect($stream->write(str_repeat('a', 10), false))->toBe(10)
        ->and($stream->blocked())->toBeNull()
        ->and($stream->write('a', false))->toBe(0)
        ->and($stream->blocked())->toEqual(new StreamDataBlocked(4, 10))
        ->and($stream->write('a', false))->toBe(0)
        ->and($stream->blocked())->toBeNull();

    $stream->credit(5);
    $stream->credit(20);

    expect($stream->blocked())->toBeNull()
        ->and($stream->write(str_repeat('a', 11), false))->toBe(10)
        ->and($stream->blocked())->toEqual(new StreamDataBlocked(4, 20));
});

it('delivers a 1 MiB body intact when frames are lost, duplicated and reordered', function (int $seed, bool $clientSends): void {
    $random = new Random\Randomizer(new Random\Engine\Mt19937($seed));
    $payload = $random->getBytes(1 << 20);
    $serverParams = StreamPeers::params(data: 262_144, streamData: 65_536, streams: 4);
    $client = StreamPeers::client($serverParams);
    $server = new Streams(Role::Server, $serverParams, TransportParameters::client('client01'));
    [$sender, $receiver] = $clientSends ? [$client, $server] : [$server, $client];
    $id = $clientSends ? $client->openBidirectional() : $server->openUnidirectional();

    [$received, $losses] = StreamPeers::transfer($sender, $id ?? -1, $receiver, $payload, $random, 0.2);
    $send = $sender->send($id ?? -1);

    expect($received)->toBe($payload)
        ->and($losses)->toBeGreaterThan(100)
        ->and($send?->buffered())->toBe(0)
        ->and($send?->done())->toBeTrue();
})->with([1, 2, 3])->with(['client to server on a bidirectional stream' => true, 'server to client on a unidirectional stream' => false]);

it('retransmits lost ranges before new data', function (): void {
    $stream = new SendStream(0, 10_000, new FlowCredit(10_000));
    $stream->write(str_repeat('a', 1000) . str_repeat('b', 1000) . str_repeat('c', 1000), false);
    $stream->next(1000);
    $stream->next(1000);
    $stream->lost(1000, 1000, false);

    expect($stream->next(0))->toBeNull()
        ->and($stream->next(600))->toEqual(new Stream(0, 1000, str_repeat('b', 600), false))
        ->and($stream->next(1000))->toEqual(new Stream(0, 1600, str_repeat('b', 400), false))
        ->and($stream->next(1000))->toEqual(new Stream(0, 2000, str_repeat('c', 1000), false))
        ->and($stream->next(1000))->toBeNull();
});

it('retransmits only the parts of a lost range not yet acknowledged', function (): void {
    $stream = new SendStream(0, 10_000, new FlowCredit(10_000));
    $stream->write(str_repeat('a', 1000) . str_repeat('b', 1000) . str_repeat('c', 1000), false);
    $stream->next(3000);
    $stream->acked(1000, 1000, false);
    $stream->acked(0, 500, false);
    $stream->lost(0, 3000, false);
    $stream->lost(0, 400, false);
    $stream->acked(2500, 100, false);

    expect($stream->next(5000))->toEqual(new Stream(0, 500, str_repeat('a', 500), false))
        ->and($stream->next(5000))->toEqual(new Stream(0, 2000, str_repeat('c', 500), false))
        ->and($stream->next(5000))->toEqual(new Stream(0, 2600, str_repeat('c', 400), false))
        ->and($stream->next(5000))->toBeNull();
});

it('keeps no more than twice the unacknowledged bytes buffered', function (): void {
    $stream = new SendStream(0, 1 << 20, new FlowCredit(1 << 20));
    $stream->write(str_repeat('x', 100_000), false);
    while ($stream->next(1000) !== null) {
    }

    $stream->acked(50_000, 1000, false);
    expect($stream->buffered())->toBe(100_000);

    for ($offset = 0; $offset < 100_000; $offset += 1000) {
        $stream->acked($offset, 1000, false);
        $floor = max($offset + 1000, $offset === 49_000 ? 51_000 : 0);
        expect($stream->buffered())->toBeLessThanOrEqual(2 * (100_000 - $floor));
    }

    expect($stream->buffered())->toBe(0)
        ->and($stream->done())->toBeFalse();
});

it('sends, loses and acknowledges a FIN', function (): void {
    $stream = new SendStream(0, 100, new FlowCredit(100));
    $stream->write('abc', false);

    expect($stream->next(100))->toEqual(new Stream(0, 0, 'abc', false))
        ->and($stream->next(100))->toBeNull()
        ->and($stream->write('', true))->toBe(0)
        ->and($stream->next(100))->toEqual(new Stream(0, 3, '', true))
        ->and($stream->next(100))->toBeNull();

    $stream->lost(3, 0, true);

    expect($stream->next(100))->toEqual(new Stream(0, 3, '', true))
        ->and($stream->next(100))->toBeNull();

    $stream->lost(0, 3, false);
    $stream->acked(3, 0, true);
    $stream->lost(3, 0, true);

    expect($stream->done())->toBeFalse()
        ->and($stream->next(100))->toEqual(new Stream(0, 0, 'abc', true))
        ->and($stream->next(100))->toBeNull();

    $stream->acked(0, 3, true);

    expect($stream->done())->toBeTrue()
        ->and($stream->buffered())->toBe(0)
        ->and($stream->stopped(9))->toBeNull()
        ->and(static fn() => $stream->write('d', false))->toThrow(LogicException::class, 'Stream 0 is already finished');
});

it('applies a FIN only when every byte is accepted', function (): void {
    $stream = new SendStream(0, 2, new FlowCredit(100));

    expect($stream->write('abc', true))->toBe(2)
        ->and($stream->next(100))->toEqual(new Stream(0, 0, 'ab', false));

    $stream->credit(3);

    expect($stream->write('c', true))->toBe(1)
        ->and($stream->next(100))->toEqual(new Stream(0, 2, 'c', true));
});

it('resets a stream we send on and drops its buffer', function (): void {
    $connection = new FlowCredit(10_000);
    $stream = new SendStream(4, 10, $connection);
    $stream->write(str_repeat('a', 20), false);
    $stream->next(4);
    $stream->lost(0, 4, false);

    expect($stream->reset(7))->toEqual(new ResetStream(4, 7, 10))
        ->and($stream->reset(9))->toEqual(new ResetStream(4, 7, 10))
        ->and($stream->next(100))->toBeNull()
        ->and($stream->buffered())->toBe(0)
        ->and($stream->write('a', false))->toBe(0)
        ->and($stream->blocked())->toBeNull()
        ->and($stream->done())->toBeFalse()
        ->and($connection->used())->toBe(10);

    $stream->lost(0, 4, true);
    $stream->acked(0, 4, true);
    $stream->resetAcknowledged();

    expect($stream->next(100))->toBeNull()
        ->and($stream->done())->toBeTrue();
});

it('sends no RESET_STREAM for a stream the peer has acknowledged every byte and the FIN of', function (): void {
    $stream = new SendStream(4, 100, new FlowCredit(10_000));
    $stream->write('abc', true);
    $stream->next(100);
    $stream->acked(0, 3, true);

    expect($stream->reset(7))->toBeNull()
        ->and($stream->stopped(7))->toBeNull()
        ->and($stream->lostReset())->toBeNull()
        ->and($stream->done())->toBeTrue();
});

it('stops a stream the peer reset without sending STOP_SENDING, and releases it', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'abc', false)) + $stream->reset(new ResetStream(3, 0x10d, 6)));

    expect($stream->stop(0x10c))->toBeNull()
        ->and($stream->lostStop())->toBeNull()
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull();
});

it('answers STOP_SENDING with a RESET_STREAM carrying its code', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $id = $client->openBidirectional() ?? -1;
    $stream = $client->send($id) ?? throw new LogicException();
    $stream->write('hello', false);

    expect($client->send($id)?->stopped(0x10c))->toEqual(new ResetStream(0, 0x10c, 5))
        ->and($stream->stopped(0x10c))->toBeNull();
});

it('sends STOP_SENDING, then discards and credits whatever the peer still sends', function (): void {
    $client = new Streams(Role::Client, StreamPeers::params(data: 4000, streamData: 2000), StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'abc', false)));

    expect($stream->stop(0x10b))->toEqual(new StopSending(3, 0x10b))
        ->and($stream->read())->toBe('');

    $client->connectionData($stream->data(new Stream(3, 3, str_repeat('d', 1997), false)));

    expect($stream->read())->toBe('')
        ->and($stream->finished())->toBeFalse()
        ->and($stream->consumed())->toBe(2000)
        ->and($client->updates())->toEqual([new MaxStreamData(3, 4000), new MaxData(6000)]);

    $client->connectionData($stream->reset(new ResetStream(3, 0x10c, 2500)));

    expect($stream->finished())->toBeTrue()
        ->and($stream->resetCode())->toBe(0x10c)
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull();
});

it('sends STOP_SENDING once however often the application stops the stream', function (): void {
    $stream = new ReceiveStream(3, 1000);
    $stream->data(new Stream(3, 0, 'abc', false));

    expect($stream->stop(0x10b))->toEqual(new StopSending(3, 0x10b))
        ->and($stream->stop(0x10c))->toBeNull()
        ->and($stream->read())->toBe('');
});

it('finishes and releases a stopped stream as soon as the peer resets it, with gaps outstanding', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'ab', false)));
    $client->connectionData($stream->data(new Stream(3, 6, 'gh', false)));
    $stop = $stream->stop(0x10b);

    expect($stop)->toEqual(new StopSending(3, 0x10b))
        ->and($stream->finished())->toBeFalse()
        ->and($stream->done())->toBeFalse()
        ->and($stream->lostStop())->toEqual(new StopSending(3, 0x10b));

    $client->connectionData($stream->reset(new ResetStream(3, 0x10c, 10)));

    expect($stream->finished())->toBeTrue()
        ->and($stream->done())->toBeTrue()
        ->and($stream->lostStop())->toBeNull()
        ->and($stream->consumed())->toBe(10)
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull();
});

it('finishes a stopped stream as soon as its final size is known, and keeps it and its STOP_SENDING until that is acknowledged while bytes below the final size are missing', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'ab', false)));
    $client->connectionData($stream->data(new Stream(3, 6, 'gh', false)));
    $stream->stop(0x10b);
    $client->connectionData($stream->data(new Stream(3, 9, 'j', true)));

    expect($stream->finished())->toBeTrue()
        ->and($stream->done())->toBeFalse()
        ->and($stream->lostStop())->toEqual(new StopSending(3, 0x10b))
        ->and($stream->consumed())->toBe(10)
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBe($stream);

    $stream->stopAcknowledged();

    expect($stream->done())->toBeTrue()
        ->and($stream->lostStop())->toBeNull()
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull();
});

it('releases a stopped stream without an acknowledgement once every byte below its final size has arrived in order', function (Closure $before): void {
    $client = StreamPeers::client(StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'ab', false)));
    $before($stream);
    $stream->stop(0x10b);
    $client->connectionData($stream->data(new Stream(3, 2, 'cdef', false)));

    expect($stream->lostStop())->toEqual(new StopSending(3, 0x10b));

    $client->connectionData($stream->data(new Stream(3, 4, 'efghij', true)));

    expect($stream->finished())->toBeTrue()
        ->and($stream->done())->toBeTrue()
        ->and($stream->lostStop())->toBeNull()
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull();
})->with([
    'nothing read before the stop' => [static fn(ReceiveStream $stream): null => null],
    'the first bytes read before the stop' => [static fn(ReceiveStream $stream): string => $stream->read()],
]);

it('takes 5,000 separate fragments on a stopped stream without an error', function (bool $buffered): void {
    $stream = new ReceiveStream(3, 20_000);

    if ($buffered) {
        $stream->data(new Stream(3, 0, 'ab', false));
        $stream->read();

        for ($i = 0; $i < Reassembly::MAX_SEGMENTS; ++$i) {
            $stream->data(new Stream(3, 2 * $i + 3, 'x', false));
        }
    }

    expect($stream->stop(0x10b))->toEqual(new StopSending(3, 0x10b));

    for ($i = 0; $i < 5_000; ++$i) {
        $stream->data(new Stream(3, 2 * $i + 1, 'x', false));
    }

    expect($stream->finished())->toBeFalse()
        ->and($stream->consumed())->toBe(10_000)
        ->and($stream->read())->toBe('');
})->with([
    'stopped before any data' => [false],
    'stopped holding a read prefix and as many fragments as it buffers' => [true],
]);

it('returns connection credit for a stopped stream up to its highest offset, once, whatever the peer retransmits', function (): void {
    $client = new Streams(Role::Client, StreamPeers::params(data: 4000, streamData: 2000), StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'abc', false)));
    $stream->stop(0x10b);
    $client->connectionData($stream->data(new Stream(3, 1000, str_repeat('d', 1000), false)));

    expect($client->updates())->toEqual([new MaxStreamData(3, 4000), new MaxData(6000)]);

    $grown = $stream->data(new Stream(3, 0, 'abc', false)) + $stream->data(new Stream(3, 500, str_repeat('r', 400), false)) + $stream->data(new Stream(3, 1000, str_repeat('d', 1000), true));
    $client->connectionData($grown);

    expect($grown)->toBe(0)
        ->and($stream->consumed())->toBe(2000)
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBe($stream);

    $stream->stopAcknowledged();

    expect($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull()
        ->and($client->updates())->toBe([]);
});

it('still closes with FINAL_SIZE_ERROR when a stopped stream is given a final size below data it received', function (Closure $end): void {
    $stream = new ReceiveStream(3, 1000);
    $stream->data(new Stream(3, 8, 'ij', false));
    $stream->stop(0x10b);
    $error = StreamPeers::error(static fn(): int => $end($stream));

    expect($error->getCode())->toBe(TransportError::FinalSizeError->value)
        ->and($error->getMessage())->toContain('final size to 5 after sending data up to 10');
})->with([
    'a FIN' => [static fn(ReceiveStream $stream): int => $stream->data(new Stream(3, 4, 'e', true))],
    'a RESET_STREAM' => [static fn(ReceiveStream $stream): int => $stream->reset(new ResetStream(3, 0x10c, 5))],
]);

it('keeps under 256 KiB for 50 stopped streams that each received 4,000 separate fragments and no final size', function (): void {
    $streams = [];
    gc_collect_cycles();
    $before = memory_get_usage();

    for ($s = 0; $s < 50; ++$s) {
        $id = 4 * $s + 3;
        $stream = new ReceiveStream($id, 20_000);

        for ($i = 0; $i < 4_000; ++$i) {
            $stream->data(new Stream($id, 2 * $i + 1, 'x', false));
        }

        $stream->stop(0x10b);
        $streams[] = $stream;
    }

    gc_collect_cycles();

    expect(memory_get_usage() - $before)->toBeLessThan(1 << 18)
        ->and($streams)->toHaveCount(50);
});

it('surfaces a RESET_STREAM and releases the stream once the application has read it', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $stream = $client->receive(3) ?? throw new LogicException();
    $client->connectionData($stream->data(new Stream(3, 0, 'abc', false)));

    expect($stream->reset(new ResetStream(3, 0x10c, 10)))->toBe(7)
        ->and($stream->reset(new ResetStream(3, 0x10d, 10)))->toBe(0)
        ->and($stream->resetCode())->toBe(0x10c)
        ->and($stream->finished())->toBeTrue()
        ->and($stream->consumed())->toBe(10)
        ->and($stream->update())->toBeNull()
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBe($stream)
        ->and($stream->read())->toBe('')
        ->and($client->updates())->toBe([])
        ->and($client->receive(3))->toBeNull();
});

it('ignores a RESET_STREAM once the application has read through the FIN', function (): void {
    $stream = new ReceiveStream(3, 1000);
    $stream->data(new Stream(3, 0, 'abc', true));
    $stream->read();

    expect($stream->reset(new ResetStream(3, 0x10c, 3)))->toBe(0)
        ->and($stream->resetCode())->toBeNull()
        ->and($stream->finished())->toBeTrue();
});

it('raises MAX_STREAMS as the application consumes peer streams', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $streams = [];
    for ($index = 0; $index < 16; ++$index) {
        $id = $index << 2 | 3;
        $streams[$id] = $client->receive($id) ?? throw new LogicException();
        $client->connectionData($streams[$id]->data(new Stream($id, 0, 'x', true)));
    }

    foreach (array_slice($streams, 0, 7, true) as $stream) {
        $stream->read();
    }

    expect($client->updates())->toBe([])
        ->and(StreamPeers::error(static fn() => $client->receive(16 << 2 | 3))->getCode())->toBe(TransportError::StreamLimitError->value);

    $streams[7 << 2 | 3]->read();

    expect($client->updates())->toEqual([new MaxStreams(24, false)])
        ->and($client->receive(3))->toBeNull()
        ->and($client->receive(23 << 2 | 3)?->id)->toBe(23 << 2 | 3)
        ->and(StreamPeers::error(static fn() => $client->receive(24 << 2 | 3))->getCode())->toBe(TransportError::StreamLimitError->value);
});

it('releases our streams once both directions are done', function (): void {
    $client = StreamPeers::client(StreamPeers::params());
    $uni = $client->openUnidirectional() ?? -1;
    $bidi = $client->openBidirectional() ?? -1;
    $client->send($uni)?->write('a', true);
    $client->send($bidi)?->write('b', true);
    foreach ([$uni, $bidi] as $id) {
        $frame = $client->send($id)?->next(100);
        $client->send($id)?->acked(0, 1, $frame?->fin ?? false);
    }

    expect($client->updates())->toBe([])
        ->and($client->send($uni))->toBeNull()
        ->and($client->send($bidi))->toBeInstanceOf(SendStream::class);

    $receive = $client->receive($bidi) ?? throw new LogicException();
    $client->connectionData($receive->data(new Stream($bidi, 0, 'reply', true)));
    $receive->read();

    expect($client->updates())->toBe([])
        ->and($client->send($bidi))->toBeNull()
        ->and($client->receive($bidi))->toBeNull()
        ->and($client->openBidirectional())->toBe(4);
});

it('takes each stream credit and window from the transport parameter RFC 9000 section 18.2 names', function (): void {
    $peer = new TransportParameters(initialMaxData: 1000, initialMaxStreamDataBidiLocal: 11, initialMaxStreamDataBidiRemote: 12, initialMaxStreamDataUni: 13, initialMaxStreamsBidi: 1, initialMaxStreamsUni: 1);
    $local = new TransportParameters(initialMaxData: 1000, initialMaxStreamDataBidiLocal: 21, initialMaxStreamDataBidiRemote: 22, initialMaxStreamDataUni: 23, initialMaxStreamsBidi: 1, initialMaxStreamsUni: 1);
    $client = new Streams(Role::Client, $local, $peer);
    $client->openBidirectional();
    $client->openUnidirectional();
    $writes = static fn(int $id): int => $client->send($id)?->write(str_repeat('a', 100), false) ?? -1;
    $accepts = static function (int $id, int $bytes) use ($client): bool {
        $stream = $client->receive($id) ?? throw new LogicException();

        try {
            $stream->data(new Stream($id, 0, str_repeat('a', $bytes), false));

            return true;
        } catch (ProtocolError) {
            return false;
        }
    };

    expect($writes(0))->toBe(12)
        ->and($writes(2))->toBe(13)
        ->and($writes(1))->toBe(11)
        ->and($accepts(0, 21))->toBeTrue()
        ->and($accepts(0, 22))->toBeFalse()
        ->and($accepts(1, 22))->toBeTrue()
        ->and($accepts(1, 23))->toBeFalse()
        ->and($accepts(3, 23))->toBeTrue()
        ->and($accepts(3, 24))->toBeFalse();
});
