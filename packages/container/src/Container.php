<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use Override;
use Psr\Container\ContainerInterface;
use PsrComponents\Container\Internal\Definitions;
use PsrComponents\Container\Internal\Resolver;

final readonly class Container implements ContainerInterface
{
    private Resolver $resolver;

    /**
     * @param array<array-key, mixed> $definitions
     */
    public function __construct(array $definitions = [])
    {
        $this->resolver = new Resolver(Definitions::normalise($definitions));
    }

    #[Override]
    public function get(string $id): mixed
    {
        return $this->resolver->shared[$id] ?? $this->resolver->resolve($id, $this);
    }

    #[Override]
    public function has(string $id): bool
    {
        return $this->resolver->has($id);
    }
}
