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
use PsrComponents\Async\Scope;
use React\Async;
use React\EventLoop\Loop;
use React\Promise;

use function Amp\async;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class SpawnBench
{
    private const int TASKS = 1_000;

    private string $name = '';

    /** @var array<mixed> */
    public array $values = [];

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
    }

    #[Revs(50)]
    #[Iterations(10)]
    public function benchSpawnJoin1000(): void
    {
        $this->values = match ($this->name) {
            'psr-components' => self::psrComponents(),
            'amphp' => self::amphp(),
            'react' => self::react(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    /** @return array<mixed> */
    private static function psrComponents(): array
    {
        $work = [];

        for ($i = 0; $i < self::TASKS; ++$i) {
            $work[] = static fn(): int => $i;
        }

        return Scope::all($work);
    }

    /** @return array<mixed> */
    private static function amphp(): array
    {
        $futures = [];

        for ($i = 0; $i < self::TASKS; ++$i) {
            $futures[] = async(static fn(): int => $i);
        }

        return Future\await($futures);
    }

    /** @return array<mixed> */
    private static function react(): array
    {
        $promises = [];

        for ($i = 0; $i < self::TASKS; ++$i) {
            $promises[] = Async\async(static fn(): int => $i)();
        }

        $values = [];
        Promise\all($promises)->then(static function (array $all) use (&$values): void {
            $values = $all;
        });
        Loop::run();

        return $values;
    }
}
