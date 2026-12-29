<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\RecordInterface;

final readonly class Txt implements RecordInterface
{
    /**
     * @internal
     *
     * @param list<string> $strings
     */
    public function __construct(
        #[Override]
        public string $name,
        #[Override]
        public int $type,
        #[Override]
        public int $ttl,
        #[Override]
        public string $data,
        public array $strings,
        public string $text,
    ) {}
}
