<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use PsrComponents\Http\Client\Exceptions\NetworkError;
use RuntimeException;

/**
 * @internal
 */
final class Retryable extends RuntimeException
{
    public function __construct(public readonly NetworkError $error, public readonly bool $unprocessed)
    {
        parent::__construct($error->getMessage(), 0, $error);
    }
}
