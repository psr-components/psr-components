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
use PsrComponents\Clock\SystemClock;

final class CacheItem implements CacheItemInterface
{
    public ?DateTimeImmutable $expiresAt {
        get => $this->explicit ? $this->until ?? $this->materialize() : $this->defaultExpiration();
    }

    /** @var list<string> */
    public private(set) array $tags = [];

    private string $key = '';

    private mixed $value = null;

    private ?DateTimeImmutable $until = null;

    private ?float $stamp = null;

    private bool $explicit;

    private function __construct(
        private readonly ClockInterface $clock,
        private readonly ?int $defaultLifetime,
        private readonly bool $hit,
    ) {
        $this->explicit = $hit;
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
        $this->until = $expiration instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($expiration) : null;
        $this->stamp = null;
        $this->explicit = $this->until instanceof DateTimeImmutable;

        return $this;
    }

    #[Override]
    public function expiresAfter(int|DateInterval|null $time): static
    {
        if ($time === null) {
            return $this->expiresAt(null);
        }

        if (is_int($time) && $this->clock instanceof SystemClock) {
            $this->until = null;
            $this->stamp = microtime(true) + (float) $time;
            $this->explicit = true;

            return $this;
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

    private function materialize(): ?DateTimeImmutable
    {
        if ($this->stamp === null) {
            return null;
        }

        $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $this->stamp));

        return $this->until = $time === false ? null : $time->setTimezone($this->clock->now()->getTimezone());
    }

    private function defaultExpiration(): ?DateTimeImmutable
    {
        return $this->defaultLifetime === null ? null : $this->clock->now()->modify(sprintf('%+d seconds', $this->defaultLifetime));
    }
}
