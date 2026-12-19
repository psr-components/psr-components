<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Error;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Events\ServiceCreated;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Exceptions\ScopeViolation;
use ReflectionClass;
use Throwable;

final class Resolver
{
    /** @var array<string, object> */
    public array $shared = [];

    /** @var array<string, Plan|string> */
    private array $plans = [];

    /** @var list<string> */
    private array $building = [];

    /** @var list<bool> */
    private array $owners = [];

    /**
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     */
    public function __construct(
        private readonly Container $root,
        private readonly array $definitions = [],
        private readonly ?EventDispatcherInterface $dispatcher = null,
    ) {}

    public function resolve(string $id, Container $container, ?Instances $scope): object
    {
        if ($id === ContainerInterface::class || $id === Container::class) {
            return $container;
        }

        $definition = $this->definitions[$id] ?? null;

        if ($definition instanceof Instance) {
            return $this->shared[$id] = $definition->instance;
        }

        if ($definition instanceof Alias) {
            return $this->alias($id, $definition->target, $container, $scope);
        }

        $given = [];
        $lazy = false;

        if ($definition instanceof Factory) {
            $source = $definition;
            $scoped = $definition->scoped;
        } elseif ($definition instanceof Autowired) {
            $plan = $this->plan($definition->class);

            if (\is_string($plan)) {
                $this->enter($id, false);

                try {
                    throw $this->failure(null, \sprintf("%s %s, so it can't be autowired. Point the definition at a concrete class.", $definition->class, $plan));
                } finally {
                    $this->leave();
                }
            }

            $source = $plan;
            $scoped = $definition->scoped || $plan->scoped;
            $lazy = $definition->lazy || $plan->lazy;
            $given = $definition->arguments;
        } else {
            $plan = $this->plan($id);

            if (\is_string($plan)) {
                $canonical = Reflector::name($id);

                if ($canonical !== null && $canonical !== $id && isset($this->definitions[$canonical])) {
                    return $this->alias($id, $canonical, $container, $scope);
                }

                throw $this->building === []
                    ? new NotFound($id, $plan)
                    : $this->failure($id, \sprintf('%s %s with no definition. Add a definition for it, such as %s::class => SomeImplementation::class.', $id, $plan, $id));
            }

            if ($plan->class !== $id) {
                return $this->alias($id, $plan->class, $container, $scope);
            }

            $source = $plan;
            $scoped = $plan->scoped;
            $lazy = $plan->lazy;
        }

        if (!$scoped) {
            return $this->shared[$id] = $this->make($id, $source, $lazy, $given, $this->root, null);
        }

        if (!$scope instanceof Instances) {
            throw $this->violation($id);
        }

        return $scope->items[$id] = $this->make($id, $source, $lazy, $given, $container, $scope);
    }

    public function has(string $id): bool
    {
        return isset($this->shared[$id])
            || isset($this->definitions[$id])
            || $id === ContainerInterface::class
            || $id === Container::class
            || $this->plan($id) instanceof Plan;
    }

    private function alias(string $id, string $target, Container $container, ?Instances $scope): object
    {
        $this->enter($id, false);

        try {
            $service = $scope->items[$target] ?? $this->shared[$target] ?? $this->resolve($target, $container, $scope);
        } finally {
            $this->leave();
        }

        if (!$scope instanceof Instances || isset($this->shared[$target])) {
            return $this->shared[$id] = $service;
        }

        return $scope->items[$id] = $service;
    }

    /**
     * @param array<string, mixed> $given
     */
    private function make(string $id, Factory|Plan $source, bool $lazy, array $given, Container $container, ?Instances $scope): object
    {
        $this->enter($id, !$scope instanceof Instances);

        try {
            if ($lazy && $source instanceof Plan) {
                return $this->ghost($id, $source, $given, $container, $scope);
            }

            $service = $source instanceof Factory
                ? $this->call($source, $container)
                : $this->construct($source, $this->arguments($source, $given, $container, $scope));
            $this->dispatcher?->dispatch(new ServiceCreated($id, $service::class));

            return $service;
        } finally {
            $this->leave();
        }
    }

    /**
     * @param array<string, mixed> $given
     */
    private function ghost(string $id, Plan $plan, array $given, Container $container, ?Instances $scope): object
    {
        try {
            $reflection = new ReflectionClass($plan->class);

            return $reflection->newLazyGhost(function (object $object) use ($id, $plan, $given, $container, $scope): void {
                $this->enter($id, !$scope instanceof Instances);

                try {
                    $this->construct($plan, $this->arguments($plan, $given, $container, $scope), $object);
                    $this->dispatcher?->dispatch(new ServiceCreated($id, $plan->class));
                } finally {
                    $this->leave();
                }
            });
        } catch (Error $failure) {
            throw $this->failure(null, \sprintf('PHP could not make %s lazy: %s Remove Lazy from its definition.', $plan->class, $failure->getMessage()), $failure);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function construct(Plan $plan, array $arguments, ?object $ghost = null): object
    {
        try {
            if ($ghost === null) {
                return new ($plan->class)(...$arguments);
            }

            new ReflectionClass($ghost)->getConstructor()?->invokeArgs($ghost, $arguments);

            return $ghost;
        } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw $this->failure(null, \sprintf('the constructor threw %s: %s', $failure::class, $failure->getMessage()), $failure);
        }
    }

    private function call(Factory $definition, Container $container): object
    {
        try {
            $service = ($definition->factory)($container);
        } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw $this->failure(null, \sprintf('the factory threw %s: %s', $failure::class, $failure->getMessage()), $failure);
        }

        if (!\is_object($service)) {
            throw $this->failure(null, \sprintf('the factory returned %s, not an object.', get_debug_type($service)));
        }

        return $service;
    }

    /**
     * @param array<string, mixed> $given
     * @return array<string, mixed>
     */
    private function arguments(Plan $plan, array $given, Container $container, ?Instances $scope): array
    {
        $arguments = [];
        $names = [];

        foreach ($plan->parameters as [$name, $class, $type, $optional]) {
            $names[$name] = true;

            if (\array_key_exists($name, $given)) {
                $arguments[$name] = $given[$name];

                continue;
            }

            if ($class === null) {
                if (!$optional) {
                    throw $this->failure($type . ' $' . $name, \sprintf('the parameter has no default and no type the container can build. Pass it with new Autowire(%s: ...) or define a factory.', $name));
                }

                continue;
            }

            $known = $this->known($class);

            if ($known === true) {
                $arguments[$name] = $scope->items[$class] ?? $this->shared[$class] ?? $this->resolve($class, $container, $scope);
            } elseif (!$optional) {
                throw $this->failure($type . ' $' . $name, \sprintf('%s %s with no definition. Add a definition for it, such as %s::class => SomeImplementation::class.', $class, $known, $class));
            }
        }

        $unknown = array_diff_key($given, $names);

        if ($unknown !== []) {
            throw $this->failure(null, \sprintf('Autowire names %s, which %s has no constructor parameter for. Use the parameter names of %s::__construct().', implode(', ', array_keys($unknown)), $plan->class, $plan->class));
        }

        return $arguments;
    }

    private function plan(string $id): Plan|string
    {
        return $this->plans[$id] ??= Reflector::plan(ltrim($id, '\\'));
    }

    private function known(string $class): true|string
    {
        if ($this->has($class)) {
            return true;
        }

        $plan = $this->plan($class);

        return \is_string($plan) ? $plan : 'could not be built';
    }

    private function enter(string $id, bool $owner): void
    {
        $at = array_search($id, $this->building, true);

        if ($at !== false) {
            throw new CircularDependency([...\array_slice($this->building, $at), $id]);
        }

        $this->building[] = $id;
        $this->owners[] = $owner;
    }

    private function leave(): void
    {
        array_pop($this->building);
        array_pop($this->owners);
    }

    private function violation(string $scoped): ScopeViolation
    {
        $owner = array_find_key(array_reverse($this->owners, true), static fn(bool $owner): bool => $owner);

        return new ScopeViolation($owner === null ? null : $this->building[$owner], $scoped, [...$this->building, $scoped]);
    }

    private function failure(?string $step, string $reason, ?Throwable $previous = null): ResolutionFailed
    {
        $path = $this->building;

        if ($step !== null) {
            $path[] = $step;
        }

        return new ResolutionFailed($path[0] ?? '', $path, $reason, $previous);
    }
}
