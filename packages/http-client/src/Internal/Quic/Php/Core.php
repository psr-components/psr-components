<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Closure;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
use PsrComponents\Http\Client\Internal\Tls13\Completed;
use PsrComponents\Http\Client\Internal\Tls13\Epoch;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
use PsrComponents\Http\Client\Internal\Tls13\Send;
use Throwable;

/**
 * @internal
 */
final class Core
{
    private const int DEFAULT_MAX_ACK_DELAY_NS = 25_000_000;

    private const int UNREACHABLE_PROBES = 2;

    private const int EARLY_CRYPTO_RESENDS = 4;

    private const int REMEMBERED_INITIALS = 16;

    private const int MAX_REASON_LENGTH = 256;

    private const int CRYPTO_FRAME_TYPE = 0x06;

    private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;

    private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;

    private readonly Rtt $rtt;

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

    private readonly Transfer $transfer;

    private readonly Lifecycle $lifecycle;

    private int $losses = 0;

    private bool $draining = false;

    private bool $answered = false;

    private bool $unreachable = false;

    private int $silentProbes = 0;

    private int $earlyResends = 0;

    private bool $hastened = false;

    private ?int $initialHastenedAt = null;

    /** @var array<string, true> */
    private array $serverInitials = [];

    private bool $keyUpdated = false;

    private int $unauthenticated = 0;

    /** @param (Closure(int): string)|null $applicationError */
    public function __construct(
        private readonly ClientHandshake $tls,
        TransportParameters $local,
        private readonly string $originalDcid,
        private readonly string $scid,
        private readonly ?int $keyUpdateAfter = null,
        private readonly ?Closure $applicationError = null,
        private readonly bool $keyUpdateOnce = false,
        private readonly ?int $integrityLimit = null,
    ) {
        $cc = new NewReno();
        $this->rtt = new Rtt();
        $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
        $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
        $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
        $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
        $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
        $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
        [$client, $server] = InitialSecrets::for($originalDcid);
        $this->spaces['Initial']->install($server, $client);
        $this->spaces['Initial']->sendCrypto($this->tls->start());
    }

    public function receive(string $datagram, int $now): void
    {
        if ($this->lifecycle->ended($now)) {
            if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
                $this->lifecycle->answer($now);
            }

            return;
        }

        $this->spaces['Application']->discardPrevious($now);

        try {
            $first = null;
            $opened = false;

            foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
                [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
                $first ??= $dcid;

                if ($dcid !== $this->scid || $dcid !== $first) {
                    continue;
                }

                if ($type === PacketType::VersionNegotiation) {
                    $this->versionNegotiation($packet);
                } elseif ($type === PacketType::Retry) {
                    $this->retry($packet);
                } else {
                    $opened = $this->packet($type, $packet, $now, 0) || $opened;
                }

                if ($this->lifecycle->failure() instanceof Failure) {
                    return;
                }
            }

            foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
                foreach ($this->space($type)->ready() as [$packet, $arrived]) {
                    $opened = $this->packet($type, $packet, $now, $now - $arrived) || $opened;

                    if ($this->lifecycle->failure() instanceof Failure) {
                        return;
                    }
                }
            }

            if (!$opened && $this->cids->isStatelessReset($datagram)) {
                $this->draining = true;
                $this->lifecycle->fail(Failures::statelessReset());

                return;
            }

            $this->transfer->flow();
        } catch (ProtocolError $error) {
            $this->fail(Failures::local($error->getCode(), $error->getMessage()), $error);
        } catch (HandshakeFailure $failure) {
            $this->fail(Failures::handshake($failure->alert->value, $failure->getMessage(), $failure->getPrevious()), new ProtocolError(0x0100 + $failure->alert->value, '', self::CRYPTO_FRAME_TYPE));
        } catch (Throwable $error) {
            $this->fail(Failures::internal($error), new ProtocolError(TransportError::InternalError, ''));
        }
    }

    public function transmit(int $now): ?string
    {
        if ($this->lifecycle->ended($now)) {
            $close = $this->lifecycle->closing($now);

            return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
        }

        if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
            $this->spaces['Application']->update();
            $this->keyUpdated = true;
        }

        foreach ($this->spaces as $space) {
            if ($space->probes > 0) {
                $space->resendCrypto();
                $oldest = $this->recovery->oldest($space->space);

                if ($oldest instanceof SentPacket) {
                    $this->resend($oldest);
                }
            }
        }

        $elicited = $this->elicited();
        $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
        $this->hastened = false;

        if ($this->elicited() > $elicited) {
            $this->lifecycle->sent($now);
        }

        if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
            $this->discard($this->spaces['Initial']);
        }

        return $datagram;
    }

    public function timer(): ?int
    {
        if ($this->lifecycle->failure() instanceof Failure) {
            return $this->lifecycle->timer();
        }

        $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];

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
        if ($this->lifecycle->ended($now)) {
            return;
        }

        [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
        $this->lost($lost);

        if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
            $this->draining = true;
            $this->lifecycle->fail(Failures::unreachable($this->established()));

            return;
        }

        if ($space instanceof Space) {
            $this->probe($space, $probes);
        }

        if ($this->lifecycle->pingDue($now)) {
            $this->spaces['Application']->ping();
        }

        $this->spaces['Application']->discardPrevious($now);
    }

    public function keepAlive(bool $on): void
    {
        $this->lifecycle->keepAlive($on);
    }

    public function close(int $applicationCode, string $reason): void
    {
        if ($this->lifecycle->failure() instanceof Failure) {
            return;
        }

        $established = $this->peer instanceof TransportParameters;
        $this->lifecycle->close(
            Failures::closed($applicationCode, $reason, $this->applicationError),
            $established ? $this->spaces['Application'] : $this->closeSpace(),
            $established
                ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
                : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
        );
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
        return $this->lifecycle->failure();
    }

    public function unreachable(): void
    {
        $this->unreachable = true;
    }

    public function answered(): bool
    {
        return $this->answered;
    }

    public function losses(): int
    {
        return $this->losses;
    }

    public function tracked(): int
    {
        return $this->recovery->tracked();
    }

    public function openBidirectional(): ?int
    {
        return $this->established() ? $this->transfer->openBidirectional() : null;
    }

    public function availableBidirectional(): int
    {
        return $this->established() ? $this->transfer->availableBidirectional() : 0;
    }

    public function openUnidirectional(): ?int
    {
        return $this->established() ? $this->transfer->openUnidirectional() : null;
    }

    public function write(int $id, string $bytes, bool $fin): int
    {
        return $this->connected()->transfer->write($id, $bytes, $fin);
    }

    public function writable(int $id): int
    {
        return $this->connected()->transfer->writable($id);
    }

    public function read(int $id): string
    {
        $bytes = $this->buffered()->transfer->read($id);

        if ($bytes === '' && !$this->transfer->finished($id)) {
            $this->connected();
        }

        return $bytes;
    }

    public function finished(int $id): bool
    {
        return $this->buffered()->transfer->finished($id);
    }

    /**
     * @return list<int>
     */
    public function incoming(): array
    {
        return $this->buffered()->transfer->incoming();
    }

    public function resetReceived(int $id): ?int
    {
        return $this->buffered()->transfer->resetReceived($id);
    }

    public function resetFinalSize(int $id): ?int
    {
        return $this->buffered()->transfer->resetFinalSize($id);
    }

    public function stopReceived(int $id): ?int
    {
        return $this->connected()->transfer->stopReceived($id);
    }

    public function reset(int $id, int $code): void
    {
        $this->connected()->transfer->reset($id, $code);
    }

    public function stop(int $id, int $code): void
    {
        $this->connected()->transfer->stop($id, $code);
    }

    private function connected(): self
    {
        $failure = $this->lifecycle->failure();

        if ($failure instanceof Failure) {
            throw $failure;
        }

        return $this;
    }

    private function buffered(): self
    {
        return $this->draining ? $this : $this->connected();
    }

    private function elicited(): int
    {
        return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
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
        $this->answered = $this->answered || $versions !== null;

        if ($versions !== null && !\in_array(1, $versions, true)) {
            $this->lifecycle->fail(Failures::versionNegotiation());
        }
    }

    private function retry(string $packet): void
    {
        $retry = $this->contacted() ? null : Packets::retry($packet);

        if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
            return;
        }

        $this->answered = true;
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

    private function packet(PacketType $type, string $bytes, int $now, int $held): bool
    {
        $space = $this->space($type);
        $repeated = $type === PacketType::Initial && $this->remember($bytes);

        if (!$space->readable()) {
            if (!$space->discarded()) {
                $space->buffer($bytes, $now);
            } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
                $this->initialHastenedAt = $now;
            }

            return false;
        }

        $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));

        if (!$packet instanceof Packet) {
            $limit = $this->integrityLimit ?? $space->integrityLimit();

            if (++$this->unauthenticated > $limit) {
                throw new ProtocolError(TransportError::AeadLimitReached, sprintf('More than %d packets failed authentication on this connection, the integrity limit of its cipher (RFC 9001 section 6.6).', $limit));
            }

            return false;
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
            return true;
        }

        $frames = FrameCodec::parse($packet->payload, $type);
        $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);

        if (!$space->accept($packet, $eliciting, $now, $held)) {
            return true;
        }

        $this->answered = true;
        $this->lifecycle->received($now);
        $this->unreachable = false;
        $this->silentProbes = 0;

        foreach ($frames as $frame) {
            if ($frame instanceof Ack) {
                $this->ack($space, $frame, $now);
            } elseif ($frame instanceof Crypto) {
                $this->crypto($space, $frame);
            } elseif ($frame instanceof HandshakeDone) {
                $this->confirmed = true;
                $this->discard($this->spaces['Handshake']);
            } elseif ($frame instanceof RetireConnectionId) {
                throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
            } elseif ($frame instanceof ConnectionClose) {
                $this->draining = true;
                $this->lifecycle->fail(Failures::peerClosed($frame->application, $frame->code, $frame->reason, $this->applicationError));

                return true;
            } else {
                $this->transfer->frame($frame);
            }
        }

        return true;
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
                } else {
                    $this->transfer->acked($frame);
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
            $this->resend($packet);
        }
    }

    private function probe(Space $expired, int $probes): void
    {
        foreach ($this->spaces as $space) {
            if ($space->space === $expired) {
                $space->probe($probes);
            } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
                $space->probe(1);
            }
        }
    }

    private function resend(SentPacket $packet): void
    {
        foreach ($packet->frames as $frame) {
            if ($frame instanceof Crypto) {
                $this->spaces[$packet->space->name]->cryptoLost($frame);
            } else {
                $this->transfer->lost($frame);
            }
        }
    }

    private function crypto(PacketSpace $space, Crypto $frame): void
    {
        if ($space->space === Space::Handshake && $space->repeated($frame)) {
            $this->hasten();
        }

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

    private function remember(string $initial): bool
    {
        $hash = hash('xxh128', $initial);

        if (isset($this->serverInitials[$hash])) {
            return true;
        }

        if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
            array_shift($this->serverInitials);
        }

        $this->serverInitials[$hash] = true;

        return false;
    }

    private function hasten(): bool
    {
        if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
            return false;
        }

        ++$this->earlyResends;

        return $this->hastened = true;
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
        $this->recovery->handshakeComplete();

        if ($peer->statelessResetToken !== null) {
            $this->cids->setInitialResetToken($peer->statelessResetToken);
        }

        $this->lifecycle->negotiate($peer->maxIdleTimeout);
        $this->alpn = $completed->alpn;
        $this->peer = $peer;
        $this->transfer->establish($peer);
    }

    private function discard(PacketSpace $space): void
    {
        $this->recovery->discard($space->space);
        $space->discard();
    }

    private function fail(Failure $failure, ProtocolError $error): void
    {
        $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    }

    private function closeSpace(): PacketSpace
    {
        return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    }
}
