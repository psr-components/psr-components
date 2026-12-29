<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\Exceptions\InvalidOption;

/** @internal */
final class Arpa
{
    public static function name(string $address): string
    {
        $packed = Config::packed($address);

        if ($packed === null) {
            throw new InvalidOption('address', \sprintf('is "%s", which is not an IP address', addcslashes($address, "\0..\37\177")));
        }

        if (\strlen($packed) === 4) {
            return implode('.', array_reverse(array_map(\ord(...), str_split($packed)))) . '.in-addr.arpa';
        }

        return implode('.', array_reverse(str_split(bin2hex(substr($packed, 0, 16))))) . '.ip6.arpa';
    }
}
