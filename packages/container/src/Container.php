<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use NoDiscard;
use Override;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Internal\Definitions;
use PsrComponents\Container\Internal\Instances;
use PsrComponents\Container\Internal\PlanFile;
use PsrComponents\Container\Internal\Planner;
use PsrComponents\Container\Internal\Resolver;

final class Container implements ContainerInterface
{
    private readonly Resolver $resolver;

    /** @var array<string, object> */
    private array $shared;

    private readonly Instances $instances;

    private readonly ?Container $root;

    /**
     * @param array<array-key, mixed> $definitions
     */
    public function __construct(private readonly array $definitions = [], private readonly ?string $plans = null, private readonly ?EventDispatcherInterface $dispatcher = null)
    {
        $this->resolver = new Resolver(Definitions::normalise($definitions), $dispatcher, $plans === null ? [] : PlanFile::read($plans));
        $this->shared = &$this->resolver->shared;
        $this->instances = new Instances();
        $this->root = null;
    }

    #[Override]
    public function get(string $id): mixed
    {
        return $this->shared[$id] ?? $this->instances->items[$id] ?? $this->resolver->resolve($id, $this, $this->root ?? $this, $this->instances->scope ? $this->instances : null);
    }

    #[Override]
    public function has(string $id): bool
    {
        return $this->resolver->has($id);
    }

    /**
     * @param array<array-key, mixed> $overrides
     */
    #[NoDiscard]
    public function with(array $overrides): self
    {
        return new self([...$this->definitions, ...$overrides], $this->plans, $this->dispatcher);
    }

    /**
     * @param list<string> $roots
     */
    public function verify(array $roots): PlanReport
    {
        return new Planner(Definitions::normalise($this->definitions))->check($roots)[0];
    }

    /**
     * @param list<string> $roots
     */
    public function writePlans(string $path, array $roots): PlanReport
    {
        [$report, $plans] = new Planner(Definitions::normalise($this->definitions))->check($roots);
        PlanFile::write($path, $plans);

        return $report;
    }

    #[NoDiscard]
    public function scope(): self
    {
        return clone($this, ['instances' => new Instances(true), 'root' => $this->root ?? $this]);
    }
}
