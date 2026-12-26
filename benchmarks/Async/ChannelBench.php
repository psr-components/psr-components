<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Channel;
use PsrComponents\Async\Scope;
use UnexpectedValueException;

use function Amp\async;
use function Amp\Sync\createChannelPair;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class ChannelBench
{
    private const int VALUES = 10_000;

    private string $name = '';

    public int $last = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'amphp' => ['name' => 'amphp'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
    }

    #[Revs(10)]
    #[Iterations(10)]
    public function benchPingPong10000(): void
    {
        $this->last = match ($this->name) {
            'psr-components' => self::psrComponents(),
            'amphp' => self::amphp(),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private static function psrComponents(): int
    {
        $requests = new Channel();
        $replies = new Channel();

        [$last] = Scope::all([
            static function () use ($requests, $replies): int {
                $last = 0;

                for ($value = 1; $value < self::VALUES; $value += 2) {
                    $requests->send($value);
                    $last = self::int($replies->receive());
                }

                return $last;
            },
            static function () use ($requests, $replies): int {
                for ($i = 0; $i < self::VALUES / 2; ++$i) {
                    $replies->send(self::int($requests->receive()) + 1);
                }

                return 0;
            },
        ]);

        return $last;
    }

    private static function amphp(): int
    {
        [$left, $right] = createChannelPair();

        $ping = async(static function () use ($left): int {
            $last = 0;

            for ($value = 1; $value < self::VALUES; $value += 2) {
                $left->send($value);
                $last = self::int($left->receive());
            }

            return $last;
        });

        $pong = async(static function () use ($right): void {
            for ($i = 0; $i < self::VALUES / 2; ++$i) {
                $right->send(self::int($right->receive()) + 1);
            }
        });

        $last = self::int($ping->await());
        $pong->await();

        return $last;
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : throw new UnexpectedValueException('The channel carried something other than an int.');
    }
}
