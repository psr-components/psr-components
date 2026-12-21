<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Closure;
use LogicException;
use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final class Packets
{
    private const int VERSION = 1;

    private const int MAX_CONNECTION_ID_LENGTH = 20;

    private const int SAMPLE_LENGTH = 16;

    private const int TAG_LENGTH = 16;

    /** @return list<string> */
    public static function split(string $datagram, int $shortDcidLength): array
    {
        $packets = [];

        while ($datagram !== '') {
            $header = self::parse($datagram, $shortDcidLength);

            if ($header === null) {
                break;
            }

            $packets[] = substr($datagram, 0, $header['end']);
            $datagram = substr($datagram, $header['end']);
        }

        return $packets;
    }

    /** @return array{PacketType, string}|null */
    public static function peek(string $packet, int $shortDcidLength): ?array
    {
        $header = self::parse($packet, $shortDcidLength);

        return $header === null ? null : [$header['type'], $header['dcid']];
    }

    /**
     * @param (Closure(bool, int): ?Keys)|null $phases
     */
    public static function open(string $packet, Keys $keys, int $largestReceived, int $shortDcidLength, ?Closure $phases = null): ?Packet
    {
        $header = self::parse($packet, $shortDcidLength);

        if ($header === null || $header['type'] === PacketType::Retry || $header['type'] === PacketType::VersionNegotiation) {
            return null;
        }

        $pnOffset = $header['offset'];
        $end = $header['end'];

        if ($pnOffset + 4 + self::SAMPLE_LENGTH > $end) {
            return null;
        }

        $long = $header['type'] !== PacketType::OneRtt;
        $mask = $keys->mask(substr($packet, $pnOffset + 4, self::SAMPLE_LENGTH));
        $first = \ord($packet[0]) ^ (\ord($mask[0]) & ($long ? 0x0f : 0x1f));
        $pnLength = ($first & 0x03) + 1;
        $truncated = 0;

        for ($i = 0; $i < $pnLength; ++$i) {
            $truncated = ($truncated << 8) | (\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i]));
        }

        $packetNumber = PacketNumber::decode($truncated, 8 * $pnLength, $largestReceived + 1);
        $unprotected = \chr($first & 0xff) . substr($packet, 1, $pnOffset - 1) . self::unmaskPacketNumber($packet, $pnOffset, $pnLength, $mask);
        $aead = $long || !$phases instanceof Closure ? $keys : $phases(($first & 0x04) !== 0, $packetNumber);
        $payload = $aead?->open($packetNumber, $unprotected, substr($packet, $pnOffset + $pnLength, $end - $pnOffset - $pnLength));

        if ($payload === null) {
            return null;
        }

        if (($first & ($long ? 0x0c : 0x18)) !== 0) {
            throw new ProtocolError(TransportError::ProtocolViolation, 'The peer set reserved header bits in a packet it protected; close the connection and report the peer.');
        }

        return new Packet(
            $header['type'],
            self::VERSION,
            $header['dcid'],
            $header['scid'],
            $header['token'],
            $packetNumber,
            !$long && ($first & 0x04) !== 0,
            $payload,
        );
    }

    public static function seal(PacketType $type, string $dcid, string $scid, string $token, int $packetNumber, int $largestAcked, string $payload, Keys $keys, bool $keyPhase = false): string
    {
        $encoded = PacketNumber::encode($packetNumber, $largestAcked);
        $pnLength = \strlen($encoded);
        $payload = str_pad($payload, 4 - $pnLength, "\0");
        $protectedLength = $pnLength + \strlen($payload) + self::TAG_LENGTH;

        $header = match ($type) {
            PacketType::Initial => \chr(0xc0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . Wire::vector($token) . VarInt::encode($protectedLength),
            PacketType::Handshake => \chr(0xe0 | ($pnLength - 1) & 0xff) . pack('N', self::VERSION) . self::connectionIds($dcid, $scid) . VarInt::encode($protectedLength),
            PacketType::OneRtt => \chr((0x40 | ($keyPhase ? 0x04 : 0) | ($pnLength - 1)) & 0xff) . $dcid,
            default => throw new LogicException(sprintf('A client cannot seal a %s packet; seal Initial, Handshake or 1-RTT packets only.', $type->name)),
        };
        $pnOffset = \strlen($header);
        $header .= $encoded;
        $sealed = $keys->seal($packetNumber, $header, $payload);
        $mask = $keys->mask(substr($sealed, 4 - $pnLength, self::SAMPLE_LENGTH));
        $header[0] = \chr((\ord($header[0]) ^ (\ord($mask[0]) & ($type === PacketType::OneRtt ? 0x1f : 0x0f))) & 0xff);

        for ($i = 0; $i < $pnLength; ++$i) {
            $header[$pnOffset + $i] = \chr((\ord($header[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
        }

        return $header . $sealed;
    }

    /** @return array{scid: string, token: string, tag: string}|null */
    public static function retry(string $packet): ?array
    {
        $header = self::parse($packet, 0);

        if ($header === null || $header['type'] !== PacketType::Retry || $header['end'] - $header['offset'] < self::TAG_LENGTH) {
            return null;
        }

        return [
            'scid' => $header['scid'],
            'token' => substr($packet, $header['offset'], -self::TAG_LENGTH),
            'tag' => substr($packet, -self::TAG_LENGTH),
        ];
    }

    /** @return list<int>|null */
    public static function versions(string $packet): ?array
    {
        $header = self::parse($packet, 0);

        if ($header === null || $header['type'] !== PacketType::VersionNegotiation) {
            return null;
        }

        $list = substr($packet, $header['offset']);

        if ($list === '' || \strlen($list) % 4 !== 0) {
            return null;
        }

        $buffer = new Buffer($list);
        $versions = [];

        while (!$buffer->done()) {
            $versions[] = $buffer->u32();
        }

        return $versions;
    }

    private static function unmaskPacketNumber(string $packet, int $pnOffset, int $pnLength, string $mask): string
    {
        $bytes = '';

        for ($i = 0; $i < $pnLength; ++$i) {
            $bytes .= \chr((\ord($packet[$pnOffset + $i]) ^ \ord($mask[1 + $i])) & 0xff);
        }

        return $bytes;
    }

    private static function connectionIds(string $dcid, string $scid): string
    {
        return \chr(\strlen($dcid) & 0xff) . $dcid . \chr(\strlen($scid) & 0xff) . $scid;
    }

    /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
    private static function parse(string $packet, int $shortDcidLength): ?array
    {
        if ($packet === '') {
            return null;
        }

        $first = \ord($packet[0]);

        if (($first & 0x80) === 0) {
            if (($first & 0x40) === 0 || \strlen($packet) < 1 + $shortDcidLength) {
                return null;
            }

            return ['type' => PacketType::OneRtt, 'dcid' => substr($packet, 1, $shortDcidLength), 'scid' => '', 'token' => '', 'offset' => 1 + $shortDcidLength, 'end' => \strlen($packet)];
        }

        try {
            return self::parseLong($packet, $first);
        } catch (ProtocolError) {
            return null;
        }
    }

    /** @return array{type: PacketType, dcid: string, scid: string, token: string, offset: int, end: int}|null */
    private static function parseLong(string $packet, int $first): ?array
    {
        $buffer = new Buffer($packet);
        $buffer->u8();
        $version = $buffer->u32();

        if ($version !== 0 && $version !== self::VERSION) {
            return null;
        }

        $dcid = $buffer->bytes($buffer->u8());
        $scid = $buffer->bytes($buffer->u8());

        if ($version === 0) {
            return ['type' => PacketType::VersionNegotiation, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
        }

        if (($first & 0x40) === 0 || \strlen($dcid) > self::MAX_CONNECTION_ID_LENGTH || \strlen($scid) > self::MAX_CONNECTION_ID_LENGTH) {
            return null;
        }

        $type = match (($first >> 4) & 0x03) {
            0 => PacketType::Initial,
            1 => PacketType::ZeroRtt,
            2 => PacketType::Handshake,
            default => PacketType::Retry,
        };

        if ($type === PacketType::ZeroRtt) {
            return null;
        }

        if ($type === PacketType::Retry) {
            return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => '', 'offset' => $buffer->offset(), 'end' => \strlen($packet)];
        }

        $token = $type === PacketType::Initial ? $buffer->bytes($buffer->varint()) : '';
        $length = $buffer->varint();
        $offset = $buffer->offset();
        $buffer->bytes($length);

        return ['type' => $type, 'dcid' => $dcid, 'scid' => $scid, 'token' => $token, 'offset' => $offset, 'end' => $offset + $length];
    }
}
