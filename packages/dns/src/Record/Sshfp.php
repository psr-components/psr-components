<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\RecordInterface;

final readonly class Sshfp implements RecordInterface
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
        public int $algorithm,
        public int $fingerprintType,
        public string $fingerprint,
    ) {}

    public static function of(string $name, int $algorithm, int $fingerprintType, string $fingerprint, int $ttl = 300): self
    {
        $data = Fields::byte('algorithm', $algorithm) . Fields::byte('fingerprintType', $fingerprintType) . $fingerprint;

        return new self(Fields::name('name', $name), 44, Fields::ttl($ttl), Fields::data('fingerprint', $data), $algorithm, $fingerprintType, $fingerprint);
    }
}
