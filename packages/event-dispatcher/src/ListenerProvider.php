<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Closure;
use Override;
use Psr\EventDispatcher\ListenerProviderInterface;
use PsrComponents\EventDispatcher\Exceptions\InvalidListener;
use PsrComponents\EventDispatcher\Internal\ListenerType;
use PsrComponents\EventDispatcher\Internal\Lookup;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionObject;

final class ListenerProvider implements ListenerProviderInterface
{
    /** @var list<array{types: list<string>, priority: int, listener: Closure}> */
    private array $entries = [];

    private readonly Lookup $lookup;

    public function __construct()
    {
        $this->lookup = Lookup::register($this);
    }

    public function __clone()
    {
        $this->lookup = Lookup::register($this);
    }

    public function listen(Closure $listener, int $priority = 0): void
    {
        $this->add(ListenerType::of(new ReflectionFunction($listener), ListenerType::describe($listener)), $listener, $priority);
    }

    public function listenTo(string $event, Closure $listener, int $priority = 0): void
    {
        $description = ListenerType::describe($listener);
        ListenerType::known($event, $description);
        ListenerType::accepts(new ReflectionFunction($listener), $event, $description);
        $this->add([$event], $listener, $priority);
    }

    public function subscribe(object $subscriber): void
    {
        $class = new ReflectionObject($subscriber);
        $pending = [];

        foreach ($class->getMethods() as $method) {
            $attributes = $method->getAttributes(Listener::class);

            if ($attributes === []) {
                continue;
            }

            $description = $method->getDeclaringClass()->getName() . '::' . $method->getName();

            if (!$method->isPublic()) {
                throw new InvalidListener($description, 'is marked #[Listener] but is not public; make it public');
            }

            if (count($attributes) > 1) {
                throw new InvalidListener($description, 'is marked #[Listener] more than once; keep one and set its priority there');
            }

            $pending[] = [
                ListenerType::of($method, $description),
                $method->getClosure($method->isStatic() ? null : $subscriber),
                $attributes[0]->newInstance()->priority,
            ];
        }

        for ($parent = $class->getParentClass(); $parent instanceof ReflectionClass; $parent = $parent->getParentClass()) {
            foreach ($parent->getMethods(ReflectionMethod::IS_PRIVATE) as $method) {
                if ($method->getDeclaringClass()->getName() === $parent->getName() && $method->getAttributes(Listener::class) !== []) {
                    throw new InvalidListener($parent->getName() . '::' . $method->getName(), 'is marked #[Listener] but is not public; make it public');
                }
            }
        }

        if ($pending === []) {
            throw new InvalidListener($class->getName(), 'has no methods marked #[Listener]; add #[Listener] to the methods that handle events');
        }

        foreach ($pending as [$types, $listener, $priority]) {
            $this->add($types, $listener, $priority);
        }
    }

    /** @return list<callable> */
    #[Override]
    public function getListenersForEvent(object $event): array
    {
        return $this->lookup->byClass[$event::class] ??= $this->match($event);
    }

    /** @param list<string> $types */
    private function add(array $types, Closure $listener, int $priority): void
    {
        $this->entries[] = ['types' => $types, 'priority' => $priority, 'listener' => $listener];
        $this->lookup->byClass = [];
    }

    /** @return list<Closure> */
    private function match(object $event): array
    {
        $matched = array_filter($this->entries, static function (array $entry) use ($event): bool {
            foreach ($entry['types'] as $type) {
                if ($type === 'object' || $event instanceof $type) {
                    return true;
                }
            }

            return false;
        });

        usort($matched, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return array_map(static fn(array $entry): Closure => $entry['listener'], $matched);
    }
}
