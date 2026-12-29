<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\RecordInterface;

final readonly class Dname implements RecordInterface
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
        public string $target,
    ) {}

    public static function of(string $name, string $target, int $ttl = 300): self
    {
        $target = Fields::name('target', $target);

        return new self(Fields::name('name', $name), 39, Fields::ttl($ttl), Names::wire($target), $target);
    }
}
