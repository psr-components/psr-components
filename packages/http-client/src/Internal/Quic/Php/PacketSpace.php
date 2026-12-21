<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;

/**
 * @internal
 */
final class PacketSpace
{
    public const int MAX_CRYPTO_BUFFER = 65_536;

    public const int MAX_PENDING = 8;

    public readonly AckTracker $acks;

    public int $probes = 0;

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

    /** @var list<string> */
    private array $pending = [];

    /** @var array<int|string, object> */
    private array $control = [];

    public function __construct(public readonly Space $space)
    {
        $this->acks = new AckTracker();
        $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
        $this->outgoing = new SendStream(0, Wire::MAX_VARINT, new FlowCredit(Wire::MAX_VARINT));
    }

    public function install(Keys $read, Keys $write): void
    {
        $this->read = $read;
        $this->write = $write;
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

    public function buffer(string $packet): bool
    {
        if (\count($this->pending) >= self::MAX_PENDING) {
            return false;
        }

        $this->pending[] = $packet;

        return true;
    }

    /** @return list<string> */
    public function ready(): array
    {
        if (!$this->read instanceof Keys) {
            return [];
        }

        $pending = $this->pending;
        $this->pending = [];

        return $pending;
    }

    public function open(string $packet, int $dcidLength): ?Packet
    {
        return $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength) : null;
    }

    public function accept(Packet $packet, bool $ackEliciting, int $now): bool
    {
        if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now)) {
            return false;
        }

        $this->largestReceived = max($this->largestReceived, $packet->packetNumber);

        return true;
    }

    public function nextNumber(): int
    {
        return $this->nextNumber++;
    }

    public function recordSent(bool $ackEliciting): void
    {
        $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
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
        $this->resendCrypto();
    }

    public function resendCrypto(): void
    {
        $this->outgoing->lost(0, $this->cryptoSent, false);
    }
}
