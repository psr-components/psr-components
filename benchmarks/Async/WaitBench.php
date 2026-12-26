<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;

use function Amp\async;

#[BeforeMethods('setUp')]
final class WaitBench
{
    private const int CALLS = 10_000;

    private const int ROUNDS = 5_000;

    private const int TIMEOUT = 5;

    private string $name = '';

    /** @var ?Suspension<mixed> */
    private ?Suspension $first = null;

    /** @var ?Suspension<mixed> */
    private ?Suspension $second = null;

    public int $running = 0;

    public int $turns = 0;

    /** @return Generator<string, array{name: string}> */
    public function runningImplementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
    }

    /** @return Generator<string, array{name: string}> */
    public function conditionImplementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'revolt' => ['name' => 'revolt'];
        yield 'amphp' => ['name' => 'amphp'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
    }

    #[ParamProviders('runningImplementations')]
    #[Revs(10)]
    #[Iterations(10)]
    public function benchRunning10000(): void
    {
        $this->running = 0;

        Scope::open(function (): void {
            for ($i = 0; $i < self::CALLS; ++$i) {
                if (Runtime::running()) {
                    ++$this->running;
                }
            }
        });
    }

    #[ParamProviders('conditionImplementations')]
    #[Revs(10)]
    #[Iterations(10)]
    public function benchConditionTimeouts10000(): void
    {
        $this->turns = match ($this->name) {
            'psr-components' => self::psrComponentsConditions(),
            'revolt' => $this->revoltConditions(),
            'amphp' => self::amphpConditions(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private static function psrComponentsConditions(): int
    {
        $turns = 0;
        $first = new Condition();
        $second = new Condition();

        Scope::all([
            static function () use ($first, $second, &$turns): void {
                for ($i = 0; $i < self::ROUNDS; ++$i) {
                    $first->wait(self::TIMEOUT);
                    ++$turns;
                    $second->wake();
                }
            },
            static function () use ($first, $second, &$turns): void {
                for ($i = 0; $i < self::ROUNDS; ++$i) {
                    $first->wake();
                    $second->wait(self::TIMEOUT);
                    ++$turns;
                }
            },
        ]);

        return $turns;
    }

    private function revoltConditions(): int
    {
        $turns = 0;

        EventLoop::queue(function () use (&$turns): void {
            $suspension = $this->first = EventLoop::getSuspension();

            for ($i = 0; $i < self::ROUNDS; ++$i) {
                self::revoltWait($suspension);
                ++$turns;
                $this->second?->resume(true);
            }
        });

        EventLoop::queue(function () use (&$turns): void {
            $suspension = $this->second = EventLoop::getSuspension();

            for ($i = 0; $i < self::ROUNDS; ++$i) {
                $this->first?->resume(true);
                self::revoltWait($suspension);
                ++$turns;
            }
        });

        EventLoop::run();
        $this->first = null;
        $this->second = null;

        return $turns;
    }

    /** @param Suspension<mixed> $suspension */
    private static function revoltWait(Suspension $suspension): void
    {
        $timer = EventLoop::delay(self::TIMEOUT, static fn() => $suspension->resume(false));
        $suspension->suspend();
        EventLoop::cancel($timer);
    }

    private static function amphpConditions(): int
    {
        $turns = 0;
        $toFirst = new DeferredFuture();
        $toSecond = new DeferredFuture();

        Future\await([
            async(static function () use (&$toFirst, &$toSecond, &$turns): void {
                for ($i = 0; $i < self::ROUNDS; ++$i) {
                    $toFirst->getFuture()->await(new TimeoutCancellation(self::TIMEOUT));
                    $toFirst = new DeferredFuture();
                    ++$turns;
                    $toSecond->complete(true);
                }
            }),
            async(static function () use (&$toFirst, &$toSecond, &$turns): void {
                for ($i = 0; $i < self::ROUNDS; ++$i) {
                    $toFirst->complete(true);
                    $toSecond->getFuture()->await(new TimeoutCancellation(self::TIMEOUT));
                    $toSecond = new DeferredFuture();
                    ++$turns;
                }
            }),
        ]);

        return $turns;
    }
}
