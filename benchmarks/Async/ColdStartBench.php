<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Future;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use React\Async;
use React\EventLoop\StreamSelectLoop;
use React\Promise;
use React\Promise\Deferred;
use Revolt\EventLoop;
use Revolt\EventLoop\DriverFactory;

use function Amp\async;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class ColdStartBench
{
    private string $name = '';

    public int $finished = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'revolt' => ['name' => 'revolt'];
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
    }

    public function benchColdStart(): void
    {
        $this->finished = match ($this->name) {
            'psr-components' => self::psrComponents(),
            'revolt' => self::revolt(),
            'amphp' => self::amphp(),
            'react' => self::react(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private static function psrComponents(): int
    {
        Loop::drain();
        $work = [];

        for ($i = 0; $i < 2; ++$i) {
            $work[] = static function (): bool {
                Task::pass();

                return true;
            };
        }

        return new Runtime()->run(static fn(): int => \count(Scope::all($work)));
    }

    private static function revolt(): int
    {
        EventLoop::setDriver(new DriverFactory()->create());
        $finished = 0;

        for ($i = 0; $i < 2; ++$i) {
            EventLoop::queue(static function () use (&$finished): void {
                $suspension = EventLoop::getSuspension();
                EventLoop::defer(static fn() => $suspension->resume());
                $suspension->suspend();
                ++$finished;
            });
        }

        EventLoop::run();

        return $finished;
    }

    private static function amphp(): int
    {
        EventLoop::setDriver(new DriverFactory()->create());
        $futures = [];

        for ($i = 0; $i < 2; ++$i) {
            $futures[] = async(static function (): bool {
                $suspension = EventLoop::getSuspension();
                EventLoop::defer(static fn() => $suspension->resume());
                $suspension->suspend();

                return true;
            });
        }

        $finished = \count(Future\await($futures));
        EventLoop::run();

        return $finished;
    }

    private static function react(): int
    {
        $loop = new StreamSelectLoop();
        $promises = [];

        for ($i = 0; $i < 2; ++$i) {
            $promises[] = Async\async(static function () use ($loop): bool {
                $deferred = new Deferred();
                $loop->futureTick(static fn() => $deferred->resolve(null));
                Async\await($deferred->promise());

                return true;
            })();
        }

        $finished = 0;
        Promise\all($promises)->then(static function (array $values) use (&$finished): void {
            $finished = \count($values);
        });
        $loop->run();

        return $finished;
    }
}
