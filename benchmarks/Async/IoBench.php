<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Io;
use PsrComponents\Async\Scope;
use React\Async;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Promise;
use React\Promise\Deferred;
use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use RuntimeException;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[ParamProviders('implementations')]
final class IoBench
{
    private const int ROUND_TRIPS = 1_000;

    private const int IDLE = 500;

    private const int TIMEOUT = 5;

    private string $name = '';

    /** @var resource */
    private mixed $left;

    /** @var resource */
    private mixed $right;

    /** @var list<resource> */
    private array $idle = [];

    /** @var list<resource> */
    private array $quiet = [];

    public int $received = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'revolt' => ['name' => 'revolt'];
        yield 'react' => ['name' => 'react'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];
        [$this->left, $this->right] = self::pair();
    }

    public function openIdle(): void
    {
        for ($i = 0; $i < self::IDLE; ++$i) {
            [$this->idle[], $this->quiet[]] = self::pair();
        }
    }

    public function tearDown(): void
    {
        foreach ([$this->left, $this->right, ...$this->idle, ...$this->quiet] as $stream) {
            fclose($stream);
        }

        $this->idle = [];
        $this->quiet = [];
    }

    #[Revs(30)]
    #[Iterations(10)]
    public function benchRoundTrips(): void
    {
        $this->received = $this->roundTrips([]);
    }

    #[BeforeMethods('openIdle')]
    #[Revs(2)]
    #[Iterations(10)]
    public function benchRoundTripsIdle500(): void
    {
        $this->received = $this->roundTrips($this->idle);
    }

    #[Revs(30)]
    #[Iterations(10)]
    public function benchRoundTripsTimed(): void
    {
        $this->received = match ($this->name) {
            'psr-components' => self::psrComponentsTimed($this->left, $this->right),
            'revolt' => self::revoltTimed($this->left, $this->right),
            'react' => self::reactTimed($this->left, $this->right),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    /** @param list<resource> $idle */
    private function roundTrips(array $idle): int
    {
        return match ($this->name) {
            'psr-components' => self::psrComponents($this->left, $this->right, $idle),
            'revolt' => self::revolt($this->left, $this->right, $idle),
            'react' => self::react($this->left, $this->right, $idle),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    /**
     * @param resource $left
     * @param resource $right
     * @param list<resource> $idle
     */
    private static function psrComponents(mixed $left, mixed $right, array $idle): int
    {
        return Scope::open(static function (Scope $scope) use ($left, $right, $idle): int {
            foreach ($idle as $stream) {
                $scope->spawn(static function () use ($stream): void {
                    Io::readable($stream);
                });
            }

            $received = 0;

            Scope::all([
                static function () use ($right): void {
                    for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                        Io::readable($right);
                        fwrite($right, (string) fread($right, 1));
                    }
                },
                static function () use ($left, &$received): void {
                    for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                        fwrite($left, 'x');
                        Io::readable($left);
                        $received += \strlen((string) fread($left, 1));
                    }
                },
            ]);

            $scope->cancel();

            return $received;
        });
    }

    /**
     * @param resource $left
     * @param resource $right
     * @param list<resource> $idle
     */
    private static function revolt(mixed $left, mixed $right, array $idle): int
    {
        $cancelled = new RuntimeException('The idle wait was cancelled.');
        /** @var list<Suspension<mixed>> $parked */
        $parked = [];
        $running = 2;
        $finish = static function () use (&$running, &$parked, $cancelled): void {
            if (--$running === 0) {
                foreach ($parked as $suspension) {
                    $suspension->throw($cancelled);
                }
            }
        };
        $received = 0;

        foreach ($idle as $stream) {
            EventLoop::queue(static function () use ($stream, &$parked): void {
                $suspension = EventLoop::getSuspension();
                $watcher = EventLoop::onReadable($stream, static function () use ($suspension): void {
                    $suspension->resume();
                });
                $parked[] = $suspension;

                try {
                    $suspension->suspend();
                } catch (RuntimeException) {
                } finally {
                    EventLoop::cancel($watcher);
                }
            });
        }

        EventLoop::queue(static function () use ($right, $finish): void {
            $suspension = EventLoop::getSuspension();
            $watcher = self::revoltWatcher($right, $suspension);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                EventLoop::enable($watcher);
                $suspension->suspend();
                fwrite($right, (string) fread($right, 1));
            }

            EventLoop::cancel($watcher);
            $finish();
        });

        EventLoop::queue(static function () use ($left, $finish, &$received): void {
            $suspension = EventLoop::getSuspension();
            $watcher = self::revoltWatcher($left, $suspension);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                fwrite($left, 'x');
                EventLoop::enable($watcher);
                $suspension->suspend();
                $received += \strlen((string) fread($left, 1));
            }

            EventLoop::cancel($watcher);
            $finish();
        });

        EventLoop::run();

        return $received;
    }

    /**
     * @param resource $stream
     * @param Suspension<mixed> $suspension
     */
    private static function revoltWatcher(mixed $stream, Suspension $suspension): string
    {
        return EventLoop::disable(EventLoop::onReadable($stream, static function (string $watcher) use ($suspension): void {
            EventLoop::disable($watcher);
            $suspension->resume();
        }));
    }

    /**
     * @param resource $left
     * @param resource $right
     * @param list<resource> $idle
     */
    private static function react(mixed $left, mixed $right, array $idle): int
    {
        $cancelled = new RuntimeException('The idle wait was cancelled.');
        $parked = [];
        $received = 0;

        foreach ($idle as $stream) {
            Async\async(static function () use ($stream, &$parked): void {
                $deferred = new Deferred();
                $parked[] = $deferred;
                Loop::addReadStream($stream, static function () use ($deferred): void {
                    $deferred->resolve(null);
                });

                try {
                    Async\await($deferred->promise());
                } catch (RuntimeException) {
                } finally {
                    Loop::removeReadStream($stream);
                }
            })();
        }

        $echo = Async\async(static function () use ($right): void {
            $waiting = null;
            self::reactListener($right, $waiting);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                $waiting = new Deferred();
                Async\await($waiting->promise());
                fwrite($right, (string) fread($right, 1));
            }

            Loop::removeReadStream($right);
        })();

        $ping = Async\async(static function () use ($left, &$received): void {
            $waiting = null;
            self::reactListener($left, $waiting);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                fwrite($left, 'x');
                $waiting = new Deferred();
                Async\await($waiting->promise());
                $received += \strlen((string) fread($left, 1));
            }

            Loop::removeReadStream($left);
        })();

        Promise\all([$echo, $ping])->then(static function () use (&$parked, $cancelled): void {
            foreach ($parked as $deferred) {
                $deferred->reject($cancelled);
            }
        });
        Loop::run();

        return $received;
    }

    /**
     * @param resource $stream
     * @param ?Deferred<null> $waiting
     */
    private static function reactListener(mixed $stream, ?Deferred &$waiting): void
    {
        Loop::addReadStream($stream, static function () use (&$waiting): void {
            $deferred = $waiting;
            $waiting = null;
            $deferred?->resolve(null);
        });
    }

    /**
     * @param resource $left
     * @param resource $right
     */
    private static function psrComponentsTimed(mixed $left, mixed $right): int
    {
        $received = 0;

        Scope::all([
            static function () use ($right): void {
                for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                    Io::readable($right, self::TIMEOUT);
                    fwrite($right, (string) fread($right, 1));
                }
            },
            static function () use ($left, &$received): void {
                for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                    fwrite($left, 'x');
                    Io::readable($left, self::TIMEOUT);
                    $received += \strlen((string) fread($left, 1));
                }
            },
        ]);

        return $received;
    }

    /**
     * @param resource $left
     * @param resource $right
     */
    private static function revoltTimed(mixed $left, mixed $right): int
    {
        $received = 0;

        EventLoop::queue(static function () use ($right): void {
            $suspension = EventLoop::getSuspension();
            [$watcher, $timer] = self::revoltTimedWatchers($right, $suspension);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                EventLoop::enable($watcher);
                EventLoop::enable($timer);
                $suspension->suspend();
                fwrite($right, (string) fread($right, 1));
            }

            EventLoop::cancel($watcher);
            EventLoop::cancel($timer);
        });

        EventLoop::queue(static function () use ($left, &$received): void {
            $suspension = EventLoop::getSuspension();
            [$watcher, $timer] = self::revoltTimedWatchers($left, $suspension);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                fwrite($left, 'x');
                EventLoop::enable($watcher);
                EventLoop::enable($timer);
                $suspension->suspend();
                $received += \strlen((string) fread($left, 1));
            }

            EventLoop::cancel($watcher);
            EventLoop::cancel($timer);
        });

        EventLoop::run();

        return $received;
    }

    /**
     * @param resource $stream
     * @param Suspension<mixed> $suspension
     * @return array{string, string}
     */
    private static function revoltTimedWatchers(mixed $stream, Suspension $suspension): array
    {
        $timer = EventLoop::disable(EventLoop::delay(self::TIMEOUT, static function () use ($suspension): void {
            $suspension->throw(new RuntimeException('The read timed out.'));
        }));
        $watcher = EventLoop::disable(EventLoop::onReadable($stream, static function (string $watcher) use ($suspension, $timer): void {
            EventLoop::disable($watcher);
            EventLoop::disable($timer);
            $suspension->resume();
        }));

        return [$watcher, $timer];
    }

    /**
     * @param resource $left
     * @param resource $right
     */
    private static function reactTimed(mixed $left, mixed $right): int
    {
        $received = 0;

        Async\async(static function () use ($right): void {
            $waiting = null;
            self::reactListener($right, $waiting);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                $waiting = new Deferred();
                $timer = self::reactTimer($waiting);
                Async\await($waiting->promise());
                Loop::cancelTimer($timer);
                fwrite($right, (string) fread($right, 1));
            }

            Loop::removeReadStream($right);
        })();

        Async\async(static function () use ($left, &$received): void {
            $waiting = null;
            self::reactListener($left, $waiting);

            for ($i = 0; $i < self::ROUND_TRIPS; ++$i) {
                fwrite($left, 'x');
                $waiting = new Deferred();
                $timer = self::reactTimer($waiting);
                Async\await($waiting->promise());
                Loop::cancelTimer($timer);
                $received += \strlen((string) fread($left, 1));
            }

            Loop::removeReadStream($left);
        })();

        Loop::run();

        return $received;
    }

    /** @param Deferred<mixed> $waiting */
    private static function reactTimer(Deferred $waiting): TimerInterface
    {
        return Loop::addTimer(self::TIMEOUT, static function () use ($waiting): void {
            $waiting->reject(new RuntimeException('The read timed out.'));
        });
    }

    /** @return array{resource, resource} */
    private static function pair(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('stream_socket_pair() failed.');
        }

        [$one, $two] = $pair;
        stream_set_blocking($one, false);
        stream_set_blocking($two, false);

        return [$one, $two];
    }
}
