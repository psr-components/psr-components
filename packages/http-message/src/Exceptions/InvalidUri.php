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
            ? "Cannot parse \"{$value}\" as a URI; check its scheme, host and port against RFC 3986."
            : "\"{$value}\" is not a valid {$component}: {$reason}.");
    }
}
