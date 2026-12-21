<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use RuntimeException;

/**
 * @internal
 */
final class Oversized extends RuntimeException
{
    /** @param list<array{string, string}> $fields */
    public static function check(array $fields, ?int $limit, string $setting): void
    {
        $size = array_sum(array_map(static fn(array $field): int => \strlen($field[0]) + \strlen($field[1]) + 32, $fields));

        if ($limit !== null && $size > $limit) {
            throw new self(sprintf('its header fields take %d bytes counted as the server counts them (each name and value plus 32), above the %d bytes the server accepts in %s. Send fewer or shorter headers', $size, $limit, $setting));
        }
    }
}
