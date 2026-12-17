<?php

declare(strict_types=1);

namespace PsrComponents\Log\Tests\Fixtures;

use JsonSerializable;
use Override;
use RuntimeException;

final class BrokenPayload implements JsonSerializable
{
    #[Override]
    public function jsonSerialize(): never
    {
        throw new RuntimeException('broken');
    }
}
