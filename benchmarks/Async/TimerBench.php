<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Future;
use Amp\TimeoutCancellation;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use React\Async;
use React\EventLoop\Loop;
use Revolt\EventLoop;

use function Amp\async;
use function Amp\delay;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class TimerBench
{
    private const int TIMEOUTS = 10_000;

    private const float TIMEOUT = 10.0;

    private const int SLEEPERS = 1_000;

    private string $name = '';

    public int $cancelled = 0;

    /** @var list<int> */
    public array $order = [];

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

    #[Revs(40)]
    #[Iterations(10)]
    public function benchTimeouts10000(): void
    {
        $this->cancelled = match ($this->name) {
            'psr-components' => self::psrComponentsTimeouts(),
            'revolt' => self::revoltTimeouts(),
            'amphp' => self::amphpTimeouts(),
            'react' => self::reactTimeouts(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    #[Revs(20)]
    #[Iterations(10)]
    public function benchSleeps1000(): void
    {
        $this->order = match ($this->name) {
            'psr-components' => self::psrComponentsSleeps(),
            'revolt' => self::revoltSleeps(),
            'amphp' => self::amphpSleeps(),
            'react' => self::reactSleeps(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private static function psrComponentsTimeouts(): int
    {
        return Scope::open(static function (): int {
            $body = static function (): void {};
            $cancelled = 0;

            for ($i = 0; $i < self::TIMEOUTS; ++$i) {
                Scope::open($body, timeout: self::TIMEOUT);
                ++$cancelled;
            }

            return $cancelled;
        });
    }

    private static function revoltTimeouts(): int
    {
        $expired = static function (): void {};
        $cancelled = 0;

        for ($i = 0; $i < self::TIMEOUTS; ++$i) {
            EventLoop::cancel(EventLoop::delay(self::TIMEOUT, $expired));
            ++$cancelled;
        }

        return $cancelled;
    }

    private static function amphpTimeouts(): int
    {
        $cancelled = 0;

        for ($i = 0; $i < self::TIMEOUTS; ++$i) {
            $timeout = new TimeoutCancellation(self::TIMEOUT);
            unset($timeout);
            ++$cancelled;
        }

        return $cancelled;
    }

    private static function reactTimeouts(): int
    {
        $expired = static function (): void {};
        $cancelled = 0;

        for ($i = 0; $i < self::TIMEOUTS; ++$i) {
            Loop::cancelTimer(Loop::addTimer(self::TIMEOUT, $expired));
            ++$cancelled;
        }

        return $cancelled;
    }

    /** @return list<int> */
    private static function psrComponentsSleeps(): array
    {
        $order = [];
        $work = [];

        for ($i = 0; $i < self::SLEEPERS; ++$i) {
            $work[] = static function () use ($i, &$order): void {
                Task::sleep($i / 1_000_000);
                $order[] = $i;
            };
        }

        Scope::all($work);

        return $order;
    }

    /** @return list<int> */
    private static function revoltSleeps(): array
    {
        $order = [];

        for ($i = 0; $i < self::SLEEPERS; ++$i) {
            EventLoop::queue(static function () use ($i, &$order): void {
                $suspension = EventLoop::getSuspension();
                EventLoop::delay($i / 1_000_000, static fn() => $suspension->resume());
                $suspension->suspend();
                $order[] = $i;
            });
        }

        EventLoop::run();

        return $order;
    }

    /** @return list<int> */
    private static function amphpSleeps(): array
    {
        $order = [];
        $futures = [];

        for ($i = 0; $i < self::SLEEPERS; ++$i) {
            $futures[] = async(static function () use ($i, &$order): void {
                delay($i / 1_000_000);
                $order[] = $i;
            });
        }

        Future\await($futures);

        return $order;
    }

    /** @return list<int> */
    private static function reactSleeps(): array
    {
        $order = [];

        for ($i = 0; $i < self::SLEEPERS; ++$i) {
            Async\async(static function () use ($i, &$order): void {
                Async\delay($i / 1_000_000);
                $order[] = $i;
            })();
        }

        Loop::run();

        return $order;
    }
}
