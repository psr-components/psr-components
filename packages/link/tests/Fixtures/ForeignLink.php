<?php

declare(strict_types=1);

namespace PsrComponents\Link\Tests\Fixtures;

use Override;
use Psr\Link\LinkInterface;

final readonly class ForeignLink implements LinkInterface
{
    /**
     * @param list<string> $rels
     * @param array<string, mixed> $attributes
     */
    public function __construct(private string $href, private array $rels = [], private array $attributes = []) {}

    #[Override]
    public function getHref(): string
    {
        return $this->href;
    }

    #[Override]
    public function isTemplated(): bool
    {
        return false;
    }

    /** @return list<string> */
    #[Override]
    public function getRels(): array
    {
        return $this->rels;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }
}
