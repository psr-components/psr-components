<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Psr\Container\ContainerInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use Throwable;

final class Resolver
{
    /** @var array<string, object> */
    public array $shared = [];

    /** @var array<string, Plan|string> */
    private array $plans = [];

    /** @var list<string> */
    private array $building = [];

    /**
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     */
    public function __construct(private readonly array $definitions = []) {}

    public function resolve(string $id, Container $container): object
    {
        if ($id === ContainerInterface::class || $id === Container::class) {
            return $container;
        }

        $definition = $this->definitions[$id] ?? null;

        if ($definition !== null) {
            return $this->shared[$id] = $this->define($id, $definition, $container);
        }

        $plan = $this->plan($id);

        if (\is_string($plan)) {
            $canonical = Reflector::name($id);

            if ($canonical !== null && $canonical !== $id && isset($this->definitions[$canonical])) {
                return $this->shared[$id] = $this->shared[$canonical] ?? $this->resolve($canonical, $container);
            }

            throw $this->building === []
                ? new NotFound($id, $plan)
                : $this->failure($id, \sprintf('%s %s with no definition. Add a definition for it, such as %s::class => SomeImplementation::class.', $id, $plan, $id));
        }

        if ($plan->class !== $id) {
            return $this->shared[$id] = $this->shared[$plan->class] ?? $this->resolve($plan->class, $container);
        }

        return $this->shared[$id] = $this->build($id, $plan, $container);
    }

    public function has(string $id): bool
    {
        return isset($this->shared[$id])
            || isset($this->definitions[$id])
            || $id === ContainerInterface::class
            || $id === Container::class
            || $this->plan($id) instanceof Plan;
    }

    private function define(string $id, Alias|Factory|Instance|Autowired $definition, Container $container): object
    {
        if ($definition instanceof Instance) {
            return $definition->instance;
        }

        if ($definition instanceof Autowired) {
            $plan = $this->plan($definition->class);

            if (\is_string($plan)) {
                $this->enter($id);

                try {
                    throw $this->failure(null, \sprintf("%s %s, so it can't be autowired. Point the definition at a concrete class.", $definition->class, $plan));
                } finally {
                    array_pop($this->building);
                }
            }

            return $this->build($id, $plan, $container, $definition->arguments);
        }

        $this->enter($id);

        try {
            if ($definition instanceof Alias) {
                return $this->shared[$definition->target] ?? $this->resolve($definition->target, $container);
            }

            return $this->call($definition, $container);
        } finally {
            array_pop($this->building);
        }
    }

    private function call(Factory $definition, Container $container): object
    {
        try {
            $service = ($definition->factory)($container);
        } catch (ResolutionFailed|CircularDependency $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            throw $this->failure(null, \sprintf('the factory threw %s: %s', $failure::class, $failure->getMessage()), $failure);
        }

        if (!\is_object($service)) {
            throw $this->failure(null, \sprintf('the factory returned %s, not an object.', get_debug_type($service)));
        }

        return $service;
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

    private function enter(string $id): void
    {
        $at = array_search($id, $this->building, true);

        if ($at !== false) {
            throw new CircularDependency([...\array_slice($this->building, $at), $id]);
        }

        $this->building[] = $id;
    }

    /**
     * @param array<string, mixed> $given
     */
    private function build(string $id, Plan $plan, Container $container, array $given = []): object
    {
        $this->enter($id);

        try {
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
                    $arguments[$name] = $this->shared[$class] ?? $this->resolve($class, $container);
                } elseif (!$optional) {
                    throw $this->failure($type . ' $' . $name, \sprintf('%s %s with no definition. Add a definition for it, such as %s::class => SomeImplementation::class.', $class, $known, $class));
                }
            }

            $unknown = array_diff_key($given, $names);

            if ($unknown !== []) {
                throw $this->failure(null, \sprintf('Autowire names %s, which %s has no constructor parameter for. Use the parameter names of %s::__construct().', implode(', ', array_keys($unknown)), $plan->class, $plan->class));
            }

            try {
                return new ($plan->class)(...$arguments);
            } catch (ResolutionFailed|CircularDependency $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw $this->failure(null, \sprintf('the constructor threw %s: %s', $failure::class, $failure->getMessage()), $failure);
            }
        } finally {
            array_pop($this->building);
        }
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
