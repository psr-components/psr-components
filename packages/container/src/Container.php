<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use Override;
use Psr\Container\ContainerInterface;
use PsrComponents\Container\Internal\Definitions;
use PsrComponents\Container\Internal\Instances;
use PsrComponents\Container\Internal\Resolver;

final readonly class Container implements ContainerInterface
{
    private Resolver $resolver;

    private Instances $instances;

    /**
     * @param array<array-key, mixed> $definitions
     */
    public function __construct(array $definitions = [])
    {
        $this->resolver = new Resolver($this, Definitions::normalise($definitions));
        $this->instances = new Instances();
    }

    #[Override]
    public function get(string $id): mixed
    {
        return $this->instances->items[$id] ?? $this->resolver->shared[$id] ?? $this->resolver->resolve($id, $this, $this->instances->scope ? $this->instances : null);
    }

    #[Override]
    public function has(string $id): bool
    {
        return $this->resolver->has($id);
    }

    public function scope(): self
    {
        return clone($this, ['instances' => new Instances(true)]);
    }
}
