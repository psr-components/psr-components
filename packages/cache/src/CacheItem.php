<?php

declare(strict_types=1);

namespace PsrComponents\Cache;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Clock\ClockInterface;
use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Internal\Keys;

final class CacheItem implements CacheItemInterface
{
    public private(set) ?DateTimeImmutable $expiration;

    /**
     * @param list<string> $tags
     */
    private function __construct(
        private readonly string $key,
        private readonly ClockInterface $clock,
        private readonly ?int $defaultLifetime,
        private mixed $value = null,
        private readonly bool $hit = false,
        ?DateTimeImmutable $expiration = null,
        public private(set) array $tags = [],
    ) {
        $this->expiration = $hit ? $expiration : $this->defaultExpiration();
    }

    #[Override]
    public function getKey(): string
    {
        return $this->key;
    }

    #[Override]
    public function get(): mixed
    {
        return $this->value;
    }

    #[Override]
    public function isHit(): bool
    {
        return $this->hit;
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
        $this->expiration = $expiration instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($expiration) : $this->defaultExpiration();

        return $this;
    }

    #[Override]
    public function expiresAfter(int|DateInterval|null $time): static
    {
        if ($time === null) {
            return $this->expiresAt(null);
        }

        $now = $this->clock->now();

        return $this->expiresAt($time instanceof DateInterval ? $now->add($time) : $now->modify(sprintf('%+d seconds', $time)));
    }

    /**
     * @throws InvalidTag
     */
    public function tag(string ...$tags): static
    {
        foreach ($tags as $tag) {
            Keys::tag($tag);
        }

        $this->tags = array_values(array_unique([...$this->tags, ...$tags]));

        return $this;
    }

    private function defaultExpiration(): ?DateTimeImmutable
    {
        return $this->defaultLifetime === null ? null : $this->clock->now()->modify(sprintf('%+d seconds', $this->defaultLifetime));
    }
}
