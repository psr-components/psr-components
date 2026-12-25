<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Closure;
use LogicException;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final readonly class Assembler
{
    public const int MAX_DATAGRAM = 1_200;

    private const int TAG_LENGTH = 16;

    private const int MAX_PACKET_NUMBER_LENGTH = 4;

    private const int CRYPTO_FRAME_OVERHEAD = 11;

    private const int STREAM_FRAME_OVERHEAD = 19;

    private const string PING = "\x01";

    private const int MAX_ACK_ONLY = 16;

    public function __construct(private Recovery $recovery, private NewReno $cc, private int $ackDelayExponent, private int $maxAckDelayNs) {}

    /**
     * @param list<PacketSpace> $spaces
     * @param Closure(int): ?Stream $streams
     */
    public function datagram(array $spaces, string $dcid, string $scid, string $token, int $now, Closure $streams): ?string
    {
        $open = $this->cc->canSend(self::MAX_DATAGRAM);
        $drafts = [];
        $room = self::MAX_DATAGRAM;
        $handshakeProbe = false;

        foreach ($spaces as $space) {
            if (!$space->write() instanceof Keys || ($handshakeProbe && $space->space === Space::Application)) {
                continue;
            }

            $probing = $space->probes > 0;
            $overhead = self::header($space->space, $dcid, $scid, $token) + self::MAX_PACKET_NUMBER_LENGTH + self::TAG_LENGTH;
            $draft = $this->draft($space, $room - $overhead, $open || $probing, $now, $streams);

            if ($draft !== null) {
                $drafts[] = $draft;
                $room -= $overhead + \strlen($draft[2]);
                $handshakeProbe = $probing && $space->space === Space::Handshake;
            }
        }

        return $drafts === [] ? null : $this->seal($drafts, $dcid, $scid, $token, $now);
    }

    public function due(PacketSpace $space): ?int
    {
        return $space->acks->due($this->delay($space));
    }

    public function close(PacketSpace $space, ConnectionClose $frame, string $dcid, string $scid, string $token, int $now): string
    {
        return $this->seal([[$space, [], FrameCodec::encode($frame), false]], $dcid, $scid, $token, $now);
    }

    /**
     * @param Closure(int): ?Stream $streams
     *
     * @return array{PacketSpace, list<object>, string, bool}|null
     */
    private function draft(PacketSpace $space, int $budget, bool $elicit, int $now, Closure $streams): ?array
    {
        $due = $this->due($space);
        $ack = $due === null && !$space->acks->unreported($now, $this->fresh($space)) ? null : $space->acks->frame($now, $this->ackDelayExponent);
        $payload = $ack instanceof Ack ? FrameCodec::encode($ack) : '';

        if (\strlen($payload) > $budget) {
            $ack = null;
            $payload = '';
        }

        $frames = [];

        while ($elicit && ($crypto = $space->nextCrypto($budget - \strlen($payload) - self::CRYPTO_FRAME_OVERHEAD)) instanceof Crypto) {
            $frames[] = $crypto;
            $payload .= FrameCodec::encode($crypto);
        }

        while ($elicit && ($control = $space->nextControl($budget - \strlen($payload))) !== null) {
            $frames[] = $control;
            $payload .= FrameCodec::encode($control);
        }

        while ($elicit && $space->space === Space::Application && ($room = $budget - \strlen($payload) - self::STREAM_FRAME_OVERHEAD) > 0 && ($stream = $streams($room)) instanceof Stream) {
            $frames[] = $stream;
            $payload .= FrameCodec::encode($stream);
        }

        $eliciting = $frames !== [];
        $answer = !$eliciting && $elicit && $due === null && $ack instanceof Ack && !$space->answered && $space->space !== Space::Application && $space->acks->unconfirmed();

        if (!$eliciting && ($answer || $space->probes > 0 || ($elicit && $space->space === Space::Application && $ack instanceof Ack && $due !== null && $due <= $now && $space->ackOnly() >= self::MAX_ACK_ONLY))) {
            $payload .= self::PING;
            $eliciting = true;
        }

        if (!$eliciting && (!$ack instanceof Ack || $due === null || $due > $now)) {
            return null;
        }

        if ($ack instanceof Ack) {
            $frames[] = $ack;
            $space->ackSent($ack);
        }

        if ($answer) {
            $space->answered = true;
        }

        if ($eliciting && $space->probes > 0) {
            --$space->probes;
            $space->answered = false;
        }

        return [$space, $frames, $payload, $eliciting];
    }

    /**
     * @param non-empty-list<array{PacketSpace, list<object>, string, bool}> $drafts
     */
    private function seal(array $drafts, string $dcid, string $scid, string $token, int $now): string
    {
        $padded = null;

        if (array_any($drafts, static fn(array $draft): bool => $draft[0]->space === Space::Initial)) {
            $sizes = array_map(static fn(array $draft): int => \strlen($draft[2]), $drafts);
            $padded = array_keys($sizes, max($sizes), true)[0];
        }

        $sealed = [];
        $room = self::MAX_DATAGRAM;

        foreach ($drafts as $index => [$space, $frames, $payload, $eliciting]) {
            if ($index !== $padded) {
                $sealed[$index] = $this->packet($space, $frames, $payload, $eliciting, false, $dcid, $scid, $token, $now);
                $room -= \strlen($sealed[$index]);
            }
        }

        if ($padded !== null) {
            [$space, $frames, $payload, $eliciting] = $drafts[$padded];
            $sealed[$padded] = $this->packet($space, $frames, $payload, $eliciting, $room, $dcid, $scid, $token, $now);
        }

        ksort($sealed);

        return implode('', $sealed);
    }

    /**
     * @param list<object> $frames
     */
    private function packet(PacketSpace $space, array $frames, string $payload, bool $eliciting, int|false $size, string $dcid, string $scid, string $token, int $now): string
    {
        $number = $space->nextNumber();
        $type = match ($space->space) {
            Space::Initial => PacketType::Initial,
            Space::Handshake => PacketType::Handshake,
            Space::Application => PacketType::OneRtt,
        };
        $token = $type === PacketType::Initial ? $token : '';

        if ($size !== false) {
            $length = \strlen(PacketNumber::encode($number, $space->largestAcked()));
            $payload = str_pad($payload, $size - self::header($space->space, $dcid, $scid, $token) - $length - self::TAG_LENGTH, "\0");
        }

        $packet = Packets::seal($type, $dcid, $scid, $token, $number, $space->largestAcked(), $payload, $space->write() ?? throw new LogicException(sprintf('The %s space has no keys to seal a packet with; assemble packets only in spaces whose keys are installed.', $space->space->name)), $space->phase());
        $space->recordSent($number, $eliciting);
        $this->recovery->sent(new SentPacket($number, $space->space, $now, \strlen($packet), $eliciting, $eliciting || $size !== false, $frames));

        return $packet;
    }

    private function fresh(PacketSpace $space): int
    {
        return max($this->delay($space), Recovery::GRANULARITY);
    }

    private function delay(PacketSpace $space): int
    {
        return $space->space === Space::Application ? $this->maxAckDelayNs : 0;
    }

    private static function header(Space $space, string $dcid, string $scid, string $token): int
    {
        return match ($space) {
            Space::Initial => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + VarInt::length(\strlen($token)) + \strlen($token) + 2,
            Space::Handshake => 1 + 4 + 1 + \strlen($dcid) + 1 + \strlen($scid) + 2,
            Space::Application => 1 + \strlen($dcid),
        };
    }
}
