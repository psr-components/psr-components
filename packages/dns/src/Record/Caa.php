<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\RecordInterface;

final readonly class Caa implements RecordInterface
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
        public bool $critical,
        public string $tag,
        public string $value,
    ) {}

    public static function of(string $name, string $tag, string $value, bool $critical = false, int $ttl = 300): self
    {
        if ($tag === '') {
            throw new InvalidOption('tag', 'is empty, and a CAA record needs a tag');
        }

        $data = ($critical ? "\x80" : "\x00") . Fields::string('tag', $tag) . $value;

        return new self(Fields::name('name', $name), 257, Fields::ttl($ttl), Fields::data('value', $data), $critical, $tag, $value);
    }
}
