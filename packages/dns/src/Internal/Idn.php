<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use PsrComponents\Dns\Exceptions\InvalidName;

/** @internal */
final class Idn
{
    /** @var (Closure(string, int, int): (string|false))|false|null */
    public static Closure|false|null $converter = null;

    /**
     * @param non-empty-string $name
     * @psalm-taint-escape unserialize
     */
    public static function ascii(string $name): string
    {
        $convert = self::$converter ?? (\function_exists('idn_to_ascii') ? \idn_to_ascii(...) : false);

        if ($convert === false) {
            throw new InvalidName($name, 'has characters outside ASCII and ext-intl is not loaded; load ext-intl, or pass the name in its xn-- form');
        }

        $ascii = $convert($name, 28, 1);

        if (! \is_string($ascii)) {
            throw new InvalidName($name, 'cannot be written in ASCII by IDNA');
        }

        return $ascii;
    }
}
