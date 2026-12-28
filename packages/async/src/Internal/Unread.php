<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Unread
{
    public const int LIMIT = 65_536;

    /** @param resource $stream */
    public static function drain(mixed $stream): int
    {
        $taken = 0;
        Warnings::start();

        try {
            while ($taken < self::LIMIT) {
                $bytes = fread($stream, self::LIMIT - $taken);

                if ($bytes === false || $bytes === '') {
                    break;
                }

                $taken += strlen($bytes);
            }
        } finally {
            Warnings::stop();
        }

        return $taken;
    }
}
