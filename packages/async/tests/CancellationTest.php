<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\Records;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\Waiting;

it('delivers Cancelled where a cancelled task waits, and its scope does not fail', function (): void {
    $log = [];
    [$value, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): string {
        $task = $scope->spawn(static function () use (&$log): void {
            try {
                Task::sleep(10);
            } catch (Cancelled $cancelled) {
                $log[] = 'cancelled';

                throw $cancelled;
            }
        });
        Task::sleep(1);
        $task->cancel();

        try {
            $task->await();
        } catch (Cancelled) {
            $log[] = 'await threw';
        }

        return 'body value';
    });

    expect($value)->toBe('body value')->and($log)->toBe(['cancelled', 'await threw'])->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('repeats Cancelled at every later suspension point', function (): void {
    $caught = 0;
    Virtual::scope(static function (Scope $scope) use (&$caught): void {
        $task = $scope->spawn(static function () use (&$caught): void {
            for ($i = 0; $i < 3; ++$i) {
                try {
                    Task::sleep(10);
                } catch (Throwable) {
                    ++$caught;
                }
            }
        });
        Task::pass();
        $task->cancel();
    });

    expect($caught)->toBe(3);
});

it('never runs a task cancelled before its first turn', function (): void {
    $ran = false;
    Scope::open(static function (Scope $scope) use (&$ran): void {
        $scope->spawn(static function () use (&$ran): void {
            $ran = true;
        })->cancel();
    });

    expect($ran)->toBeFalse();
});

it('cancels the tasks of a scope, not its body', function (): void {
    $log = [];
    [$value] = Virtual::scope(static function (Scope $scope) use (&$log): string {
        foreach ([1, 2] as $n) {
            $scope->spawn(static function () use (&$log, $n): void {
                try {
                    Task::sleep(10);
                } finally {
                    $log[] = "task {$n} unwound";
                }
            });
        }
        Task::sleep(1);
        $scope->cancel();
        Task::sleep(1);
        $late = $scope->spawn(static fn(): string => 'spawned after cancel');

        return $late->await();
    });

    expect($value)->toBe('spawned after cancel')->and($log)->toEqualCanonicalizing(['task 1 unwound', 'task 2 unwound']);
});

it('cancels everything under a cancelled task', function (): void {
    $log = [];
    Virtual::scope(static function (Scope $scope) use (&$log): void {
        $task = $scope->spawn(static function () use (&$log): void {
            Scope::open(static function (Scope $inner) use (&$log): void {
                $inner->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(10);
                    } finally {
                        $log[] = 'grandchild unwound';
                    }
                });

                try {
                    Task::sleep(10);
                } finally {
                    $log[] = 'inner body unwound';
                }
            });
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toEqualCanonicalizing(['grandchild unwound', 'inner body unwound']);
});

it('runs clean-up that waits inside a shield, then cancels again', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $task = $scope->spawn(static function () use (&$log): void {
            try {
                Task::sleep(10);
            } finally {
                Scope::shield(static function () use (&$log): void {
                    Task::sleep(2);
                    $log[] = 'cleaned up';
                }, timeout: 5);

                try {
                    Task::pass();
                } catch (Cancelled) {
                    $log[] = 'cancelled again';
                }
            }
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['cleaned up', 'cancelled again'])->and(Virtual::elapsed($clock))->toBe(3.0);
});

it('does not enter a shield that is running when its task is cancelled', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $task = $scope->spawn(static function () use (&$log): void {
            Scope::open(static function () use (&$log): void {
                Scope::shield(static function (Scope $shield) use (&$log): void {
                    $shield->spawn(static function () use (&$log): void {
                        Task::sleep(2);
                        $log[] = 'task in the shield finished';
                    });
                    Scope::open(static function () use (&$log): void {
                        Task::sleep(2);
                        $log[] = 'scope in the shield finished';
                    });
                }, timeout: 5);

                try {
                    Task::pass();
                } catch (Cancelled $cancelled) {
                    $log[] = 'cancelled after the shield';

                    throw $cancelled;
                }
            });
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['scope in the shield finished', 'task in the shield finished', 'cancelled after the shield'])
        ->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('times a shield out', function (): void {
    [$seconds] = Virtual::run(static function (): float {
        try {
            Scope::shield(static fn() => Task::sleep(10), timeout: 2);
        } catch (TimedOut $timedOut) {
            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($seconds)->toBe(2.0);
});

it('throws TimedOut when the timeout interrupts the body', function (): void {
    [$seconds, $clock] = Virtual::run(static function (): float {
        try {
            Scope::open(static fn() => Task::sleep(10), timeout: 2.5);
        } catch (TimedOut $timedOut) {
            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($seconds)->toBe(2.5)->and(Virtual::elapsed($clock))->toBe(2.5);
});

it('throws TimedOut when the timeout interrupts a task after the body returned', function (): void {
    [$timedOut] = Virtual::run(static function (): bool {
        try {
            Scope::open(static function (Scope $scope): string {
                $scope->spawn(static fn() => Task::sleep(10));

                return 'body value';
            }, timeout: 2);
        } catch (TimedOut) {
            return true;
        }

        return false;
    });

    expect($timedOut)->toBeTrue();
});

it('keeps the value when nothing was interrupted', function (): void {
    [$value, $clock] = Virtual::run(static function (): string {
        $value = Scope::open(static function (): string {
            Task::sleep(1);

            return 'in time';
        }, timeout: 60);
        Task::sleep(1);

        return $value;
    });

    expect($value)->toBe('in time')->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('keeps the value of a body that caught the Cancelled of its timeout', function (): void {
    [$value, $clock] = Virtual::run(static fn(): string => Scope::open(static function (): string {
        try {
            Task::sleep(10);
        } catch (Cancelled) {
            return 'caught';
        }

        return 'slept';
    }, timeout: 1));

    expect($value)->toBe('caught')->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('leaves no timer behind once open() has returned or thrown', function (): void {
    $runtime = new Runtime(new FakeClock('2026-01-01 00:00:00'));
    $timers = static function () use ($runtime): int {
        $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);

        return new ReflectionProperty(Loop::class, 'timers')->getValue($loop)?->count() ?? 0;
    };
    $counts = $runtime->run(static function () use ($timers): array {
        $counts = [];
        Scope::open(static fn(): int => 1, timeout: 60);
        $counts[] = $timers();

        try {
            Scope::shield(static fn() => throw new DomainException('boom'), timeout: 60);
        } catch (DomainException) {
            $counts[] = $timers();
        }

        return $counts;
    });

    expect($counts)->toBe([0, 0]);
});

it('times out at the first suspension with a timeout of zero', function (Closure $suspend): void {
    $log = [];
    [$timedOut] = Virtual::run(static function () use (&$log, $suspend): bool {
        try {
            Scope::open(static function () use (&$log, $suspend): void {
                $log[] = 'started';
                $suspend();
                $log[] = 'not reached';
            }, timeout: 0);
        } catch (TimedOut) {
            return true;
        }

        return false;
    });

    expect($timedOut)->toBeTrue()->and($log)->toBe(['started']);
})->with([
    'sleep' => [static fn() => Task::sleep(1)],
    'sleep(0)' => [static fn() => Task::sleep(0)],
    'pass' => [static fn() => Task::pass()],
]);

it('rethrows the failure, not the timeout, when a task failed first', function (): void {
    $boom = new DomainException('boom');

    expect(static fn() => Virtual::scope(static function (Scope $scope) use ($boom): void {
        $scope->spawn(static function () use ($boom): never {
            Task::sleep(1);

            throw $boom;
        });
        Task::sleep(10);
    }, timeout: 2))->toThrow($boom);
});

it('rethrows Cancelled from a scope its parent cancelled', function (): void {
    $log = [];
    Virtual::scope(static function (Scope $scope) use (&$log): void {
        $task = $scope->spawn(static function () use (&$log): void {
            try {
                Scope::open(static fn() => Task::sleep(10));
            } catch (Cancelled $cancelled) {
                $log[] = 'open rethrew Cancelled';

                throw $cancelled;
            }
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['open rethrew Cancelled']);
});

it('interrupts the siblings and the body when a task fails', function (): void {
    $log = [];
    $clock = new FakeClock('2026-01-01 00:00:00');
    $records = new Records();

    try {
        Virtual::scope(static function (Scope $scope) use (&$log): void {
            $scope->spawn(static function () use (&$log): void {
                try {
                    Task::sleep(10);
                } finally {
                    $log[] = 'sibling unwound';
                }
            });
            $scope->spawn(static function (): never {
                Task::sleep(1);

                throw new DomainException('boom');
            });

            try {
                Task::sleep(10);
            } finally {
                $log[] = 'body unwound';
            }
        }, $records, $clock);
    } catch (DomainException) {
    }

    expect($log)->toEqualCanonicalizing(['sibling unwound', 'body unwound'])->and(Virtual::elapsed($clock))->toBe(1.0)
        ->and($records->warnings())->toBe([]);
});

it('treats a Cancelled that escapes an uncancelled task as its failure', function (): void {
    $failed = false;

    try {
        Scope::open(static function (Scope $scope): void {
            $victim = $scope->spawn(static fn() => Task::sleep(10));
            $scope->spawn(static fn() => $victim->await());
            Task::pass();
            $victim->cancel();
        });
    } catch (Cancelled) {
        $failed = true;
    }

    expect($failed)->toBeTrue();
});

it('delivers Cancelled as an Error that catch (Exception) lets through', function (): void {
    $caught = [];
    Virtual::scope(static function (Scope $scope) use (&$caught): void {
        $task = $scope->spawn(static function () use (&$caught): void {
            try {
                try {
                    Task::sleep(10);
                } catch (Exception) {
                    $caught[] = Exception::class;
                }
            } catch (Error $error) {
                $caught[] = $error::class;
            }
        });
        Task::pass();
        $task->cancel();
    });

    expect($caught)->toBe([Cancelled::class]);
});

it('does nothing when a finished task or a returned scope is cancelled', function (): void {
    [$kept] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $task = $scope->spawn(static fn(): int => 4);
        Task::pass();

        return [$scope, $task];
    }));
    [$scope, $task] = $kept;
    $scope->cancel();
    $task->cancel();

    expect($task->await())->toBe(4);
});

it('leaves the scope and its other tasks running when a finished task is cancelled', function (): void {
    [$result] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $first = $scope->spawn(static fn(): int => 4);
        $second = $scope->spawn(static function (): int {
            Task::sleep(1);

            return 5;
        });
        Task::pass();
        $first->cancel();

        return [$first->await(), $second->await()];
    }));

    expect($result)->toBe([4, 5]);
});

it('rejects a shield timeout it cannot keep', function (float|int $timeout): void {
    try {
        Scope::shield(static fn(): int => 1, $timeout);
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('timeout');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
})->with([-1, NAN, INF]);

it('runs a shield outside any runtime', function (): void {
    expect(Scope::shield(static fn(Scope $scope): int => $scope->spawn(static fn(): int => 6)->await(), timeout: 1))->toBe(6);
});

it('throws Cancelled from await() in a cancelled task without waiting', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $slow = $scope->spawn(static fn() => Task::sleep(5));
        $task = $scope->spawn(static function () use ($slow, &$log): void {
            try {
                Task::sleep(10);
            } finally {
                try {
                    $slow->await();
                    $log[] = 'await returned';
                } catch (Cancelled) {
                    $log[] = 'await threw';
                }
            }
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['await threw'])->and(Virtual::elapsed($clock))->toBe(5.0);
});

it('takes a cancelled task off the queue it waited in', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $slow = $scope->spawn(static function (): string {
            Task::sleep(2);

            return 'slow finished';
        });
        $waiter = $scope->spawn(static function () use ($slow, &$log): void {
            try {
                $slow->await();
            } finally {
                Scope::shield(static function () use (&$log): void {
                    Task::sleep(5);
                    $log[] = 'slept in the shield';
                }, timeout: 10);
            }
        });
        Task::sleep(1);
        $waiter->cancel();
        $log[] = $slow->await();
    });

    expect($log)->toBe(['slow finished', 'slept in the shield'])->and(Virtual::elapsed($clock))->toBe(6.0);
});

it('waits in open() for the tasks of a scope whose task was cancelled', function (bool $bodyWaits): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log, $bodyWaits): void {
        $task = $scope->spawn(static function () use (&$log, $bodyWaits): void {
            try {
                Scope::open(static function (Scope $inner) use (&$log, $bodyWaits): void {
                    $inner->spawn(static function () use (&$log): void {
                        try {
                            Task::sleep(10);
                        } finally {
                            Scope::shield(static function () use (&$log): void {
                                Task::sleep(2);
                                $log[] = 'task cleaned up';
                            }, timeout: 5);
                        }
                    });

                    if ($bodyWaits) {
                        Task::sleep(10);
                    }
                });
            } finally {
                $log[] = 'open returned';
            }
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['task cleaned up', 'open returned'])->and(Virtual::elapsed($clock))->toBe(3.0);
})->with(['while the body waits' => [true], 'while open() joins' => [false]]);

it('waits in open() for the tasks of a scope whose own deadline passed during the join', function (): void {
    $log = [];
    [$seconds, $clock] = Virtual::run(static function () use (&$log): float {
        try {
            Scope::open(static function (Scope $scope) use (&$log): void {
                $scope->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(10);
                    } finally {
                        Scope::shield(static function () use (&$log): void {
                            Task::sleep(2);
                            $log[] = 'task cleaned up';
                        }, timeout: 5);
                    }
                });
            }, timeout: 1);
        } catch (TimedOut $timedOut) {
            $log[] = 'open threw TimedOut';
            Task::sleep(1);
            $log[] = 'slept after';

            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($seconds)->toBe(1.0)->and($log)->toBe(['task cleaned up', 'open threw TimedOut', 'slept after'])->and(Virtual::elapsed($clock))->toBe(4.0);
});

it('throws Cancelled at once from every suspending call of a task being torn down', function (): void {
    $records = new Records();
    $log = [];
    $tasks = [];
    $caught = null;
    [, $clock] = Virtual::run(static function () use (&$log, &$tasks, &$caught): void {
        try {
            Scope::open(static function (Scope $scope) use (&$log, &$tasks): void {
                $scope->spawn(static function () use (&$log, &$tasks): void {
                    Scope::open(static function (Scope $inner) use (&$log, &$tasks): void {
                        $inner->spawn(static function () use (&$log, &$tasks): void {
                            try {
                                Task::sleep(5);
                            } finally {
                                try {
                                    Task::sleep(1);
                                    $log[] = 'slept';
                                } catch (Cancelled) {
                                    $log[] = 'sleep threw';
                                }

                                try {
                                    Task::pass();
                                    $log[] = 'passed';
                                } catch (Cancelled) {
                                    $log[] = 'pass threw';
                                }

                                $log[] = Scope::open(static function (Scope $late) use (&$tasks): string {
                                    $tasks[] = $late->spawn(static fn(): string => 'ran');

                                    return 'scope returned';
                                });
                                $log[] = Scope::shield(static function () use (&$log): string {
                                    $log[] = 'shield body ran';

                                    try {
                                        Task::sleep(1);
                                    } catch (Cancelled) {
                                        return 'sleep in the shield threw';
                                    }

                                    return 'slept in the shield';
                                }, timeout: 1);
                                Task::sleep(1);
                            }
                        });
                        Task::pass();
                        Fiber::suspend();
                    });
                });
            });
        } catch (ForeignSuspension $caught) {
        }
    }, $records);

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)
        ->and($log)->toBe(['sleep threw', 'pass threw', 'scope returned', 'shield body ran', 'sleep in the shield threw'])
        ->and($tasks)->toHaveCount(1)->and($tasks[0]->done)->toBeTrue()->and(static fn() => $tasks[0]->await())->toThrow(Cancelled::class)
        ->and($clock->slept())->toBe([5.0])->and(Virtual::elapsed($clock))->toBe(0.0)->and($records->warnings())->toBe([]);
});

it('throws Cancelled at once from a suspending call of a task that suspended its Fiber itself', function (): void {
    $log = [];
    Virtual::run(static function () use (&$log): void {
        try {
            Scope::open(static function (Scope $scope) use (&$log): void {
                $scope->spawn(static fn(): int => 1);
                Task::pass();
                $scope->spawn(static function () use (&$log): void {
                    try {
                        Fiber::suspend();
                    } finally {
                        try {
                            Task::sleep(1);
                            $log[] = 'slept';
                        } catch (Cancelled) {
                            $log[] = 'sleep threw';
                        }
                    }
                });
            });
        } catch (ForeignSuspension) {
            $log[] = 'scope failed';
        }
    });

    expect($log)->toBe(['sleep threw', 'scope failed']);
});

it('throws Cancelled at once from a suspending call of a run being discarded', function (): void {
    $clock = new ProbeClock();
    $runtime = new Runtime($clock);
    $boom = new DomainException('clock failed');
    $reads = 0;
    $log = [];
    $clock->probe = static function () use ($clock, $boom, &$reads): void {
        if (Loop::strand() === null && ++$reads === 2) {
            $clock->probe = null;

            throw $boom;
        }
    };

    $caught = null;

    try {
        $runtime->run(static function () use (&$log): void {
            try {
                Task::sleep(1);
            } finally {
                try {
                    Task::sleep(1);
                } catch (Cancelled) {
                    $log[] = 'sleep threw';
                }
            }
        });
    } catch (DomainException $caught) {
    }

    expect($caught)->toBe($boom)->and($log)->toBe(['sleep threw'])->and($clock->clock->slept())->toBe([1.0]);
});

it('clears the deadline of a scope it tears down', function (bool $waited): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $runtime = new Runtime($clock);
    $kept = null;
    $caught = null;

    try {
        $runtime->run(static function () use (&$kept, $waited): void {
            Scope::open(static function (Scope $scope) use (&$kept, $waited): void {
                $scope->spawn(static function () use (&$kept, $waited): void {
                    Scope::open(static function () use (&$kept, $waited): void {
                        if ($waited) {
                            Task::pass();
                        }

                        $kept = Fiber::getCurrent();
                        Fiber::suspend();
                    }, timeout: 5);
                });
            });
        });
    } catch (ForeignSuspension $caught) {
    }

    $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);
    $timers = new ReflectionProperty(Loop::class, 'timers')->getValue($loop);

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)->and($kept)->toBeInstanceOf(Fiber::class)
        ->and($timers?->count() ?? 0)->toBe(0)
        ->and($runtime->run(static function (): string {
            Task::sleep(10);

            return 'second';
        }))->toBe('second')->and(Virtual::elapsed($clock))->toBe(10.0);
})->with(['before its body waited' => [false], 'after its body waited' => [true]]);

it('lets a task being torn down reach the loop through Waiting::wait()', function (bool $discarded): void {
    $clock = new ProbeClock();
    $reads = 0;
    $clock->probe = static function () use ($clock, $discarded, &$reads): void {
        if ($discarded && Loop::strand() === null && ++$reads === 2) {
            $clock->probe = null;

            throw new DomainException('clock failed');
        }
    };
    $log = [];

    try {
        new Runtime($clock)->run(static function () use (&$log, $discarded): void {
            Scope::open(static function (Scope $scope) use (&$log, $discarded): void {
                $scope->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(5);
                    } finally {
                        try {
                            $log[] = Waiting::wait(new SystemClock(), 1) ? 'waited' : 'refused';
                        } catch (Cancelled) {
                            $log[] = 'wait threw';
                        }
                    }
                });
                Task::pass();

                if (!$discarded) {
                    Fiber::suspend();
                }

                Task::sleep(5);
            });
        });
    } catch (DomainException|ForeignSuspension) {
    }

    expect($log)->toBe(['wait threw']);
})->with(['after a foreign suspension' => [false], 'while a failed run is discarded' => [true]]);

it('keeps a task being torn down recognised after a run inside its finally tears down its own task', function (): void {
    $log = [];
    Virtual::run(static function () use (&$log): void {
        try {
            Scope::open(static function (Scope $scope) use (&$log): void {
                $scope->spawn(static function () use (&$log): void {
                    Scope::open(static function (Scope $inner) use (&$log): void {
                        $inner->spawn(static function () use (&$log): void {
                            try {
                                Task::sleep(5);
                            } finally {
                                try {
                                    new Runtime(new FakeClock('2026-01-01 00:00:00'))->run(static fn() => Fiber::suspend());
                                } catch (ForeignSuspension) {
                                    $log[] = 'nested run failed';
                                }

                                try {
                                    Task::pass();
                                    $log[] = 'passed';
                                } catch (Cancelled) {
                                    $log[] = 'pass threw';
                                }
                            }
                        });
                        Task::pass();
                        Fiber::suspend();
                    });
                });
            });
        } catch (ForeignSuspension) {
        }
    });

    expect($log)->toBe(['nested run failed', 'pass threw']);
});

it('does nothing when the frame of a scope that has closed is cancelled', function (): void {
    [$value] = Virtual::run(static function (): string {
        $kept = Scope::open(static fn(Scope $scope): Scope => $scope);
        new ReflectionProperty(Scope::class, 'frame')->getValue($kept)->cancel();
        Task::sleep(1);

        return 'slept';
    });

    expect($value)->toBe('slept');
});

it('times a scope out at the next turn when its deadline passed before it first waited', function (Closure $wait): void {
    [$seconds, $clock] = Virtual::run(static function (FakeClock $clock) use ($wait): float {
        try {
            Scope::open(static function (Scope $scope) use ($clock, $wait): void {
                $clock->advance(3);
                $wait($scope);
            }, timeout: 2);
        } catch (TimedOut $timedOut) {
            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($seconds)->toBe(2.0)->and(Virtual::elapsed($clock))->toBe(3.0);
})->with([
    'sleep' => [static fn() => Task::sleep(10)],
    'wait on a condition' => [static fn() => new Condition()->wait()],
    'join a task' => [static fn(Scope $scope) => $scope->spawn(static fn() => Task::sleep(10))],
]);

it('times a scope out when its deadline and the sleep in its body fall due together', function (): void {
    [$outcome, $clock] = Virtual::run(static function (): string {
        try {
            Scope::open(static fn() => Task::sleep(1), timeout: 1);
        } catch (TimedOut) {
            return 'timed out';
        }

        return 'slept';
    });

    expect($outcome)->toBe('timed out')->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('times out the outer of two nested scopes whose deadlines fall due together, and cancels the inner', function (): void {
    $inner = null;
    [$seconds] = Virtual::run(static function () use (&$inner): float {
        try {
            Scope::open(static function () use (&$inner): void {
                try {
                    Scope::open(static fn() => Task::sleep(10), timeout: 1);
                } catch (Cancelled|TimedOut $thrown) {
                    $inner = $thrown::class;

                    throw $thrown;
                }
            }, timeout: 1);
        } catch (TimedOut $timedOut) {
            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($inner)->toBe(Cancelled::class)->and($seconds)->toBe(1.0);
});

it('times out nested scopes at their own deadlines', function (int $outer, int $inner, string $thrown, float $seconds): void {
    $log = [];
    [$outerSeconds, $clock] = Virtual::run(static function () use ($outer, $inner, &$log): float {
        try {
            Scope::open(static function () use ($inner, &$log): void {
                try {
                    Scope::open(static fn() => Task::sleep(10), timeout: $inner);
                } catch (Cancelled|TimedOut $thrown) {
                    $log[] = $thrown::class;
                }

                Task::sleep(10);
            }, timeout: $outer);
        } catch (TimedOut $timedOut) {
            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($log)->toBe([$thrown])->and($outerSeconds)->toBe((float) $outer)->and(Virtual::elapsed($clock))->toBe($seconds);
})->with([
    'the outer first' => [1, 2, Cancelled::class, 1.0],
    'the inner first' => [2, 1, TimedOut::class, 2.0],
]);

it('keeps a shield to its own deadline inside a scope whose deadline passes first', function (): void {
    $log = [];
    [$seconds, $clock] = Virtual::run(static function () use (&$log): float {
        try {
            Scope::open(static function () use (&$log): void {
                try {
                    Scope::shield(static fn() => Task::sleep(10), timeout: 3);
                } catch (TimedOut $timedOut) {
                    $log[] = $timedOut->seconds;
                }

                Task::sleep(10);
            }, timeout: 1);
        } catch (TimedOut $timedOut) {
            return $timedOut->seconds;
        }

        return -1.0;
    });

    expect($log)->toBe([3.0])->and($seconds)->toBe(1.0)->and(Virtual::elapsed($clock))->toBe(3.0);
});

it('puts a scope deadline on the timer heap only once its body waits', function (): void {
    $runtime = new Runtime(new FakeClock('2026-01-01 00:00:00'));
    $timers = static function () use ($runtime): int {
        $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);

        return new ReflectionProperty(Loop::class, 'timers')->getValue($loop)?->count() ?? 0;
    };
    $counts = $runtime->run(static function () use ($timers): array {
        $counts = [];
        Scope::open(static function () use ($timers, &$counts): void {
            Scope::open(static function () use ($timers, &$counts): void {
                $counts[] = $timers();
                Task::pass();
                $counts[] = $timers();
            }, timeout: 30);
            $counts[] = $timers();
        }, timeout: 60);
        $counts[] = $timers();

        return $counts;
    });

    expect($counts)->toBe([0, 2, 1, 0]);
});

it('lets go of the siblings and the pending failure of a task it tears down, so a kept Task holds neither', function (Closure $tearDown, string $thrown): void {
    $clock = new ProbeClock();
    $seen = new ArrayObject();

    expect(static fn() => new Runtime($clock)->run(static function () use ($clock, $tearDown, $seen): void {
        Scope::open(static function (Scope $scope) use ($clock, $tearDown, $seen): void {
            $held = new stdClass();
            $seen['held'] = WeakReference::create($held);
            $scope->spawn(static function () use ($held): void {
                Task::sleep(5);
                $held->reached = true;
            });
            $kept = $scope->spawn(static function (): void {
                Task::sleep(5);
            });
            $scope->spawn(static function () use ($held): void {
                Task::sleep(5);
                $held->reached = true;
            });
            unset($held);
            Task::pass();
            $kept->cancel();
            $strand = new ReflectionProperty(Task::class, 'strand')->getValue($kept);
            $seen['kept'] = $kept;
            $seen['links'] = [$strand->previousSibling instanceof Strand, $strand->nextSibling instanceof Strand];
            $seen['failure'] = WeakReference::create($strand->failure ?? new stdClass());
            $tearDown($clock);
        });
    }))->toThrow($thrown);

    $strand = new ReflectionProperty(Task::class, 'strand')->getValue($seen['kept']);
    gc_collect_cycles();

    expect($seen['links'])->toBe([true, true])
        ->and([$strand->previousSibling === null, $strand->nextSibling === null, $strand->failure === null])->toBe([true, true, true])
        ->and($seen['held']->get())->toBeNull()
        ->and($seen['failure']->get())->toBeNull()
        ->and($seen['kept']->done)->toBeTrue();
})->with([
    'after a foreign suspension' => [static function (): void {
        Fiber::suspend();
    }, ForeignSuspension::class],
    'when its run is discarded' => [static function (ProbeClock $clock): void {
        $clock->probe = static function () use ($clock): void {
            if (Loop::strand() === null) {
                $clock->probe = null;

                throw new DomainException('The clock failed.');
            }
        };
        Task::sleep(1);
    }, DomainException::class],
]);
