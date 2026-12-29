<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Throwable;

/** @internal */
final readonly class Reply
{
    public function __construct(public string $server, public float $seconds, public ?Message $message = null, public ?Throwable $failure = null) {}
}
