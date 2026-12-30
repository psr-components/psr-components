<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

/** @internal */
final class Encoder
{
    private const string OPT = "\x00\x00\x29\x04\xd0\x00\x00\x00\x00\x00\x00";

    public static function query(int $id, string $name, int $type, bool $edns = true): string
    {
        return pack('n6', $id, 0x0100, 1, 0, 0, $edns ? 1 : 0) . Names::wire($name) . pack('n2', $type, 1) . ($edns ? self::OPT : '');
    }

    public static function message(Message $message): string
    {
        $bytes = pack('n6', $message->id, $message->flags, $message->name === null ? 0 : 1, \count($message->answers), \count($message->authority), \count($message->additional) + ($message->udpSize === null ? 0 : 1));

        if ($message->name !== null) {
            $bytes .= Names::wire($message->name) . pack('n2', $message->type, 1);
        }

        foreach ([...$message->answers, ...$message->authority, ...$message->additional] as $record) {
            $bytes .= Names::wire($record->name) . pack('nnNn', $record->type, 1, $record->ttl, \strlen($record->data)) . $record->data;
        }

        return $message->udpSize === null ? $bytes : $bytes . self::opt($message->udpSize, $message->rcode);
    }

    private static function opt(int $size, int $rcode): string
    {
        return pack('xnnNn', 41, $size, $rcode >> 4 << 24, 0);
    }
}
