<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Internal;

use DateInterval;
use DateTimeImmutable;

/**
 * @internal
 */
final class Ttl
{
    public static function past(int|DateInterval|null $ttl): bool
    {
        if ($ttl instanceof DateInterval) {
            $epoch = new DateTimeImmutable('@0');

            return $epoch->add($ttl) <= $epoch;
        }

        return $ttl !== null && $ttl <= 0;
    }
}
