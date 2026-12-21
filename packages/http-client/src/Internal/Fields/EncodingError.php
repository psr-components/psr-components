<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Fields;

use RuntimeException;

/**
 * @internal
 */
final class EncodingError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $tooLong = false)
    {
        parent::__construct($message);
    }

    public function of(string $subject): string
    {
        return sprintf('%s cannot be decoded because %s', $subject, $this->getMessage());
    }
}
