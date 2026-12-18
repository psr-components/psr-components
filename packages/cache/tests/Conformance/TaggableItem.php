<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\TagInterop\TaggableCacheItemInterface;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Override;
use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Internal\Items;
use PsrComponents\Cache\Internal\Keys;
use PsrComponents\Clock\SystemClock;

final class TaggableItem implements TaggableCacheItemInterface
{
    /** @var list<string> */
    private array $tags = [];

    private mixed $value;

    private ?DateTimeImmutable $expiration;

    public function __construct(public readonly CacheItem $inner)
    {
        $this->value = $inner->get();
        $this->expiration = $inner->expiration;
    }

    #[Override]
    public function getKey(): string
    {
        return $this->inner->getKey();
    }

    #[Override]
    public function get(): mixed
    {
        return $this->value;
    }

    #[Override]
    public function isHit(): bool
    {
        return $this->inner->isHit();
    }

    #[Override]
    public function set(mixed $value): static
    {
        $this->value = $value;

        return $this;
    }

    #[Override]
    public function expiresAt(?DateTimeInterface $expiration): static
    {
        $this->expiration = $expiration === null ? null : DateTimeImmutable::createFromInterface($expiration);

        return $this;
    }

    #[Override]
    public function expiresAfter(int|DateInterval|null $time): static
    {
        $now = new DateTimeImmutable();

        return $this->expiresAt(match (true) {
            $time === null => null,
            $time instanceof DateInterval => $now->add($time),
            default => $now->modify(sprintf('%+d seconds', $time)),
        });
    }

    #[Override]
    public function getPreviousTags(): array
    {
        return array_combine($this->inner->tags, $this->inner->tags);
    }

    #[Override]
    public function setTags(array $tags): static
    {
        foreach ($tags as $tag) {
            Keys::tag(is_string($tag) ? $tag : throw new InvalidTag(get_debug_type($tag), 'is not a string'));
        }

        $this->tags = array_values($tags);

        return $this;
    }

    public function toInner(): CacheItem
    {
        return Items::miss($this->getKey(), new SystemClock())->set($this->value)->expiresAt($this->expiration)->tag(...$this->tags);
    }
}
