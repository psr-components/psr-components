<?php

declare(strict_types=1);

namespace PsrComponents\Link;

use Error;
use NoDiscard;
use Override;
use Psr\Link\EvolvableLinkInterface;
use PsrComponents\Link\Internal\Rules;
use Stringable;

final class Link implements EvolvableLinkInterface
{
    private string $href;

    /** @var list<string> */
    private array $rels;

    /** @var array<array-key, string|int|float|bool|list<string|int|float|bool>> */
    private array $attributes;

    /**
     * @param string|list<string> $rel
     * @param array<array-key, string|Stringable|int|float|bool|list<string|Stringable|int|float|bool>> $attributes
     */
    public function __construct(string|Stringable $href = '', string|array $rel = [], array $attributes = [])
    {
        if (isset($this->href)) {
            throw new Error(\sprintf('Cannot modify readonly property %s::$href', self::class));
        }

        $href = (string) $href;
        $checked = $href;
        $known = [];

        foreach ($attributes as $name => $value) {
            if (!\is_string($value) || !isset(Rules::$names[$name])) {
                $known = null;

                break;
            }

            $checked .= $value;
            $known[$name] = $value;
        }

        $plain = preg_match('/[\x00\r\n\x80-\xff]/', $checked) === 0;
        $this->href = $plain || preg_match('/[\x00\r\n\x80-\xff]/', $href) === 0 ? $href : Rules::href($href);

        if (\is_string($rel)) {
            $this->rels = [Rules::$rels[$rel] ?? Rules::rel($rel)];
        } else {
            $rels = [];

            foreach ($rel as $one) {
                $one = Rules::$rels[$one] ?? Rules::rel($one);

                if (!\in_array($one, $rels, true)) {
                    $rels[] = $one;
                }
            }

            $this->rels = $rels;
        }

        if ($known !== null) {
            if (!$plain) {
                foreach ($known as $name => $value) {
                    Rules::attribute((string) $name, $value);
                }
            }

            $this->attributes = $known;

            return;
        }

        $normalised = [];

        foreach ($attributes as $name => $value) {
            $normalised[$name] = \is_string($value) && isset(Rules::$names[$name]) && preg_match('/[\x00\r\n\x80-\xff]/', $value) === 0 ? $value : Rules::attribute((string) $name, $value);
        }

        $this->attributes = $normalised;
    }

    /**
     * @return array{href: string, rels: list<string>, attributes: array<array-key, string|int|float|bool|list<string|int|float|bool>>}
     */
    public function __serialize(): array
    {
        return ['href' => $this->href, 'rels' => $this->rels, 'attributes' => $this->attributes];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $href = $data['href'] ?? null;
        $rels = $data['rels'] ?? null;
        $attributes = $data['attributes'] ?? null;

        if (!\is_string($href) || !\is_array($rels) || !\is_array($attributes)) {
            throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
        }

        $this->href = Rules::href($href);
        $this->rels = [];
        $this->attributes = [];

        foreach ($rels as $rel) {
            if (!\is_string($rel)) {
                throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
            }

            $rel = Rules::rel($rel);

            if (!\in_array($rel, $this->rels, true)) {
                $this->rels[] = $rel;
            }
        }

        foreach ($attributes as $name => $value) {
            $this->attributes[$name] = Rules::attribute((string) $name, $value);
        }
    }

    #[Override]
    public function getHref(): string
    {
        return $this->href;
    }

    #[Override]
    public function isTemplated(): bool
    {
        return str_contains($this->href, '{') && preg_match('/\{[^{}]*\}/', $this->href) === 1;
    }

    /** @return list<string> */
    #[Override]
    public function getRels(): array
    {
        return $this->rels;
    }

    /** @return array<array-key, string|int|float|bool|list<string|int|float|bool>> */
    #[Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    #[Override]
    #[NoDiscard]
    public function withHref(string|Stringable $href): static
    {
        $href = (string) $href;
        $new = clone $this;
        $new->href = preg_match('/[\x00\r\n\x80-\xff]/', $href) === 0 ? $href : Rules::href($href);

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withRel(string $rel): static
    {
        $rel = Rules::rel($rel);

        if (\in_array($rel, $this->rels, true)) {
            return $this;
        }

        $new = clone $this;
        $new->rels[] = $rel;

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withoutRel(string $rel): static
    {
        $canonical = Rules::canonical($rel);

        $new = clone $this;
        $new->rels = array_values(array_filter($this->rels, static fn(string $one): bool => $one !== $canonical));

        return $new;
    }

    /**
     * @param string|Stringable|int|float|bool|array<mixed> $value
     */
    #[Override]
    #[NoDiscard]
    public function withAttribute(string $attribute, string|Stringable|int|float|bool|array $value): static
    {
        $new = clone $this;
        $new->attributes[$attribute] = \is_string($value) && isset(Rules::$names[$attribute]) && preg_match('/[\x00\r\n\x80-\xff]/', $value) === 0 ? $value : Rules::attribute($attribute, $value);

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withoutAttribute(string $attribute): static
    {
        $new = clone $this;
        unset($new->attributes[$attribute]);

        return $new;
    }
}
