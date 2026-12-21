<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final class Frames
{
    public static function encode(int $type, string $payload): string
    {
        return VarInt::encode($type) . VarInt::encode(strlen($payload)) . $payload;
    }

    /**
     * @param array<int, int> $settings
     */
    public static function settings(array $settings): string
    {
        $payload = '';

        foreach ($settings as $identifier => $value) {
            $payload .= VarInt::encode($identifier) . VarInt::encode($value);
        }

        return self::encode(FrameType::SETTINGS, $payload);
    }

    /**
     * @return array<int, int>
     */
    public static function parseSettings(string $payload): array
    {
        $settings = [];
        $offset = 0;

        while ($offset < strlen($payload)) {
            $identifier = VarInt::read($payload, $offset);
            $value = VarInt::read($payload, $offset);

            if ($identifier === null || $value === null) {
                throw new ProtocolError(ErrorCode::FrameError, 'The server sent a SETTINGS frame that ends in the middle of a setting; it must carry whole identifier and value pairs.');
            }

            if ($identifier === 0x00 || ($identifier >= 0x02 && $identifier <= 0x05)) {
                throw new ProtocolError(ErrorCode::SettingsError, sprintf('The server sent the HTTP/2 setting 0x%x in SETTINGS, which HTTP/3 forbids; a server must not send it.', $identifier));
            }

            if (isset($settings[$identifier])) {
                throw new ProtocolError(ErrorCode::SettingsError, sprintf('The server sent setting 0x%x twice in SETTINGS; each identifier may appear once.', $identifier));
            }

            $settings[$identifier] = $value;
        }

        return $settings;
    }

    public static function parseGoaway(string $payload): int
    {
        $offset = 0;
        $id = VarInt::read($payload, $offset);

        if ($id === null || $offset !== strlen($payload)) {
            throw new ProtocolError(ErrorCode::FrameError, 'The server sent a GOAWAY frame whose payload is not exactly one variable-length integer.');
        }

        return $id;
    }
}
