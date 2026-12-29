<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\RecordInterface;

final readonly class Srv implements RecordInterface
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
        public int $priority,
        public int $weight,
        public int $port,
        public string $target,
    ) {}

    public static function of(string $name, int $priority, int $weight, int $port, string $target, int $ttl = 300): self
    {
        $target = Fields::name('target', $target);
        $numbers = pack('n3', Fields::number('priority', $priority, 16), Fields::number('weight', $weight, 16), Fields::number('port', $port, 16));

        return new self(Fields::name('name', $name), 33, Fields::ttl($ttl), $numbers . Names::wire($target), $priority, $weight, $port, $target);
    }
}
