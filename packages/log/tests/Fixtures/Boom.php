<?php

declare(strict_types=1);

namespace PsrComponents\Log\Tests\Fixtures;

use Override;
use RuntimeException;
use Stringable;

final class Boom implements Stringable
{
    #[Override]
    public function __toString(): string
    {
        throw new RuntimeException('boom');
    }
}
