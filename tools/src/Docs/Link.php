<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Docs;

final readonly class Link
{
    public function __construct(
        public string $file,
        public int $line,
        public string $target,
    ) {}
}
