<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use APCUIterator;
use Closure;
use Override;
use PsrComponents\Cache\Exceptions\ApcuUnavailable;

/**
 * @internal
 * @psalm-import-type Entry from Store
 */
final class ApcuStore implements Store
{
    private readonly string $prefix;

    /** @var array<string, int> */
    private array $tokens = [];

    /**
     * @param (Closure(): bool)|null $available
     * @throws ApcuUnavailable
     */
    public function __construct(private readonly string $namespace, private readonly float $lockTimeout, ?Closure $available = null)
    {
        $available ??= static fn(): bool => extension_loaded('apcu') && apcu_enabled();

        if (!$available()) {
            throw new ApcuUnavailable(extension_loaded('apcu'));
        }

        $this->prefix = 'psrc:' . $namespace . ':';
    }

    #[Override]
    public function scope(): string
    {
        return 'apcu:' . $this->namespace;
    }

    #[Override]
    public function one(string $key): array|int|null
    {
        $value = apcu_fetch($this->prefix . $key);

        return is_array($value) && array_is_list($value) && count($value) === 1 ? $value : self::decode($value);
    }

    #[Override]
    public function fetch(array $keys): array
    {
        if (count($keys) === 1) {
            $value = $this->one($keys[0]);

            return $value === null ? [] : [$keys[0] => $value];
        }

        $prefixed = array_map(fn(string $key): string => $this->prefix . $key, $keys);
        $values = apcu_fetch($prefixed);
        $found = [];

        foreach ($keys as $index => $key) {
            $value = self::decode(is_array($values) ? $values[$prefixed[$index]] ?? null : null);

            if ($value !== null) {
                $found[$key] = $value;
            }
        }

        return $found;
    }

    #[Override]
    public function store(array $entries, float $now): bool
    {
        $groups = [];

        foreach ($entries as $key => $entry) {
            $expiresAt = $entry[2] ?? null;
            $ttl = $expiresAt === null ? 0 : max(1, (int) ceil($expiresAt - $now));
            $groups[$ttl][$this->prefix . $key] = $entry;
        }

        $stored = true;

        foreach ($groups as $ttl => $values) {
            $stored = apcu_store($values, null, $ttl) === [] && $stored;
        }

        return $stored;
    }

    #[Override]
    public function delete(array $keys): bool
    {
        apcu_delete(array_map(fn(string $key): string => $this->prefix . $key, $keys));

        return true;
    }

    #[Override]
    public function add(string $key, int $value): bool
    {
        return apcu_add($this->prefix . $key, $value);
    }

    #[Override]
    public function increment(string $key): ?int
    {
        $key = $this->prefix . $key;

        do {
            $current = apcu_fetch($key);

            if (!is_int($current)) {
                return null;
            }
        } while (!apcu_cas($key, $current, $current + 1));

        return $current + 1;
    }

    #[Override]
    public function lock(string $key): bool
    {
        $token = random_int(1, PHP_INT_MAX);

        if (!apcu_add($this->prefix . 'lock@' . $key, $token, (int) ceil($this->lockTimeout))) {
            return false;
        }

        $this->tokens[$key] = $token;

        return true;
    }

    #[Override]
    public function unlock(string $key): void
    {
        $lock = $this->prefix . 'lock@' . $key;

        if (apcu_fetch($lock) === ($this->tokens[$key] ?? null)) {
            apcu_delete($lock);
        }

        unset($this->tokens[$key]);
    }

    #[Override]
    public function clear(): bool
    {
        apcu_delete(new APCUIterator('/^' . preg_quote($this->prefix, '/') . '/', APC_ITER_KEY));

        return true;
    }

    /**
     * @return Entry|int|null
     */
    private static function decode(mixed $value): array|int|null
    {
        if (!is_array($value)) {
            return is_int($value) ? $value : null;
        }

        if (!array_is_list($value)) {
            return null;
        }

        if (count($value) === 1) {
            return $value;
        }

        if (count($value) === 4) {
            return is_bool($value[1]) && ($value[2] === null || is_float($value[2])) && is_float($value[3]) ? $value : null;
        }

        if (count($value) !== 5 || !is_bool($value[1]) || ($value[2] !== null && !is_float($value[2])) || !is_float($value[3]) || !is_array($value[4])) {
            return null;
        }

        $tags = [];

        foreach ($value[4] as $tag => $version) {
            if (!is_int($version)) {
                return null;
            }

            $tags[$tag] = $version;
        }

        return [$value[0], $value[1], $value[2], $value[3], $tags];
    }
}
