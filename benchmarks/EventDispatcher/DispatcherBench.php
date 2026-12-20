<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\EventDispatcher;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\EventDispatcher\EventDispatcher;
use PsrComponents\EventDispatcher\ListenerProvider;
use Symfony\Component\EventDispatcher\EventDispatcher as SymfonyDispatcher;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class DispatcherBench
{
    private EventDispatcherInterface $none;

    private EventDispatcherInterface $missed;

    private EventDispatcherInterface $one;

    private EventDispatcherInterface $ten;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $listener = static function (OrderPlaced $event): void {
            ++$event->handled;
        };

        if ($params['name'] === 'psr-components') {
            $one = new ListenerProvider();
            $one->listen($listener);
            $ten = new ListenerProvider();
            $ten->listenTo(Placed::class, static function (Placed $event): void {
                if ($event instanceof OrderPlaced) {
                    ++$event->handled;
                }
            }, 5);

            for ($i = 0; $i < 9; ++$i) {
                $ten->listen($listener, $i % 3);
            }

            $this->none = new EventDispatcher();
            $this->missed = new EventDispatcher($ten);
            $this->one = new EventDispatcher($one);
            $this->ten = new EventDispatcher($ten);

            return;
        }

        if ($params['name'] !== 'symfony') {
            throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\".");
        }

        $this->none = new SymfonyDispatcher();
        $this->one = new SymfonyDispatcher();
        $this->one->addListener(OrderPlaced::class, $listener);
        $this->ten = new SymfonyDispatcher();

        for ($i = 0; $i < 10; ++$i) {
            $this->ten->addListener(OrderPlaced::class, $listener, $i === 0 ? 5 : $i % 3);
        }

        $this->missed = $this->ten;
    }

    public function benchNoListeners(): void
    {
        $this->none->dispatch(new OrderPlaced());
    }

    public function benchNoListenersForThisEvent(): void
    {
        $this->missed->dispatch(new OrderCancelled());
    }

    public function benchOneListener(): void
    {
        $this->one->dispatch(new OrderPlaced());
    }

    public function benchTenListeners(): void
    {
        $this->ten->dispatch(new OrderPlaced());
    }
}
