<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Role;
use PsrComponents\Http\Client\Internal\Quic\Php\Streams;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use RuntimeException;

final class ServerStreams
{
    private const array RETRANSMITTED = [ResetStream::class, StopSending::class, MaxData::class, MaxStreamData::class, MaxStreams::class, DataBlocked::class, StreamDataBlocked::class, StreamsBlocked::class, NewConnectionId::class];

    public readonly Streams $streams;

    public bool $reading = true;

    public bool $answerStop = true;

    /** @var array<int, string> */
    public array $data = [];

    /** @var array<int, true> */
    public array $finished = [];

    /** @var array<int, int> */
    public array $sentTo = [];

    /** @var list<object> */
    public array $controls = [];

    /** @var array<int, true> */
    private array $readable = [];

    /** @var array<int, array{string, bool}> */
    private array $writes = [];

    /** @var array<int, true> */
    private array $active = [];

    /** @var list<object> */
    private array $outbox = [];

    public function __construct(TransportParameters $local, TransportParameters $peer, private readonly bool $echo = true)
    {
        $this->streams = new Streams(Role::Server, $local, $peer);
    }

    public function openUnidirectional(string $payload, bool $fin): int
    {
        $id = $this->streams->openUnidirectional() ?? throw new RuntimeException('The test server may open no more unidirectional streams.');
        $this->write($id, $payload, $fin);

        return $id;
    }

    public function write(int $id, string $bytes, bool $fin): void
    {
        [$pending, $finish] = $this->writes[$id] ?? ['', false];
        $this->writes[$id] = [$pending . $bytes, $finish || $fin];
        $this->service();
    }

    public function reset(int $id, int $code): void
    {
        $frame = ($this->streams->send($id) ?? throw new RuntimeException('The stream is closed.'))->reset($code);
        unset($this->writes[$id]);

        if ($frame !== null) {
            $this->outbox[] = $frame;
        }
    }

    public function stop(int $id, int $code): void
    {
        $frame = ($this->streams->receive($id) ?? throw new RuntimeException('The stream is closed.'))->stop($code);

        if ($frame !== null) {
            $this->outbox[] = $frame;
        }
    }

    public function frame(object $frame): void
    {
        if ($frame instanceof Stream) {
            $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
        } elseif ($frame instanceof ResetStream) {
            $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
        } elseif ($frame instanceof StopSending && $this->answerStop) {
            $reset = $this->streams->send($frame->streamId)?->stopped($frame->errorCode);
            unset($this->writes[$frame->streamId]);

            if ($reset !== null) {
                $this->outbox[] = $reset;
            }
        } elseif ($frame instanceof MaxData) {
            $this->streams->maxData($frame);
        } elseif ($frame instanceof MaxStreamData) {
            $this->streams->send($frame->streamId)?->credit($frame->maximum);
        } elseif ($frame instanceof MaxStreams) {
            $this->streams->maxStreams($frame);
        }

        if (!$frame instanceof Stream && !$frame instanceof Padding && !$frame instanceof Ping) {
            $this->controls[] = $frame;
        }
    }

    public function service(): void
    {
        foreach ($this->streams->incoming() as $id) {
            $this->readable[$id] = true;
        }

        foreach ($this->reading ? array_keys($this->readable) : [] as $id) {
            $stream = $this->streams->receive($id);
            $reset = $stream?->resetCode() !== null;
            $bytes = $stream?->read() ?? '';
            $this->data[$id] = ($this->data[$id] ?? '') . $bytes;
            $done = $stream === null || $stream->finished();

            if ($done) {
                $this->finished[$id] = true;
                unset($this->readable[$id]);
            }

            if ($this->echo && ($id & 3) === 0 && !$reset && ($bytes !== '' || $done)) {
                [$pending, $finish] = $this->writes[$id] ?? ['', false];
                $this->writes[$id] = [$pending . $bytes, $finish || $done];
            }
        }

        foreach ($this->writes as $id => [$bytes, $fin]) {
            $stream = $this->streams->send($id);
            $accepted = $stream?->write($bytes, $fin) ?? \strlen($bytes);
            $this->active[$id] = true;

            if ($accepted === \strlen($bytes)) {
                unset($this->writes[$id]);
            } else {
                $this->writes[$id] = [substr($bytes, $accepted), $fin];
            }
        }

        array_push($this->outbox, ...$this->streams->updates(), ...$this->streams->blocked());
    }

    /**
     * @return list<object>
     */
    public function outbox(): array
    {
        $outbox = $this->outbox;
        $this->outbox = [];

        return $outbox;
    }

    public function next(int $room): ?Stream
    {
        foreach (array_keys($this->active) as $id) {
            unset($this->active[$id]);
            $frame = $this->streams->send($id)?->next($room);

            if ($frame !== null) {
                $this->active[$id] = true;
                $this->sentTo[$id] = max($this->sentTo[$id] ?? 0, $frame->offset + \strlen($frame->data));

                return $frame;
            }
        }

        return null;
    }

    public function acked(object $frame): void
    {
        if ($frame instanceof Stream) {
            $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
        } elseif ($frame instanceof ResetStream) {
            $this->streams->send($frame->streamId)?->resetAcknowledged();
        }
    }

    public function lost(object $frame): void
    {
        if ($frame instanceof Stream) {
            $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
            $this->active[$frame->streamId] = true;
        } elseif (\in_array($frame::class, self::RETRANSMITTED, true)) {
            $this->outbox[] = $frame;
        }
    }

    /**
     * @return list<object>
     */
    public function received(string $class): array
    {
        return array_values(array_filter($this->controls, static fn(object $frame): bool => $frame instanceof $class));
    }
}
