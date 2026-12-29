<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\RecordInterface;

final readonly class Ptr implements RecordInterface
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
        public string $host,
    ) {}

    public static function of(string $name, string $host, int $ttl = 300): self
    {
        $host = Fields::name('host', $host);

        return new self(Fields::name('name', $name), 12, Fields::ttl($ttl), Names::wire($host), $host);
    }
}
