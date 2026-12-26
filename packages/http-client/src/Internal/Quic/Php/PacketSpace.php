<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;

/**
 * @internal
 */
final class PacketSpace
{
    public const int MAX_CRYPTO_BUFFER = 65_536;

    public const int MAX_PENDING = 8;

    public const int AES_GCM_KEY_UPDATE_AFTER = (1 << 23) - (1 << 16);

    public const int CHACHA20_KEY_UPDATE_AFTER = (1 << 62) - (1 << 16);

    public readonly AckTracker $acks;

    public int $probes = 0;

    public bool $answered = false;

    private readonly Reassembly $incoming;

    private readonly SendStream $outgoing;

    private ?Keys $read = null;

    private ?Keys $write = null;

    private bool $discarded = false;

    private int $nextNumber = 0;

    private int $largestReceived = -1;

    private int $largestAcked = -1;

    private int $cryptoSent = 0;

    private int $ackOnly = 0;

    private int $elicited = 0;

    private bool $phase = false;

    private ?Keys $next = null;

    private ?Keys $previous = null;

    private ?int $previousUntil = null;

    private ?int $phaseSent = null;

    private ?int $phaseReceived = null;

    private bool $phaseAcknowledged = true;

    private int $sealed = 0;

    /** @var list<array{string, int}> */
    private array $pending = [];

    /** @var array<int|string, object> */
    private array $control = [];

    public function __construct(public readonly Space $space)
    {
        $this->acks = new AckTracker();
        $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
        $this->outgoing = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
    }

    public function install(Keys $read, Keys $write): void
    {
        $this->read = $read;
        $this->write = $write;
        $this->next = $this->space === Space::Application ? $read->next() : null;
    }

    public function write(): ?Keys
    {
        return $this->write;
    }

    public function readable(): bool
    {
        return $this->read instanceof Keys;
    }

    public function discard(): void
    {
        $this->read = null;
        $this->write = null;
        $this->discarded = true;
        $this->pending = [];
        $this->probes = 0;
    }

    public function discarded(): bool
    {
        return $this->discarded;
    }

    public function buffer(string $packet, int $now): bool
    {
        if (\count($this->pending) >= self::MAX_PENDING) {
            return false;
        }

        $this->pending[] = [$packet, $now];

        return true;
    }

    /** @return list<array{string, int}> */
    public function ready(): array
    {
        if (!$this->read instanceof Keys) {
            return [];
        }

        $pending = $this->pending;
        $this->pending = [];

        return $pending;
    }

    public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    {
        $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;

        if ($opened instanceof Packet && $this->space === Space::Application) {
            $this->opened($opened, $keepPreviousUntil);
        }

        return $opened;
    }

    public function integrityLimit(): int
    {
        return ($this->read->suite ?? CipherSuite::Aes128GcmSha256)->integrityLimit();
    }

    public function phase(): bool
    {
        return $this->phase;
    }

    public function updateDue(?int $after, bool $confirmed): bool
    {
        $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);

        return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
    }

    public function update(): void
    {
        $this->previous = $this->read;
        $this->read = $this->next;
        $this->next = $this->read?->next();
        $this->write = $this->write?->next();
        $this->phase = !$this->phase;
        $this->previousUntil = null;
        $this->phaseSent = null;
        $this->phaseReceived = null;
        $this->phaseAcknowledged = false;
        $this->sealed = 0;
    }

    public function keyDiscard(): ?int
    {
        return $this->previousUntil;
    }

    public function discardPrevious(int $now): void
    {
        if ($this->previousUntil !== null && $now >= $this->previousUntil) {
            $this->previous = null;
            $this->previousUntil = null;
        }
    }

    public function ackSent(Ack $ack): void
    {
        $this->acks->sent();
        $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    }

    public function accept(Packet $packet, bool $ackEliciting, int $now, int $held): bool
    {
        if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now, $held)) {
            return false;
        }

        $this->largestReceived = max($this->largestReceived, $packet->packetNumber);

        return true;
    }

    public function nextNumber(): int
    {
        return $this->nextNumber++;
    }

    public function recordSent(int $number, bool $ackEliciting): void
    {
        $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
        $this->elicited += $ackEliciting ? 1 : 0;
        $this->phaseSent ??= $number;
        ++$this->sealed;
    }

    public function elicited(): int
    {
        return $this->elicited;
    }

    public function ackOnly(): int
    {
        return $this->ackOnly;
    }

    public function sentAny(): bool
    {
        return $this->nextNumber > 0;
    }

    public function peerAcked(int $largest): void
    {
        $this->largestAcked = max($this->largestAcked, $largest);
    }

    public function largestAcked(): int
    {
        return $this->largestAcked;
    }

    public function repeated(Crypto $frame): bool
    {
        return $frame->offset + \strlen($frame->data) <= $this->incoming->readOffset();
    }

    public function receiveCrypto(Crypto $frame): string
    {
        $this->incoming->add($frame->offset, $frame->data);

        return $this->incoming->read();
    }

    public function sendCrypto(string $bytes): void
    {
        $this->outgoing->write($bytes, false);
    }

    public function nextCrypto(int $maxBytes): ?Crypto
    {
        $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;

        if (!$frame instanceof Stream) {
            return null;
        }

        $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));

        return new Crypto($frame->offset, $frame->data);
    }

    public function cryptoAcked(Crypto $frame): void
    {
        $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    }

    public function cryptoLost(Crypto $frame): void
    {
        $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    }

    public function queue(object $frame): void
    {
        $key = match (true) {
            $frame instanceof MaxData => 'data',
            $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
            $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
            $frame instanceof PathResponse => 'path',
            $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
            $frame instanceof ResetStream => 'reset ' . $frame->streamId,
            $frame instanceof StopSending => 'stop ' . $frame->streamId,
            default => null,
        };

        if ($key === null) {
            $this->control[] = $frame;
        } else {
            $this->control[$key] = $frame;
        }
    }

    public function nextControl(int $room): ?object
    {
        foreach ($this->control as $key => $frame) {
            if (\strlen(FrameCodec::encode($frame)) <= $room) {
                unset($this->control[$key]);

                return $frame;
            }
        }

        return null;
    }

    public function probe(int $count): void
    {
        $this->probes = $count;
    }

    public function ping(): void
    {
        $this->probes = max($this->probes, 1);
    }

    public function resendCrypto(): bool
    {
        return !$this->discarded && $this->outgoing->lost(0, $this->cryptoSent, false);
    }

    private function keys(bool $phase, int $number): ?Keys
    {
        if ($phase === $this->phase) {
            return $this->read;
        }

        return $this->previousFor($number) ? $this->previous : $this->next;
    }

    private function previousFor(int $number): bool
    {
        return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    }

    private function opened(Packet $packet, int $keepPreviousUntil): void
    {
        if ($packet->keyPhase !== $this->phase) {
            if ($this->previousFor($packet->packetNumber)) {
                return;
            }

            if (!$this->phaseAcknowledged) {
                throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
            }

            $this->update();
        }

        if ($this->phaseReceived === null) {
            $this->phaseReceived = $packet->packetNumber;
            $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
        }
    }
}
