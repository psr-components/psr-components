<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\RecordInterface;

/** @internal */
final class Decoder
{
    /** @return array{int, int, string, int}|null */
    public static function peek(string $bytes): ?array
    {
        try {
            $header = self::header($bytes);

            if ($header['questions'] !== 1) {
                return null;
            }

            [$name, $type] = self::question($bytes);
        } catch (Malformed) {
            return null;
        }

        return [$header['id'], $header['flags'], $name, $type];
    }

    public static function message(string $bytes): Message
    {
        $header = self::header($bytes);

        if ($header['questions'] > 1) {
            throw new Malformed('there is more than one question');
        }

        [$name, $type, $offset] = $header['questions'] === 1 ? self::question($bytes) : [null, 0, 12];
        $rcode = $header['flags'] & 0xf;
        $udpSize = null;
        $records = [[], [], []];

        foreach ([$header['answers'], $header['authority'], $header['additional']] as $section => $count) {
            while ($count-- > 0) {
                if ($name !== null && ($bytes[$offset] ?? '') === "\xc0" && ($bytes[$offset + 1] ?? '') === "\x0c") {
                    $owner = $name;
                    $offset += 2;
                } else {
                    [$owner, $offset] = Names::read($bytes, $offset);
                }

                $fields = self::fields($bytes, $offset);
                $offset += 10;

                if ($fields['type'] === 41) {
                    $udpSize = $fields['class'];
                    $rcode = ($header['flags'] & 0xf) | ($fields['ttl'] >> 24 << 4);
                } elseif ($fields['class'] === 1) {
                    $records[$section][] = Records::at($owner, $fields['type'], $fields['ttl'] > 0x7fffffff ? 0 : $fields['ttl'], $bytes, $offset, $fields['length']);
                }

                $offset += $fields['length'];
            }
        }

        return new Message($header['id'], $header['flags'], $rcode, $name, $type, $records[0], $records[1], $records[2], $udpSize);
    }

    public static function record(string $bytes): RecordInterface
    {
        [$name, $offset] = Names::read($bytes, 0);
        $fields = self::fields($bytes, $offset);

        if ($offset + 10 + $fields['length'] !== \strlen($bytes)) {
            throw new Malformed('bytes follow a record that should stand alone');
        }

        if ($fields['class'] !== 1) {
            throw new Malformed('a record is not of class IN');
        }

        return Records::from($name, $fields['type'], $fields['ttl'] > 0x7fffffff ? 0 : $fields['ttl'], substr($bytes, $offset + 10));
    }

    /** @return array{id: int, flags: int, questions: int, answers: int, authority: int, additional: int} */
    private static function header(string $bytes): array
    {
        /** @var array{id: int, flags: int, questions: int, answers: int, authority: int, additional: int}|false $header */
        $header = \strlen($bytes) < 12 ? false : unpack('nid/nflags/nquestions/nanswers/nauthority/nadditional', $bytes);

        return $header === false ? throw new Malformed('the header is cut off') : $header;
    }

    /** @return array{string, int, int} */
    private static function question(string $bytes): array
    {
        [$name, $offset] = Names::read($bytes, 12);

        /** @var array{type: int, class: int}|false $question */
        $question = $offset + 4 > \strlen($bytes) ? false : unpack('ntype/nclass', $bytes, $offset);

        if ($question === false) {
            throw new Malformed('the question is cut off');
        }

        if ($question['class'] !== 1) {
            throw new Malformed('the question is not of class IN');
        }

        return [$name, $question['type'], $offset + 4];
    }

    /** @return array{type: int, class: int, ttl: int, length: int} */
    private static function fields(string $bytes, int $offset): array
    {
        /** @var array{type: int, class: int, ttl: int, length: int}|false $fields */
        $fields = $offset + 10 > \strlen($bytes) ? false : unpack('ntype/nclass/Nttl/nlength', $bytes, $offset);

        if ($fields === false) {
            throw new Malformed('a record is cut off');
        }

        if ($offset + 10 + $fields['length'] > \strlen($bytes)) {
            throw new Malformed('the data of a record runs past the end of the message');
        }

        return $fields;
    }
}
