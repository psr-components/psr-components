<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\RecordInterface;

final readonly class Mx implements RecordInterface
{
    /** @internal */
    public function __construct(
        #[Override]
        public string $name,
        #[Override]
        public int $type,
        #[Override]
        public int $ttl,
        #[Override]
        public string $data,
        public int $preference,
        public string $exchange,
    ) {}
}
