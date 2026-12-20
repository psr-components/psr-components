<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidHeader extends InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $name,
        public readonly ?string $value = null,
        public readonly ?string $type = null,
    ) {
        $label = addcslashes($name, "\0..\37\177");

        parent::__construct(match (true) {
            $type !== null => "The value of header \"{$label}\" must be a string, a number or a non-empty list of them; got {$type}.",
            $value !== null => "The value of header \"{$label}\" contains a character HTTP does not allow, such as a line break; remove it or encode it.",
            default => "\"{$label}\" is not a valid header name; use letters, digits and !#$%&'*+-.^_`|~ only.",
        });
    }
}
