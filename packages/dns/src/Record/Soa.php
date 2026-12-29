<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\RecordInterface;

final readonly class Soa implements RecordInterface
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
        public string $primary,
        public string $mailbox,
        public int $serial,
        public int $refresh,
        public int $retry,
        public int $expire,
        public int $minimum,
    ) {}
}
