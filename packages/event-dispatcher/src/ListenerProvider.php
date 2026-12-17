<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Closure;
use Override;
use Psr\EventDispatcher\ListenerProviderInterface;
use PsrComponents\EventDispatcher\Internal\ListenerType;
use ReflectionFunction;

final class ListenerProvider implements ListenerProviderInterface
{
    /** @var list<array{types: list<string>, priority: int, listener: callable}> */
    private array $entries = [];

    /** @var array<string, list<callable>> */
    private array $cache = [];

    public function listen(Closure $listener, int $priority = 0): void
    {
        $this->add(ListenerType::of(new ReflectionFunction($listener), ListenerType::describe($listener)), $listener, $priority);
    }

    public function listenTo(string $event, callable $listener, int $priority = 0): void
    {
        $description = ListenerType::describe($listener);
        ListenerType::known($event, $description);
        ListenerType::arity(new ReflectionFunction(Closure::fromCallable($listener)), $description);
        $this->add([$event], $listener, $priority);
    }

    /** @return list<callable> */
    #[Override]
    public function getListenersForEvent(object $event): array
    {
        return $this->cache[$event::class] ??= $this->match($event);
    }

    /** @param list<string> $types */
    private function add(array $types, callable $listener, int $priority): void
    {
        $this->entries[] = ['types' => $types, 'priority' => $priority, 'listener' => $listener];
        $this->cache = [];
    }

    /** @return list<callable> */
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

        return array_map(static fn(array $entry): callable => $entry['listener'], $matched);
    }
}
