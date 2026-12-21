<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use LogicException;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Internal\Tls13\Completed;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
use PsrComponents\Http\Client\Internal\Tls13\Send;

/**
 * @internal
 */
final class Core
{
    private const int DEFAULT_MAX_ACK_DELAY_NS = 25_000_000;

    private const int MAX_REASON_LENGTH = 256;

    private const int CRYPTO_FRAME_TYPE = 0x06;

    private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;

    private readonly Recovery $recovery;

    private readonly Assembler $assembler;

    private readonly ConnectionIds $cids;

    /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
    private readonly array $spaces;

    private string $token = '';

    private ?string $serverScid = null;

    private ?string $retryScid = null;

    private bool $confirmed = false;

    private string $alpn = '';

    private ?TransportParameters $peer = null;

    private ?Failure $failure = null;

    private ?ConnectionClose $close = null;

    private ?PacketSpace $closeSpace = null;

    private Streams $streams;

    /** @var array<int, true> */
    private array $active = [];

    /** @var array<int, int> */
    private array $stops = [];

    private int $losses = 0;

    public function __construct(
        private readonly ClientHandshake $tls,
        private readonly TransportParameters $local,
        private readonly string $originalDcid,
        private readonly string $scid,
    ) {
        $cc = new NewReno();
        $this->recovery = new Recovery(new Rtt(), $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
        $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
        $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
        $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
        $this->streams = new Streams(Role::Client, $local, new TransportParameters());
        [$client, $server] = InitialSecrets::for($originalDcid);
        $this->spaces['Initial']->install($server, $client);
        $this->spaces['Initial']->sendCrypto($this->tls->start());
    }

    public function receive(string $datagram, int $now): void
    {
        if ($this->failure instanceof Failure) {
            return;
        }

        try {
            $first = null;

            foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
                [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
                $first ??= $dcid;

                if ($dcid !== $this->scid || $dcid !== $first) {
                    continue;
                }

                match ($type) {
                    PacketType::VersionNegotiation => $this->versionNegotiation($packet),
                    PacketType::Retry => $this->retry($packet),
                    default => $this->packet($type, $packet, $now),
                };
            }

            foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
                foreach ($this->space($type)->ready() as $packet) {
                    $this->packet($type, $packet, $now);
                }
            }

            $this->flow();
        } catch (ProtocolError $error) {
            $this->fail(Failures::local($error), $error);
        } catch (HandshakeFailure $failure) {
            $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
        }
    }

    public function transmit(int $now): ?string
    {
        if ($this->failure instanceof Failure) {
            return $this->closing($now);
        }

        $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->nextStream(...));

        if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
            $this->discard($this->spaces['Initial']);
        }

        return $datagram;
    }

    public function timer(): ?int
    {
        if ($this->failure instanceof Failure) {
            return null;
        }

        $times = [$this->recovery->timer($this->confirmed)];

        foreach ($this->spaces as $space) {
            if ($space->write() instanceof Keys) {
                $times[] = $this->assembler->due($space);
            }
        }

        $times = array_filter($times, static fn(?int $time): bool => $time !== null);

        return $times === [] ? null : min($times);
    }

    public function expire(int $now): void
    {
        if ($this->failure instanceof Failure) {
            return;
        }

        [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
        $this->lost($lost);

        if ($space instanceof Space) {
            $this->spaces[$space->name]->probe($probes);
        }
    }

    public function established(): bool
    {
        return $this->connected()->peer instanceof TransportParameters;
    }

    public function alpn(): string
    {
        return $this->connected()->alpn;
    }

    public function peer(): ?TransportParameters
    {
        return $this->connected()->peer;
    }

    public function failure(): ?Failure
    {
        return $this->failure;
    }

    public function losses(): int
    {
        return $this->losses;
    }

    public function openBidirectional(): ?int
    {
        return $this->opened($this->established() ? $this->streams->openBidirectional() : null);
    }

    public function openUnidirectional(): ?int
    {
        return $this->opened($this->established() ? $this->streams->openUnidirectional() : null);
    }

    public function write(int $id, string $bytes, bool $fin): int
    {
        $written = $this->sending($id)?->write($bytes, $fin) ?? 0;
        $this->active[$id] = true;
        $this->flow();

        return $written;
    }

    public function writable(int $id): int
    {
        return $this->sending($id)?->writable() ?? 0;
    }

    public function read(int $id): string
    {
        $bytes = $this->receiving($id)?->read() ?? '';
        $this->flow();

        return $bytes;
    }

    public function finished(int $id): bool
    {
        return $this->receiving($id)?->finished() ?? true;
    }

    /**
     * @return list<int>
     */
    public function incoming(): array
    {
        return $this->connected()->streams->incoming();
    }

    public function resetReceived(int $id): ?int
    {
        return $this->receiving($id)?->resetCode();
    }

    public function stopReceived(int $id): ?int
    {
        $this->sending($id);

        return $this->stops[$id] ?? null;
    }

    public function reset(int $id, int $code): void
    {
        $this->queue($this->sending($id)?->reset($code));
        $this->flow();
    }

    public function stop(int $id, int $code): void
    {
        $this->queue($this->receiving($id)?->stop($code));
        $this->flow();
    }

    private function connected(): self
    {
        if ($this->failure instanceof Failure) {
            throw $this->failure;
        }

        return $this;
    }

    private function sending(int $id): ?SendStream
    {
        try {
            return $this->connected()->streams->send($id);
        } catch (ProtocolError) {
            throw new LogicException(sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
        }
    }

    private function receiving(int $id): ?ReceiveStream
    {
        try {
            return $this->connected()->streams->receive($id);
        } catch (ProtocolError) {
            throw new LogicException(sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id));
        }
    }

    private function opened(?int $id): ?int
    {
        $this->flow();

        return $id;
    }

    private function nextStream(int $room): ?Stream
    {
        foreach (array_keys($this->active) as $id) {
            unset($this->active[$id]);
            $frame = $this->streams->send($id)?->next($room);

            if ($frame instanceof Stream) {
                $this->active[$id] = true;

                return $frame;
            }
        }

        return null;
    }

    private function flow(): void
    {
        foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
            $this->queue($frame);
        }
    }

    private function queue(?object ...$frames): void
    {
        foreach ($frames as $frame) {
            if ($frame !== null) {
                $this->spaces['Application']->queue($frame);
            }
        }
    }

    private function space(PacketType $type): PacketSpace
    {
        return match ($type) {
            PacketType::Initial => $this->spaces['Initial'],
            PacketType::Handshake => $this->spaces['Handshake'],
            default => $this->spaces['Application'],
        };
    }

    private function versionNegotiation(string $packet): void
    {
        $versions = $this->contacted() ? null : Packets::versions($packet);

        if ($versions !== null && !\in_array(1, $versions, true)) {
            $this->failure = Failures::versionNegotiation();
        }
    }

    private function retry(string $packet): void
    {
        $retry = $this->contacted() ? null : Packets::retry($packet);

        if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
            return;
        }

        $this->retryScid = $retry['scid'];
        $this->token = $retry['token'];
        $this->cids->replaceInitial($retry['scid']);
        [$client, $server] = InitialSecrets::for($retry['scid']);
        $this->spaces['Initial']->install($server, $client);
        $this->recovery->discard(Space::Initial);
        $this->spaces['Initial']->resendCrypto();
    }

    private function contacted(): bool
    {
        return $this->serverScid !== null || $this->retryScid !== null;
    }

    private function packet(PacketType $type, string $bytes, int $now): void
    {
        $space = $this->space($type);

        if (!$space->readable()) {
            if (!$space->discarded()) {
                $space->buffer($bytes);
            }

            return;
        }

        $packet = $space->open($bytes, \strlen($this->scid));

        if (!$packet instanceof Packet) {
            return;
        }

        if ($type === PacketType::Initial) {
            if ($packet->token !== '') {
                throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
            }

            if ($this->serverScid === null) {
                $this->serverScid = $packet->scid;
                $this->cids->replaceInitial($packet->scid);
            }
        }

        if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
            return;
        }

        $frames = FrameCodec::parse($packet->payload, $type);
        $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);

        if (!$space->accept($packet, $eliciting, $now)) {
            return;
        }

        foreach ($frames as $frame) {
            if ($frame instanceof Ack) {
                $this->ack($space, $frame, $now);
            } elseif ($frame instanceof Crypto) {
                $this->crypto($space, $frame);
            } else {
                $this->frame($frame);
            }
        }
    }

    private function frame(object $frame): void
    {
        if ($frame instanceof Stream) {
            $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
        } elseif ($frame instanceof ResetStream) {
            $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
        } elseif ($frame instanceof StopSending) {
            $stream = $this->streams->send($frame->streamId);

            if ($stream instanceof SendStream) {
                $this->stops[$frame->streamId] ??= $frame->errorCode;
                $this->queue($stream->stopped($frame->errorCode));
            }
        } elseif ($frame instanceof MaxData) {
            $this->streams->maxData($frame);
        } elseif ($frame instanceof MaxStreamData) {
            $this->streams->send($frame->streamId)?->credit($frame->maximum);
        } elseif ($frame instanceof MaxStreams) {
            $this->streams->maxStreams($frame);
        } elseif ($frame instanceof StreamDataBlocked) {
            $this->streams->receive($frame->streamId);
        } elseif ($frame instanceof NewConnectionId) {
            $this->queue(...$this->cids->add($frame));
        } elseif ($frame instanceof PathChallenge) {
            $this->queue(new PathResponse($frame->data));
        } elseif ($frame instanceof HandshakeDone) {
            $this->confirmed = true;
            $this->discard($this->spaces['Handshake']);
        } elseif ($frame instanceof RetireConnectionId) {
            throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
        }
    }

    private function ack(PacketSpace $space, Ack $ack, int $now): void
    {
        [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
        $space->peerAcked($ack->largest);

        foreach ($acked as $packet) {
            foreach ($packet->frames as $frame) {
                if ($frame instanceof Crypto) {
                    $space->cryptoAcked($frame);
                } elseif ($frame instanceof Ack) {
                    $space->acks->acknowledged($frame->largest);
                } elseif ($frame instanceof Stream) {
                    $this->streams->send($frame->streamId)?->acked($frame->offset, \strlen($frame->data), $frame->fin);
                }
            }
        }

        $this->lost($lost);
    }

    /**
     * @param list<SentPacket> $packets
     */
    private function lost(array $packets): void
    {
        $this->losses += \count($packets);

        foreach ($packets as $packet) {
            foreach ($packet->frames as $frame) {
                if ($frame instanceof Crypto) {
                    $this->spaces[$packet->space->name]->cryptoLost($frame);
                } elseif ($frame instanceof Stream) {
                    $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
                    $this->active[$frame->streamId] = true;
                } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
                    $this->queue($this->streams->current($frame));
                } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
                    $this->queue($frame);
                }
            }
        }
    }

    private function crypto(PacketSpace $space, Crypto $frame): void
    {
        $bytes = $space->receiveCrypto($frame);

        if ($bytes === '') {
            return;
        }

        foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
            if ($event instanceof SecretsReady) {
                $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
            } elseif ($event instanceof Send) {
                $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
            } else {
                $this->complete($event);
            }
        }
    }

    private static function epoch(Space $space): Epoch
    {
        return match ($space) {
            Space::Initial => Epoch::Initial,
            Space::Handshake => Epoch::Handshake,
            Space::Application => Epoch::Application,
        };
    }

    private function complete(Completed $completed): void
    {
        $peer = TransportParameters::parseFromServer($completed->transportParameters);
        $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
        $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);

        if ($peer->statelessResetToken !== null) {
            $this->cids->setInitialResetToken($peer->statelessResetToken);
        }

        $this->alpn = $completed->alpn;
        $this->peer = $peer;
        $this->streams = new Streams(Role::Client, $this->local, $peer);
    }

    private function discard(PacketSpace $space): void
    {
        $this->recovery->discard($space->space);
        $space->discard();
    }

    private function fail(Failure $failure, ProtocolError $error): void
    {
        $this->failure = $failure;
        $this->closeSpace = $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
        $this->close = new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH));
    }

    private function closing(int $now): ?string
    {
        if (!$this->close instanceof ConnectionClose || !$this->closeSpace instanceof PacketSpace) {
            return null;
        }

        $datagram = $this->assembler->close($this->closeSpace, $this->close, $this->cids->current(), $this->scid, $this->token, $now);
        $this->close = null;

        return $datagram;
    }
}
