<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Fixtures;

use Closure;
use Override;
use PsrComponents\Cache\Internal\MemoryStore;
use PsrComponents\Cache\Internal\Store;

final class ScriptedStore implements Store
{
    public bool $writable = true;

    public bool $loseAdds = false;

    /** @var list<bool> */
    public array $locks = [];

    public bool $lockable = true;

    /** @var (Closure(int): void)|null */
    public ?Closure $onFetch = null;

    private int $fetches = 0;

    /** @var list<string> */
    public array $calls = [];

    public function __construct(public readonly MemoryStore $inner = new MemoryStore()) {}

    #[Override]
    public function scope(): string
    {
        return 'scripted:' . spl_object_id($this);
    }

    #[Override]
    public function one(string $key): array|int|null
    {
        $this->calls[] = 'fetch ' . $key;
        $this->onFetch?->__invoke(++$this->fetches);

        return $this->inner->one($key);
    }

    #[Override]
    public function fetch(array $keys): array
    {
        $this->calls[] = 'fetch ' . implode(',', $keys);
        $this->onFetch?->__invoke(++$this->fetches);

        return $this->inner->fetch($keys);
    }

    #[Override]
    public function store(array $entries, float $now): bool
    {
        $this->calls[] = 'store ' . implode(',', array_map(strval(...), array_keys($entries)));

        return $this->writable && $this->inner->store($entries, $now);
    }

    #[Override]
    public function delete(array $keys): bool
    {
        $this->calls[] = 'delete ' . implode(',', $keys);

        return $this->writable && $this->inner->delete($keys);
    }

    #[Override]
    public function add(string $key, int $value): bool
    {
        $this->calls[] = 'add ' . $key;

        if ($this->loseAdds) {
            $this->inner->add($key, 7);

            return false;
        }

        return $this->writable && $this->inner->add($key, $value);
    }

    #[Override]
    public function increment(string $key): ?int
    {
        $this->calls[] = 'increment ' . $key;

        return $this->writable ? $this->inner->increment($key) : null;
    }

    #[Override]
    public function lock(string $key): bool
    {
        $this->calls[] = 'lock ' . $key;

        return $this->locks === [] ? $this->lockable : array_shift($this->locks);
    }

    #[Override]
    public function unlock(string $key): void
    {
        $this->calls[] = 'unlock ' . $key;
    }

    #[Override]
    public function clear(): bool
    {
        $this->calls[] = 'clear';

        return $this->writable && $this->inner->clear();
    }

    /**
     * @param list{0: mixed, 1?: bool, 2?: float|null, 3?: float, 4?: array<array-key, int>} $entry
     */
    public function put(string $key, array $entry): void
    {
        $this->inner->store([$key => $entry], 0.0);
    }
}
