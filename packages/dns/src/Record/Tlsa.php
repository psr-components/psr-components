<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\RecordInterface;

final readonly class Tlsa implements RecordInterface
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
        public int $usage,
        public int $selector,
        public int $matching,
        public string $certificate,
    ) {}

    public static function of(string $name, int $usage, int $selector, int $matching, string $certificate, int $ttl = 300): self
    {
        $data = Fields::byte('usage', $usage) . Fields::byte('selector', $selector) . Fields::byte('matching', $matching) . $certificate;

        return new self(Fields::name('name', $name), 52, Fields::ttl($ttl), Fields::data('certificate', $data), $usage, $selector, $matching, $certificate);
    }
}
