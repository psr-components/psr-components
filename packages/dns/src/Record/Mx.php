<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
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

    public static function of(string $name, int $preference, string $exchange, int $ttl = 300): self
    {
        $exchange = Fields::name('exchange', $exchange);
        $data = pack('n', Fields::number('preference', $preference, 16)) . Names::wire($exchange);

        return new self(Fields::name('name', $name), 15, Fields::ttl($ttl), $data, $preference, $exchange);
    }
}
