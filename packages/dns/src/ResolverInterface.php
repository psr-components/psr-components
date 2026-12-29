<?php

declare(strict_types=1);

namespace PsrComponents\Dns;

interface ResolverInterface
{
    /** @return non-empty-list<string> */
    public function resolve(string $name): array;

    /** @return list<RecordInterface> */
    public function query(string $name, int $type): array;
}
