<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use Throwable;

final class Cids
{
    public static function cid(int $n): string
    {
        return str_repeat(chr($n), 8);
    }

    public static function token(int $n): string
    {
        return str_repeat(chr(0x80 + $n), 16);
    }

    public static function frame(int $sequence, int $retirePriorTo = 0): NewConnectionId
    {
        return new NewConnectionId($sequence, $retirePriorTo, self::cid($sequence), self::token($sequence));
    }

    public static function failure(callable $run): ?ProtocolError
    {
        try {
            $run();
        } catch (ProtocolError $error) {
            return $error;
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    public static function code(callable $run): ?int
    {
        return self::failure($run)?->getCode();
    }

    public static function limit(): int
    {
        return TransportError::ConnectionIdLimitError->value;
    }
}
