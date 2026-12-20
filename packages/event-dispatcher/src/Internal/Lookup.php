<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Internal;

use Closure;
use Psr\EventDispatcher\ListenerProviderInterface;
use PsrComponents\EventDispatcher\ListenerProvider;
use WeakMap;

/**
 * @internal
 */
final class Lookup
{
    /** @var array<string, list<Closure>> */
    public array $byClass = [];

    /** @var WeakMap<ListenerProvider, self>|null */
    private static ?WeakMap $providers = null;

    public static function register(ListenerProvider $provider): self
    {
        $lookup = new self();
        self::$providers ??= new WeakMap();
        self::$providers[$provider] = $lookup;

        return $lookup;
    }

    public static function of(ListenerProviderInterface $provider): ?self
    {
        return $provider instanceof ListenerProvider ? self::$providers[$provider] ?? null : null;
    }
}
