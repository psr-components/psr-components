<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
final class RetryAfter
{
    public static function seconds(ResponseInterface $response, ClockInterface $clock): ?float
    {
        $value = trim($response->getHeaderLine('Retry-After'), " \t");

        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d+(?:\.\d+)?$/D', $value) === 1) {
            return (float) $value;
        }

        $date = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));

        if (!$date instanceof DateTimeImmutable || DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        return max(0.0, (float) $date->format('U.u') - (float) $clock->now()->format('U.u'));
    }
}
