<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidUri extends InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $value,
        public readonly string $component = 'URI',
        public readonly string $reason = '',
    ) {
        $shown = addcslashes($component === 'URI' ? self::redact($value) : $value, "\0..\37\177");

        parent::__construct($component === 'URI'
            ? "Cannot parse \"{$shown}\" as a URI; check its scheme, host and port against RFC 3986."
            : "\"{$shown}\" is not a valid {$component}: " . addcslashes($reason, "\0..\37\177") . '.');
    }

    private static function redact(string $uri): string
    {
        $start = strpos($uri, '//');
        $end = strrpos($uri, '@');

        return $start === false || $end === false || $end < $start ? $uri : substr($uri, 0, $start + 2) . '***' . substr($uri, $end);
    }
}
