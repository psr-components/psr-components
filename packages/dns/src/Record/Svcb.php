<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\RecordInterface;

final readonly class Svcb implements RecordInterface
{
    /**
     * @internal
     *
     * @param list<string> $alpn
     * @param list<string> $ipv4Hints
     * @param list<string> $ipv6Hints
     * @param array<int, string> $params
     */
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
        public string $target,
        public array $alpn,
        public bool $defaultAlpn,
        public ?int $port,
        public array $ipv4Hints,
        public array $ipv6Hints,
        public ?string $ech,
        public array $params,
    ) {}
}
