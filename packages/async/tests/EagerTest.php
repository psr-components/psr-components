<?php

declare(strict_types=1);

use PsrComponents\Async\Channel;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\ScopeClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Virtual;

/** @return array<string, array{Closure(): array{Closure(Scope): mixed, Closure(): void}}> */
function firstWaits(): array
{
    return [
        'a sleep' => [static fn(): array => [static function (): void {
            Task::sleep(0.001);
        }, static function (): void {}]],
        'a pass' => [static fn(): array => [static function (): void {
            Task::pass();
        }, static function (): void {}]],
        'an Io wait' => [static function (): array {
            [$reader, $writer] = Pairs::sockets();

            return [static function () use ($reader): void {
                Io::readable($reader);
            }, static function () use ($writer): void {
                fwrite($writer, 'x');
            }];
        }],
        'a Condition wait' => [static function (): array {
            $condition = new Condition();

            return [static function () use ($condition): void {
                $condition->wait();
            }, static function () use ($condition): void {
                $condition->wake();
            }];
        }],
        'a Channel wait' => [static function (): array {
            $channel = new Channel();

            return [static function () use ($channel): void {
                $channel->receive();
            }, static function () use ($channel): void {
                $channel->send(1);
            }];
        }],
        'an await' => [static fn(): array => [static function (Scope $scope): void {
            $scope->spawn(static fn(): int => 1)->await();
        }, static function (): void {}]],
        'a scope joining its tasks' => [static fn(): array => [static function (): void {
            Scope::open(static function (Scope $inner): void {
                $inner->spawn(static fn(): int => 1);
            });
        }, static function (): void {}]],
    ];
}

it('runs an eager task up to its first wait before spawn() returns', function (Closure $make): void {
    [$wait, $release] = $make();
    $log = [];
    Scope::open(static function (Scope $scope) use ($wait, $release, &$log): void {
        $scope->spawn(static function () use ($scope, $wait, &$log): void {
            $log[] = 'child ran';
            $wait($scope);
            $log[] = 'child resumed';
        }, eager: true);
        $log[] = 'spawn returned';
        $release();
    });

    expect($log)->toBe(['child ran', 'spawn returned', 'child resumed']);
})->with(firstWaits());

it('starts a task once its spawner waits when it is not eager', function (Closure $make): void {
    [$wait, $release] = $make();
    $log = [];
    Scope::open(static function (Scope $scope) use ($wait, $release, &$log): void {
        $scope->spawn(static function () use ($scope, $wait, &$log): void {
            $log[] = 'child ran';
            $wait($scope);
            $log[] = 'child resumed';
        });
        $log[] = 'spawn returned';
        Task::pass();
        $release();
    });

    expect($log)->toBe(['spawn returned', 'child ran', 'child resumed']);
})->with(firstWaits());

it('returns a finished task from an eager spawn() of work that never waits, and await() gives its value at once', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'sibling ran';
        });
        $task = $scope->spawn(static fn(): int => 42, eager: true);
        $log[] = $task->done;
        $log[] = $task->await();
        $log[] = 'spawner went on';
    });

    expect($log)->toBe([true, 42, 'spawner went on', 'sibling ran']);
});

it('fails the scope of an eager task that throws before it waits, without throwing from spawn()', function (): void {
    $log = [];
    $caught = null;

    try {
        Scope::open(static function (Scope $scope) use (&$log): void {
            $scope->spawn(static function () use (&$log): void {
                $log[] = 'sibling ran';
            });
            $task = $scope->spawn(static fn(): never => throw new DomainException('broke at once'), eager: true);
            $log[] = $task->done ? 'spawn returned a finished task' : 'spawn returned a running task';

            try {
                Task::pass();
            } catch (Cancelled) {
                $log[] = 'spawner cancelled at its next wait';
            }
        });
    } catch (DomainException $caught) {
    }

    expect($caught?->getMessage())->toBe('broke at once')
        ->and($log)->toBe(['spawn returned a finished task', 'spawner cancelled at its next wait']);
});

/** @return array{alive: int, unstarted: int} */
function fiberCounts(): array
{
    return [
        'alive' => (int) new ReflectionProperty(Loop::class, 'alive')->getValue(),
        'unstarted' => (int) new ReflectionProperty(Loop::class, 'unstarted')->getValue(),
    ];
}

it('throws ScopeClosed from an eager spawn() on a scope that has returned, starts nothing and leaves the counts as they were', function (): void {
    $ran = new ArrayObject();
    $leaked = Scope::open(static fn(Scope $scope): Scope => $scope);

    [$before, $thrown, $after] = Scope::open(static function () use ($leaked, $ran): array {
        $before = fiberCounts();
        $thrown = null;

        try {
            $leaked->spawn(static function () use ($ran): void {
                $ran['ran'] = true;
            }, eager: true);
        } catch (ScopeClosed $thrown) {
        }

        return [$before, $thrown, fiberCounts()];
    });

    expect($thrown)->toBeInstanceOf(ScopeClosed::class)
        ->and($after)->toBe($before)
        ->and($before['unstarted'])->toBe(0)
        ->and($ran->getArrayCopy())->toBe([]);
});

it('ends an eager task on a scope whose timeout has passed cancelled, without running its work, and the scope throws TimedOut', function (): void {
    $log = new ArrayObject();
    $caught = null;
    [, $clock] = Virtual::run(static function () use ($log, &$caught): void {
        try {
            Scope::open(static function (Scope $scope) use ($log): void {
                try {
                    Task::sleep(5);
                } catch (Cancelled) {
                    $log[] = 'deadline passed';
                }

                $child = $scope->spawn(static function () use ($log): void {
                    $log[] = 'child ran';
                }, eager: true);
                $log[] = $child->done ? 'done at once' : 'not done yet';

                try {
                    $child->await();
                } catch (Cancelled) {
                    $log[] = 'child ended cancelled';
                }
            }, timeout: 1);
        } catch (TimedOut $caught) {
        }
    });

    expect($log->getArrayCopy())->toBe(['deadline passed', 'done at once', 'child ended cancelled'])
        ->and($caught)->toBeInstanceOf(TimedOut::class)
        ->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('ends an eager task on a cancelled scope cancelled, without running its work, before spawn() returns', function (): void {
    $log = [];
    Virtual::scope(static function (Scope $outer) use (&$log): void {
        $task = $outer->spawn(static function () use (&$log): void {
            Scope::open(static function (Scope $scope) use (&$log): void {
                try {
                    Task::sleep(10);
                } catch (Cancelled) {
                    $log[] = 'owner cancelled';
                }

                $child = $scope->spawn(static function () use (&$log): void {
                    $log[] = 'child ran';
                }, eager: true);
                $log[] = $child->done ? 'done at once' : 'not done yet';

                try {
                    $child->await();
                } catch (Cancelled) {
                    $log[] = 'child ended cancelled';
                }
            });
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['owner cancelled', 'done at once', 'child ended cancelled']);
});

it('starts a task lazily when a task of a nested runtime spawns it eagerly on a scope of the outer one', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        new Runtime()->run(static function () use ($scope, &$log): void {
            $scope->spawn(static function () use (&$log): void {
                $log[] = 'child ran';
            }, eager: true);
            $log[] = 'spawn returned';
        });
        $log[] = 'nested run returned';
    });

    expect($log)->toBe(['spawn returned', 'nested run returned', 'child ran']);
});

it('starts a task lazily when a Fiber the runtime does not own spawns it eagerly', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $fiber = new Fiber(static function () use ($scope, &$log): void {
            $scope->spawn(static function () use (&$log): void {
                $log[] = 'child ran';
            }, eager: true);
            $log[] = 'spawn returned';
        });
        $fiber->start();
        $log[] = 'Fiber returned';
    });

    expect($log)->toBe(['spawn returned', 'Fiber returned', 'child ran']);
});

it('makes an eager task the current task during its first leg, and the spawner again once spawn() returns', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $spawner = Fiber::getCurrent();
        $scope->spawn(static function () use ($spawner, &$log): void {
            $log[] = ['child running', Runtime::running(), Fiber::getCurrent() !== $spawner];
            Task::pass();
            $log[] = 'child resumed';
        }, eager: true);
        $log[] = ['spawner running', Runtime::running(), Fiber::getCurrent() === $spawner];
    });

    expect($log)->toBe([['child running', true, true], ['spawner running', true, true], 'child resumed']);
});

it('keeps an eager task that passes in its first leg behind the tasks already ready', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'a1';
            Task::pass();
            $log[] = 'a2';
        });
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'b1';
            Task::pass();
            $log[] = 'b2';
        }, eager: true);
        $log[] = 'spawner';
    });

    expect($log)->toBe(['b1', 'spawner', 'a1', 'b2', 'a2']);
});

it('times out a scope around the spawner at its deadline while an eager task sleeps', function (): void {
    $log = [];
    $caught = null;
    [, $clock] = Virtual::run(static function () use (&$log, &$caught): void {
        try {
            Scope::open(static function (Scope $scope) use (&$log): void {
                $scope->spawn(static function () use (&$log): void {
                    $log[] = 'child sleeps';
                    Task::sleep(5);
                }, eager: true);
                $log[] = 'spawn returned';
            }, timeout: 1);
        } catch (TimedOut $caught) {
        }
    });

    expect($log)->toBe(['child sleeps', 'spawn returned'])
        ->and($caught)->toBeInstanceOf(TimedOut::class)
        ->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('times out a scope an eager task opens in its first leg at its deadline', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use (&$log): void {
            try {
                Scope::open(static function () use (&$log): void {
                    $log[] = 'child sleeps';
                    Task::sleep(5);
                }, timeout: 1);
            } catch (TimedOut) {
                $log[] = 'timed out';
            }
        }, eager: true);
        $log[] = 'spawn returned';
    });

    expect($log)->toBe(['child sleeps', 'spawn returned', 'timed out'])->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('runs an eager task started inside a shield of a cancelled spawner to its end', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $outer) use (&$log): void {
        $task = $outer->spawn(static function () use (&$log): void {
            try {
                Task::sleep(10);
            } catch (Cancelled) {
                Scope::shield(static function (Scope $shield) use (&$log): void {
                    $shield->spawn(static function () use (&$log): void {
                        $log[] = 'clean-up started';
                        Task::sleep(2);
                        $log[] = 'clean-up finished';
                    }, eager: true);
                    $log[] = 'spawn returned';
                }, timeout: 5);
            }
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['clean-up started', 'spawn returned', 'clean-up finished'])->and(Virtual::elapsed($clock))->toBe(3.0);
});

it('keeps a shield an eager task enters in its first leg to its body when the task is cancelled', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $task = $scope->spawn(static function () use (&$log): void {
            Scope::shield(static function () use (&$log): void {
                Task::sleep(2);
                $log[] = 'shield finished';
            }, timeout: 5);

            try {
                Task::pass();
            } catch (Cancelled) {
                $log[] = 'cancelled after the shield';
            }
        }, eager: true);
        $task->cancel();
    });

    expect($log)->toBe(['shield finished', 'cancelled after the shield'])->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('cancels the tasks of the scope, not the spawner, when an eager task cancels the scope in its first leg', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use ($scope, &$log): void {
            $scope->cancel();

            try {
                Task::pass();
            } catch (Cancelled) {
                $log[] = 'child cancelled at its next wait';
            }
        }, eager: true);
        $log[] = 'spawn returned';
        Task::pass();
        $log[] = 'spawner passed';
    });

    expect($log)->toBe(['child cancelled at its next wait', 'spawn returned', 'spawner passed']);
});

it('delivers Cancelled to the spawner at its next wait when an eager task cancels the spawner in its first leg', function (): void {
    $log = [];
    Scope::open(static function (Scope $outer) use (&$log): void {
        $box = new ArrayObject();
        $box['spawner'] = $outer->spawn(static function () use ($box, &$log): void {
            Task::pass();
            Scope::open(static function (Scope $scope) use ($box, &$log): void {
                $scope->spawn(static function () use ($box, &$log): void {
                    $box['spawner']->cancel();
                    $log[] = 'child cancelled the spawner';
                }, eager: true);
                $log[] = 'spawn returned';

                try {
                    Task::pass();
                    $log[] = 'spawner passed';
                } catch (Cancelled) {
                    $log[] = 'spawner cancelled at its next wait';
                }
            });
        });
    });

    expect($log)->toBe(['child cancelled the spawner', 'spawn returned', 'spawner cancelled at its next wait']);
});

it('gives an eager task a budget of its own in its first leg, and the spawner back the budget it had', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $channel = new Channel(1_000);
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'sibling';
        });

        for ($i = 0; $i < 100; ++$i) {
            $channel->send($i);
        }

        $scope->spawn(static function () use ($channel, &$log): void {
            for ($i = 0; $i < 50; ++$i) {
                $channel->send($i);
            }

            $log[] = 'child sent';
        }, eager: true);

        for ($i = 0; $i < 30; ++$i) {
            $channel->send($i);
        }

        $log[] = 'spawner sent';
    });

    expect($log)->toBe(['child sent', 'sibling', 'spawner sent']);
});

it('sleeps on virtual time in the first leg of an eager task', function (): void {
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'child sleeps';
            Task::sleep(2);
            $log[] = 'child woke';
        }, eager: true);
        $log[] = 'spawn returned';
    });

    expect($log)->toBe(['child sleeps', 'spawn returned', 'child woke'])
        ->and(Virtual::elapsed($clock))->toBe(2.0)
        ->and($clock->slept())->toBe([2.0]);
});

it('fails an eager task that suspends its Fiber itself in its first leg with ForeignSuspension, unwound before spawn() returns', function (): void {
    $log = [];
    $line = 0;
    $task = null;
    $caught = null;

    try {
        Scope::open(static function (Scope $scope) use (&$log, &$line, &$task): void {
            $line = __LINE__ + 1;
            $task = $scope->spawn(static function () use (&$log): void {
                try {
                    Fiber::suspend();
                } finally {
                    $log[] = 'child unwound';
                }
            }, eager: true);
            $log[] = $task->done ? 'spawn returned a finished task' : 'spawn returned a running task';
        });
    } catch (ForeignSuspension $caught) {
    }

    $awaited = null;

    try {
        $task?->await();
    } catch (ForeignSuspension $awaited) {
    }

    expect($log)->toBe(['child unwound', 'spawn returned a finished task'])
        ->and($caught?->taskFile)->toBe(__FILE__)
        ->and($caught?->taskLine)->toBe($line)
        ->and($awaited)->toBe($caught);
});

it('nests one more start for each eager spawn inside the first leg of an eager task', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use ($scope, &$log): void {
            $log[] = 'child starts';
            $scope->spawn(static function () use (&$log): void {
                $log[] = 'grandchild starts';
                Task::pass();
                $log[] = 'grandchild resumed';
            }, eager: true);
            $log[] = 'child spawned';
            Task::pass();
            $log[] = 'child resumed';
        }, eager: true);
        $log[] = 'spawner spawned';
    });

    expect($log)->toBe(['child starts', 'grandchild starts', 'child spawned', 'spawner spawned', 'grandchild resumed', 'child resumed']);
});

it('resumes eager tasks from the loop, at the depth of tasks started lazily', function (): void {
    $depths = [];
    Scope::open(static function (Scope $scope) use (&$depths): void {
        for ($i = 0; $i < 400; ++$i) {
            $scope->spawn(static function () use (&$depths, $i): void {
                Task::pass();
                $depths[] = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
            }, eager: $i % 2 === 0);
        }
    });

    expect(count($depths))->toBe(400)->and(array_unique($depths))->toHaveCount(1);
});

it('starts the tasks of Scope::all() and Scope::race() once the caller waits, after it has pulled on', function (): void {
    $log = new ArrayObject();
    $work = static function (string $name) use ($log): Generator {
        yield static function () use ($log, $name): void {
            $log[] = $name . ' ran';
        };

        $log[] = $name . ' pulled on';
    };
    Scope::all($work('all'));
    Scope::race($work('race'));

    expect($log->getArrayCopy())->toBe(['all pulled on', 'all ran', 'race pulled on', 'race ran']);
});
