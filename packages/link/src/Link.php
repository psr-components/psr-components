<?php

declare(strict_types=1);

namespace PsrComponents\Link;

use Override;
use Psr\Link\EvolvableLinkInterface;
use PsrComponents\Link\Internal\Rules;
use Stringable;

final readonly class Link implements EvolvableLinkInterface
{
    private string $href;

    /** @var list<string> */
    private array $rels;

    /** @var array<string, string|int|float|bool|list<string|int|float|bool>> */
    private array $attributes;

    /**
     * @param string|list<string> $rel
     * @param array<array-key, string|Stringable|int|float|bool|list<string|Stringable|int|float|bool>> $attributes
     */
    public function __construct(string|Stringable $href = '', string|array $rel = [], array $attributes = [])
    {
        $this->href = Rules::href((string) $href);
        $rels = [];

        foreach (\is_string($rel) ? [$rel] : $rel as $one) {
            $rels[Rules::rel($one)] = true;
        }

        $this->rels = array_keys($rels);
        $normalised = [];

        foreach ($attributes as $name => $value) {
            $normalised[(string) $name] = Rules::attribute((string) $name, $value);
        }

        $this->attributes = $normalised;
    }

    #[Override]
    public function getHref(): string
    {
        return $this->href;
    }

    #[Override]
    public function isTemplated(): bool
    {
        return preg_match('/\{[^{}]*\}/', $this->href) === 1;
    }

    /** @return list<string> */
    #[Override]
    public function getRels(): array
    {
        return $this->rels;
    }

    /** @return array<string, string|int|float|bool|list<string|int|float|bool>> */
    #[Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    #[Override]
    public function withHref(string|Stringable $href): static
    {
        return clone($this, ['href' => Rules::href((string) $href)]);
    }

    #[Override]
    public function withRel(string $rel): static
    {
        $rel = Rules::rel($rel);

        return \in_array($rel, $this->rels, true) ? $this : clone($this, ['rels' => [...$this->rels, $rel]]);
    }

    #[Override]
    public function withoutRel(string $rel): static
    {
        $canonical = str_contains($rel, ':') ? $rel : strtolower($rel);

        return clone($this, ['rels' => array_values(array_filter($this->rels, static fn(string $one): bool => $one !== $canonical))]);
    }

    /**
     * @param string|Stringable|int|float|bool|array<mixed> $value
     */
    #[Override]
    public function withAttribute(string $attribute, string|Stringable|int|float|bool|array $value): static
    {
        return clone($this, ['attributes' => [...$this->attributes, $attribute => Rules::attribute($attribute, $value)]]);
    }

    #[Override]
    public function withoutAttribute(string $attribute): static
    {
        $attributes = $this->attributes;
        unset($attributes[$attribute]);

        return clone($this, ['attributes' => $attributes]);
    }
}
