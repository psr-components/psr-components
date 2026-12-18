<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Events;

final readonly class TagsInvalidated
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $namespace,
        public array $tags,
    ) {}
}
