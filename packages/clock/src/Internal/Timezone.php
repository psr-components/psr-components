<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Internal;

use DateInvalidTimeZoneException;
use DateTimeZone;
use PsrComponents\Clock\Exceptions\InvalidTimezone;

/**
 * @internal
 */
final class Timezone
{
    public static function from(DateTimeZone|string $timezone): DateTimeZone
    {
        if ($timezone instanceof DateTimeZone) {
            return $timezone;
        }

        if ('' === $timezone) {
            throw new InvalidTimezone($timezone);
        }

        try {
            return new DateTimeZone($timezone);
        } catch (DateInvalidTimeZoneException $exception) {
            throw new InvalidTimezone($timezone, $exception);
        }
    }
}
