<?php

declare(strict_types=1);

namespace PsrComponents\Widget\Exceptions;

use RuntimeException;

final class WidgetBroken extends RuntimeException
{
    public function __construct(public readonly int $size)
    {
        parent::__construct("Widget of size {$size} broke.");
    }
}
