<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Testing;

use Closure;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use PsrComponents\EventDispatcher\EventDispatcher;
use PsrComponents\EventDispatcher\Testing\Internal\Assertions;

final class FakeEventDispatcher implements EventDispatcherInterface
{
    /** @var list<object> */
    private array $events = [];

    private readonly ?EventDispatcher $dispatcher;

    public function __construct(?ListenerProviderInterface $provider = null)
    {
        $this->dispatcher = $provider instanceof ListenerProviderInterface ? new EventDispatcher($provider) : null;
    }

    /**
     * @template T of object
     * @param T $event
     * @return T
     */
    #[Override]
    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $this->dispatcher instanceof EventDispatcher ? $this->dispatcher->dispatch($event) : $event;
    }

    /** @return list<object> */
    public function dispatched(): array
    {
        return $this->events;
    }

    public function reset(): void
    {
        $this->events = [];
    }

    public function assertDispatched(string $event, ?Closure $match = null, ?int $times = null): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of dispatched events must be zero or greater; got {$times}.");
        }

        $found = $this->count($event, $match);
        $description = self::describe($event, $match);

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$description} to be dispatched. " . $this->listing());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$description} to be dispatched " . self::times($times) . ', but it was dispatched ' . self::times($found) . '. ' . $this->listing());
        }

        Assertions::pass();
    }

    public function assertNotDispatched(string $event, ?Closure $match = null): void
    {
        $found = $this->count($event, $match);

        if ($found > 0) {
            Assertions::fail('Expected ' . self::describe($event, $match) . ' not to be dispatched, but it was dispatched ' . self::times($found) . '. ' . $this->listing());
        }

        Assertions::pass();
    }

    public function assertNothingDispatched(): void
    {
        if ($this->events !== []) {
            Assertions::fail('Expected nothing to be dispatched. ' . $this->listing());
        }

        Assertions::pass();
    }

    private function count(string $event, ?Closure $match): int
    {
        if (!class_exists($event) && !interface_exists($event)) {
            throw new InvalidExpectation('event', sprintf('%s is not a class or interface, so no event can match it; check the name and that it autoloads.', addcslashes($event, "\0..\37\177")));
        }

        $found = 0;

        foreach ($this->events as $dispatched) {
            if ($dispatched instanceof $event && (!$match instanceof Closure || self::matches($match, $dispatched))) {
                ++$found;
            }
        }

        return $found;
    }

    private static function matches(Closure $match, object $event): bool
    {
        $result = $match($event);

        if (!is_bool($result)) {
            throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private static function describe(string $event, ?Closure $match): string
    {
        return $match instanceof Closure ? "{$event} matching the given callback" : $event;
    }

    private static function times(int $count): string
    {
        return $count === 1 ? '1 time' : "{$count} times";
    }

    private function listing(): string
    {
        if ($this->events === []) {
            return 'Nothing was dispatched.';
        }

        return "Dispatched:\n- " . implode("\n- ", array_map(get_debug_type(...), $this->events));
    }
}
