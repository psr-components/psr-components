<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Http\Client\NetworkFailure;
use RuntimeException;

/**
 * @internal
 */
final class Failure extends RuntimeException
{
    public function __construct(public readonly NetworkFailure $failure, string $detail, public readonly ?bool $sent = null, public readonly bool $stale = false)
    {
        parent::__construct($detail);
    }
}
