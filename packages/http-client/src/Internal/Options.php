<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use PsrComponents\Http\Client\Exceptions\InvalidOption;

/**
 * @internal
 */
final class Options
{
    /**
     * @param array<mixed> $redact
     * @return list<string>
     */
    public static function redact(array $redact): array
    {
        $names = [];

        foreach (array_values($redact) as $index => $name) {
            if (!is_string($name)) {
                throw new InvalidOption('redact', sprintf("must hold only header names; item %d is %s. Pass a list of strings, such as ['X-Api-Key']", $index, get_debug_type($name)));
            }

            $names[] = $name;
        }

        return $names;
    }
}
