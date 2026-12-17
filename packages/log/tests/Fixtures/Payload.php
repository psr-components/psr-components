<?php

declare(strict_types=1);

namespace PsrComponents\Log\Tests\Fixtures;

use JsonSerializable;
use Override;

final class Payload implements JsonSerializable
{
    /** @return array<string, int> */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['a' => 1];
    }
}
