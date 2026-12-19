<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use Override;
use Psr\Container\ContainerInterface;
use PsrComponents\Container\Internal\Resolver;

final readonly class Container implements ContainerInterface
{
    private Resolver $resolver;

    public function __construct()
    {
        $this->resolver = new Resolver();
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
