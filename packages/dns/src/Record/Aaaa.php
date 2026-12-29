<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\RecordInterface;

final readonly class Aaaa implements RecordInterface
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
        public string $address,
    ) {}

    public static function of(string $name, string $address, int $ttl = 300): self
    {
        $data = Fields::address('address', $address, true);

        return new self(Fields::name('name', $name), 28, Fields::ttl($ttl), $data, (string) inet_ntop($data));
    }
}
