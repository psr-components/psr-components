<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidUri extends InvalidArgumentException
{
    public function __construct(
        public readonly string $value,
        public readonly string $component = 'URI',
        string $reason = '',
    ) {
        parent::__construct($component === 'URI'
            ? 'Cannot parse "' . self::redact($value) . '" as a URI; check its scheme, host and port against RFC 3986.'
            : "\"{$value}\" is not a valid {$component}: {$reason}.");
    }

    private static function redact(string $uri): string
    {
        $start = strpos($uri, '//');
        $end = strrpos($uri, '@');

        return $start === false || $end === false || $end < $start ? $uri : substr($uri, 0, $start + 2) . '***' . substr($uri, $end);
    }
}
