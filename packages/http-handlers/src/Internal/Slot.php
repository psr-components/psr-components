<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Internal;

use Psr\Http\Server\RequestHandlerInterface;

/**
 * @internal
 */
final class Slot
{
    /** @var array{RequestHandlerInterface, RequestHandlerInterface}|null */
    public ?array $chain = null;
}
