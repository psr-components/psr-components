<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Amp\Future;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;
use React\Async;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use Revolt\EventLoop;

use function Amp\async;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class PassBench
{
    private const int TASKS = 100;

    private const int PASSES = 1_000;

    private string $name = '';

    public int $passes = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'revolt' => ['name' => 'revolt'];
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
    }

    #[Revs(1)]
    #[Iterations(10)]
    #[Warmup(1)]
    public function benchPass100x1000(): void
    {
        $this->passes = match ($this->name) {
            'revolt' => self::revolt(),
            'amphp' => self::amphp(),
            'react' => self::react(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private static function revolt(): int
    {
        $passes = 0;

        for ($i = 0; $i < self::TASKS; ++$i) {
            EventLoop::queue(static function () use (&$passes): void {
                $suspension = EventLoop::getSuspension();

                for ($pass = 0; $pass < self::PASSES; ++$pass) {
                    EventLoop::defer(static fn() => $suspension->resume());
                    $suspension->suspend();
                    ++$passes;
                }
            });
        }

        EventLoop::run();

        return $passes;
    }

    private static function amphp(): int
    {
        $passes = 0;
        $futures = [];

        for ($i = 0; $i < self::TASKS; ++$i) {
            $futures[] = async(static function () use (&$passes): void {
                $suspension = EventLoop::getSuspension();

                for ($pass = 0; $pass < self::PASSES; ++$pass) {
                    EventLoop::defer(static fn() => $suspension->resume());
                    $suspension->suspend();
                    ++$passes;
                }
            });
        }

        Future\await($futures);

        return $passes;
    }

    private static function react(): int
    {
        $passes = 0;

        for ($i = 0; $i < self::TASKS; ++$i) {
            Async\async(static function () use (&$passes): void {
                for ($pass = 0; $pass < self::PASSES; ++$pass) {
                    $deferred = new Deferred();
                    Loop::futureTick(static fn() => $deferred->resolve(null));
                    Async\await($deferred->promise());
                    ++$passes;
                }
            })();
        }

        Loop::run();

        return $passes;
    }
}
