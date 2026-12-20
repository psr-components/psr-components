<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Error;
use Fiber;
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
use WeakMap;

/**
 * @internal
 *
 * @psalm-type Parameters = list<array{string, ?string, string, bool}>
 * @psalm-type Recipe = array{0: bool, 1: bool, 2: Parameters, 3?: class-string}
 */
final class Resolver
{
    /** @var array<string, object> */
    public array $shared = [];

    /** @var array<string, Recipe|string> */
    private array $plans;

    /** @var array<string, array{int, bool, ?array<string, true>, class-string, bool, ?list<string>}> */
    private readonly array $builders;

    private readonly Frames $main;

    /** @var ?WeakMap<object, Frames> */
    private ?WeakMap $fibers = null;

    /** @var array<string, array{class-string, list<string>}|false> */
    private array $repeats = [];

    /**
     * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     * @param array<class-string, array{bool, bool, Parameters}> $planned
     * @param ?class-string<CompiledPlans> $compiled
     */
    public function __construct(
        public readonly array $definitions = [],
        public readonly ?EventDispatcherInterface $dispatcher = null,
        array $planned = [],
        private readonly ?string $compiled = null,
    ) {
        $this->plans = $planned;
        $this->builders = $compiled === null ? [] : $compiled::builders();
        $this->main = new Frames();
    }

    public function resolve(string $id, Container $container, Container $root, ?Instances $scope): object
    {
        $frames = $this->frames();

        if ($scope instanceof Instances && isset($this->repeats[$id])) {
            return $this->repeat($id, $scope, $frames) ?? $this->make($id, $container, $root, $scope, $frames);
        }

        return $this->make($id, $container, $root, $scope, $frames);
    }

    public function make(string $id, Container $container, Container $root, ?Instances $scope, Frames $frames): object
    {
        if ($id === ContainerInterface::class || $id === Container::class) {
            return $container;
        }

        $definition = $this->definitions[$id] ?? null;
        $builder = $this->builders[$id] ?? null;

        if ($builder !== null && $this->compiled !== null && ($definition === null
            ? $builder[2] === null
            : $definition instanceof Autowired
                && $builder[2] !== null
                && $definition->class === $builder[3]
                && !$definition->lazy
                && $builder[1] === ($definition->scoped || $builder[4])
                && ($definition->arguments === [] ? $builder[2] === [] : \count($definition->arguments) === \count($builder[2]) && array_diff_key($definition->arguments, $builder[2]) === []))) {
            $arguments = $definition instanceof Autowired ? $definition->arguments : [];

            if (!$builder[1]) {
                return $this->compiled::build($builder[0], $this, $root, $root, null, $frames, $arguments);
            }

            if (!$scope instanceof Instances) {
                throw $this->violation($frames, $id);
            }

            $service = $this->compiled::build($builder[0], $this, $root, $container, $scope, $frames, $arguments);

            if ($builder[5] !== null) {
                $this->repeats[$id] ??= [$builder[3], $builder[5]];
            }

            return $service;
        }

        if ($scope instanceof Instances && isset($this->repeats[$id])) {
            $service = $this->repeat($id, $scope, $frames);

            if ($service !== null) {
                return $service;
            }
        }

        $given = [];
        $factory = null;

        if ($definition === null) {
            $plan = $this->plans[$id] ?? $this->plan($id);

            if (\is_string($plan)) {
                $canonical = Reflector::name($id);

                if ($canonical === ContainerInterface::class || $canonical === Container::class) {
                    return $container;
                }

                if ($canonical !== null && $canonical !== $id && isset($this->definitions[$canonical])) {
                    return $this->alias($id, $canonical, $container, $root, $scope, $frames);
                }

                throw $frames->items === []
                    ? new NotFound($id, Reasons::missing($id, $plan))
                    : $this->failure($frames, $id, Reasons::unbound($id, $plan));
            }

            $class = $plan[3] ?? $id;

            if ($class !== $id) {
                return $this->alias($id, $class, $container, $root, $scope, $frames);
            }

            $scoped = $plan[1];
            $lazy = $plan[0];
        } elseif ($definition instanceof Instance) {
            return $this->shared[$id] = $definition->instance;
        } elseif ($definition instanceof Alias) {
            return $this->alias($id, $definition->target, $container, $root, $scope, $frames);
        } elseif ($definition instanceof Factory) {
            $factory = $definition;
            $plan = [false, $definition->scoped, []];
            $class = $id;
            $scoped = $definition->scoped;
            $lazy = false;
        } else {
            $class = $definition->class;
            $plan = $this->plans[$class] ?? $this->plan($class);

            if (\is_string($plan)) {
                throw $this->failure($frames, $id, Reasons::concrete($class, $plan));
            }

            $scoped = $definition->scoped || $plan[1];
            $lazy = $definition->lazy || $plan[0];
            $given = $definition->arguments;
        }

        if (!$scoped) {
            $container = $root;
            $scope = null;
        } elseif (!$scope instanceof Instances) {
            throw $this->violation($frames, $id);
        }

        /** @var class-string $class */
        $service = match (true) {
            $factory instanceof Factory => $this->call($id, $factory, $container, !$scoped, $frames),
            $lazy => $this->ghost($id, $class, $plan[2], $given, $container, $root, $scope, !$scoped, $frames),
            default => $this->build($id, $class, $plan[2], $given, $container, $root, $scope, !$scoped, $frames),
        };

        if ($scope instanceof Instances) {
            if (!$factory instanceof Factory && !$lazy && $given === [] && !isset($this->repeats[$id])) {
                $dependencies = self::dependencies($plan[2]);
                $this->repeats[$id] = $dependencies === null ? false : [$class, $dependencies];
            }

            return $scope->items[$id] ??= $service;
        }

        return $this->shared[$id] ??= $service;
    }

    private function repeat(string $id, Instances $scope, Frames $frames): ?object
    {
        $repeat = $this->repeats[$id];

        if ($repeat === false) {
            return null;
        }

        [$class, $dependencies] = $repeat;
        $arguments = [];

        foreach ($dependencies as $dependency) {
            $argument = $this->shared[$dependency] ?? $scope->items[$dependency] ?? null;

            if ($argument === null) {
                return null;
            }

            $arguments[] = $argument;
        }

        if (isset($frames->items[$id])) {
            throw $this->cycle($frames, $id);
        }

        $frames->items[$id] = false;

        try {
            try {
                $service = new $class(...$arguments);
            } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw $this->failure($frames, null, \sprintf('the constructor threw %s: %s', $failure::class, $failure->getMessage()), $failure);
            }

            if ($this->dispatcher instanceof EventDispatcherInterface) {
                $this->created($id, $class, $frames);
            }
        } finally {
            unset($frames->items[$id]);
        }

        return $scope->items[$id] ??= $service;
    }

    /**
     * @param Parameters $parameters
     * @return ?list<string>
     */
    public static function dependencies(array $parameters): ?array
    {
        $dependencies = [];

        foreach ($parameters as [, $type, , $optional]) {
            if ($type === null || $optional || $type === ContainerInterface::class || $type === Container::class) {
                return null;
            }

            $dependencies[] = $type;
        }

        return $dependencies;
    }

    public function need(string $type, string $step, Container $container, Container $root, ?Instances $scope, Frames $frames): object
    {
        $known = $this->known($type);

        if (\is_string($known)) {
            throw $this->failure($frames, $step, Reasons::unbound($type, $known));
        }

        return $this->make($type, $container, $root, $scope, $frames);
    }

    public function has(string $id): bool
    {
        if (isset($this->shared[$id]) || isset($this->definitions[$id]) || $id === ContainerInterface::class || $id === Container::class || \is_array($this->plans[$id] ?? $this->plan($id))) {
            return true;
        }

        $canonical = Reflector::name($id);

        return $canonical !== null && $canonical !== $id && (isset($this->definitions[$canonical]) || $canonical === ContainerInterface::class || $canonical === Container::class);
    }

    private function alias(string $id, string $target, Container $container, Container $root, ?Instances $scope, Frames $frames): object
    {
        if (isset($frames->items[$id])) {
            throw $this->cycle($frames, $id);
        }

        $frames->items[$id] = false;

        try {
            $service = $scope->items[$target] ?? $this->shared[$target] ?? $this->make($target, $container, $root, $scope, $frames);
        } finally {
            unset($frames->items[$id]);
        }

        if (!$scope instanceof Instances || isset($this->shared[$target])) {
            return $this->shared[$id] ??= $service;
        }

        return $scope->items[$id] ??= $service;
    }

    /**
     * @param class-string $class
     * @param Parameters $parameters
     * @param array<string, mixed> $given
     */
    private function build(string $id, string $class, array $parameters, array $given, Container $container, Container $root, ?Instances $scope, bool $owner, Frames $frames, ?object $ghost = null): object
    {
        if (isset($frames->items[$id])) {
            throw $this->cycle($frames, $id);
        }

        $frames->items[$id] = $owner;

        try {
            $arguments = [];
            $named = false;

            foreach ($parameters as [$name, $type, $label, $optional]) {
                if ($given !== [] && \array_key_exists($name, $given)) {
                    $value = $given[$name];
                } elseif ($type === null) {
                    if (!$optional) {
                        throw $this->failure($frames, $label . ' $' . $name, Reasons::builtin($name));
                    }

                    $named = true;

                    continue;
                } else {
                    $value = $this->shared[$type] ?? $scope->items[$type] ?? null;

                    if ($value === null) {
                        $known = $this->known($type);

                        if (\is_string($known)) {
                            if (!$optional) {
                                throw $this->failure($frames, $label . ' $' . $name, Reasons::unbound($type, $known));
                            }

                            $named = true;

                            continue;
                        }

                        $value = $this->make($type, $container, $root, $scope, $frames);
                    }
                }

                if ($named) {
                    $arguments[$name] = $value;
                } else {
                    $arguments[] = $value;
                }
            }

            if ($given !== []) {
                $unknown = array_diff_key($given, array_flip(array_column($parameters, 0)));

                if ($unknown !== []) {
                    throw $this->failure($frames, null, Reasons::arguments(array_keys($unknown), $class));
                }
            }

            try {
                if ($ghost === null) {
                    $service = new $class(...$arguments);
                } else {
                    new ReflectionClass($ghost)->getConstructor()?->invokeArgs($ghost, $arguments);
                    $service = $ghost;
                }
            } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw $this->failure($frames, null, \sprintf('the constructor threw %s: %s', $failure::class, $failure->getMessage()), $failure);
            }

            if ($this->dispatcher instanceof EventDispatcherInterface) {
                $this->created($id, $class, $frames);
            }

            return $service;
        } finally {
            unset($frames->items[$id]);
        }
    }

    /**
     * @param class-string $class
     * @param Parameters $parameters
     * @param array<string, mixed> $given
     */
    private function ghost(string $id, string $class, array $parameters, array $given, Container $container, Container $root, ?Instances $scope, bool $owner, Frames $frames): object
    {
        $frames->items[$id] = $owner;

        try {
            return new ReflectionClass($class)->newLazyGhost(function (object $object) use ($id, $class, $parameters, $given, $container, $root, $scope, $owner): void {
                $this->build($id, $class, $parameters, $given, $container, $root, $scope, $owner, $this->frames(), $object);
            });
        } catch (Error $failure) {
            throw $this->failure($frames, null, Reasons::lazy($class, $failure->getMessage()), $failure);
        } finally {
            unset($frames->items[$id]);
        }
    }

    private function call(string $id, Factory $definition, Container $container, bool $owner, Frames $frames): object
    {
        if (isset($frames->items[$id])) {
            throw $this->cycle($frames, $id);
        }

        $frames->items[$id] = $owner;

        try {
            try {
                $service = ($definition->factory)($container);
            } catch (ResolutionFailed|CircularDependency|ScopeViolation $failure) {
                throw $failure;
            } catch (Throwable $failure) {
                throw $this->failure($frames, null, \sprintf('the factory threw %s: %s', $failure::class, $failure->getMessage()), $failure);
            }

            if (!\is_object($service)) {
                throw $this->failure($frames, null, \sprintf('the factory returned %s, not an object.', get_debug_type($service)));
            }

            if ($this->dispatcher instanceof EventDispatcherInterface) {
                $this->created($id, $service::class, $frames);
            }

            return $service;
        } finally {
            unset($frames->items[$id]);
        }
    }

    public function created(string $id, string $class, Frames $frames): void
    {
        try {
            $this->dispatcher?->dispatch(new ServiceCreated($id, $class));
        } catch (Throwable $failure) {
            throw $this->failure($frames, null, \sprintf('a ServiceCreated listener threw %s: %s', $failure::class, $failure->getMessage()), $failure);
        }
    }

    /**
     * @return true|Recipe|string
     */
    private function known(string $type): true|array|string
    {
        return isset($this->definitions[$type]) || $type === ContainerInterface::class || $type === Container::class
            ? true
            : $this->plans[$type] ?? $this->plan($type);
    }

    /**
     * @return Recipe|string
     */
    private function plan(string $id): array|string
    {
        $plan = Reflector::plan(ltrim($id, '\\'));

        return $this->plans[$id] = $plan instanceof Plan ? [...$plan->export(), $plan->class] : $plan;
    }

    private function frames(): Frames
    {
        $current = Fiber::getCurrent();

        if (!$current instanceof Fiber) {
            return $this->main;
        }

        $this->fibers ??= new WeakMap();

        return $this->fibers[$current] ??= new Frames();
    }

    public function cycle(Frames $frames, string $id): CircularDependency
    {
        $path = array_keys($frames->items);

        return new CircularDependency([...\array_slice($path, (int) array_search($id, $path, true)), $id]);
    }

    private function violation(Frames $frames, string $scoped): ScopeViolation
    {
        $owner = null;
        $frames = $frames->items;

        foreach ($frames as $frame => $owns) {
            if ($owns) {
                $owner = $frame;
            }
        }

        return new ScopeViolation($owner, $scoped, [...array_keys($frames), $scoped]);
    }

    public function failure(Frames $frames, ?string $step, string $reason, ?Throwable $previous = null): ResolutionFailed
    {
        $path = array_keys($frames->items);

        if ($step !== null) {
            $path[] = $step;
        }

        return new ResolutionFailed($path[0] ?? '', $path, $reason, $previous);
    }
}
