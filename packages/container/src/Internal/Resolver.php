<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use PsrComponents\Container\Container;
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

    public function resolve(string $id, Container $container): object
    {
        if ($id === ContainerInterface::class || $id === Container::class) {
            return $container;
        }

        $plan = $this->plan($id);

        if (\is_string($plan)) {
            throw $this->building === []
                ? new NotFound($id, $plan)
                : $this->failure($id, \sprintf('%s %s with no definition. Add a definition for it, such as %s::class => SomeImplementation::class.', $id, $plan, $id));
        }

        if ($plan->class !== $id) {
            return $this->shared[$id] = $this->shared[$plan->class] ?? $this->resolve($plan->class, $container);
        }

        return $this->shared[$id] = $this->build($plan, $container);
    }

    public function has(string $id): bool
    {
        return isset($this->shared[$id])
            || $id === ContainerInterface::class
            || $id === Container::class
            || $this->plan($id) instanceof Plan;
    }

    private function known(string $class): true|string
    {
        if ($this->has($class)) {
            return true;
        }

        $plan = $this->plan($class);

        return \is_string($plan) ? $plan : 'could not be built';
    }

    private function plan(string $id): Plan|string
    {
        return $this->plans[$id] ??= Reflector::plan(ltrim($id, '\\'));
    }

    private function build(Plan $plan, Container $container): object
    {
        $this->building[] = $plan->class;

        try {
            $arguments = [];

            foreach ($plan->parameters as [$name, $class, $type, $optional]) {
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

            try {
                return new ($plan->class)(...$arguments);
            } catch (ContainerExceptionInterface $failure) {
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
