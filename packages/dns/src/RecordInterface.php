<?php

declare(strict_types=1);

namespace PsrComponents\Dns;

interface RecordInterface
{
    public string $name { get; }

    public int $type { get; }

    public int $ttl { get; }

    public string $data { get; }
}
