<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\RecordInterface;

final readonly class Naptr implements RecordInterface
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
        public int $order,
        public int $preference,
        public string $flags,
        public string $services,
        public string $regexp,
        public string $replacement,
    ) {}

    public static function of(string $name, int $order, int $preference, string $flags, string $services, string $regexp = '', string $replacement = '.', int $ttl = 300): self
    {
        $replacement = Fields::name('replacement', $replacement);
        $data = pack('n2', Fields::number('order', $order, 16), Fields::number('preference', $preference, 16))
            . Fields::string('flags', $flags)
            . Fields::string('services', $services)
            . Fields::string('regexp', $regexp)
            . Names::wire($replacement);

        return new self(Fields::name('name', $name), 35, Fields::ttl($ttl), $data, $order, $preference, $flags, $services, $regexp, $replacement);
    }
}
