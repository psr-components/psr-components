<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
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

    public static function of(
        string $name,
        string $primary,
        string $mailbox,
        int $serial = 1,
        int $refresh = 7_200,
        int $retry = 3_600,
        int $expire = 1_209_600,
        int $minimum = 3_600,
        int $ttl = 300,
    ): self {
        $primary = Fields::name('primary', $primary);
        $mailbox = Fields::name('mailbox', $mailbox);
        $numbers = pack(
            'N5',
            Fields::number('serial', $serial, 32),
            Fields::number('refresh', $refresh, 32),
            Fields::number('retry', $retry, 32),
            Fields::number('expire', $expire, 32),
            Fields::number('minimum', $minimum, 32),
        );

        return new self(Fields::name('name', $name), 6, Fields::ttl($ttl), Names::wire($primary) . Names::wire($mailbox) . $numbers, $primary, $mailbox, $serial, $refresh, $retry, $expire, $minimum);
    }
}
