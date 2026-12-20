<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use NoDiscard;
use Override;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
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

    private ?Instances $instances = null;

    private ?Container $root = null;

    /**
     * @param array<array-key, mixed> $definitions
     */
    public function __construct(private readonly array $definitions = [], private readonly ?string $plans = null, private readonly ?EventDispatcherInterface $dispatcher = null, private readonly ?string $plansClass = null)
    {
        [$recipes, $compiled] = match (true) {
            $plansClass === null => $plans === null ? [[], null] : PlanFile::read($plans),
            $plans === null => PlanFile::load($plansClass),
            default => throw new PlanFileNotReadable($plans, 'plansClass names plans as well; pass the plan file or the plans class, not both'),
        };
        $this->resolver = new Resolver(Definitions::normalise($definitions), $dispatcher, $recipes, $compiled);
        $this->shared = &$this->resolver->shared;
    }

    #[Override]
    public function get(string $id): mixed
    {
        return $this->shared[$id] ?? $this->instances->items[$id] ?? $this->resolver->resolve($id, $this, $this->root ?? $this, $this->instances);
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
        return new self([...$this->definitions, ...$overrides], $this->plans, $this->dispatcher, $this->plansClass);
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
    public function writePlans(string $path, array $roots, ?string $class = null): PlanReport
    {
        $definitions = Definitions::normalise($this->definitions);
        [$report, $plans] = new Planner($definitions)->check($roots);
        PlanFile::write($path, $plans, $definitions, $class);

        return $report;
    }

    #[NoDiscard]
    public function scope(): self
    {
        $scope = clone $this;
        $scope->instances = new Instances();
        $scope->root = $this->root ?? $this;

        return $scope;
    }
}
