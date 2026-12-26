<?php

declare(strict_types=1);

use PsrComponents\Async\Channel;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ChannelClosed;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Nobody;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

it('makes an unbuffered send wait for its receiver', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $channel = new Channel();
        $scope->spawn(static function () use ($channel, &$log): void {
            $channel->send('a');
            $log[] = 'sent';
        });
        Task::pass();
        $log[] = 'receiving';
        $log[] = $channel->receive();
    });

    expect($log)->toBe(['receiving', 'a', 'sent']);
});

it('buffers up to its capacity, in order', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $channel = new Channel(2);
        $scope->spawn(static function () use ($channel, &$log): void {
            foreach ([1, 2, 3] as $n) {
                $channel->send($n);
                $log[] = "sent {$n}";
            }
            $channel->close();
        });
        Task::pass();
        $log[] = 'draining';
        foreach ($channel as $key => $value) {
            $log[] = "{$key} => {$value}";
        }
    });

    expect($log)->toBe(['sent 1', 'sent 2', 'draining', '0 => 1', '1 => 2', '2 => 3', 'sent 3']);
});

it('fails sends and receives that meet a closed channel', function (): void {
    $seen = [];
    Scope::open(static function (Scope $scope) use (&$seen): void {
        $empty = new Channel();
        $full = new Channel(1);
        $full->send('kept');
        $scope->spawn(static function () use ($empty, &$seen): void {
            try {
                $empty->receive();
            } catch (ChannelClosed $closed) {
                $seen[] = ['parked receive', $closed->sending];
            }
        });
        $scope->spawn(static function () use ($full, &$seen): void {
            try {
                $full->send('lost');
            } catch (ChannelClosed $closed) {
                $seen[] = ['parked send', $closed->sending];
            }
        });
        Task::pass();
        $empty->close();
        $full->close();
        $full->close();
        Task::pass();
        $seen[] = ['buffered', $full->receive()];
        try {
            $full->receive();
        } catch (ChannelClosed $closed) {
            $seen[] = ['receive', $closed->sending];
        }
        try {
            $full->send('x');
        } catch (ChannelClosed $closed) {
            $seen[] = ['send', $closed->sending];
        }
    });

    expect($seen)->toBe([['parked receive', false], ['parked send', true], ['buffered', 'kept'], ['receive', false], ['send', true]]);
});

it('selects one value by position or name and leaves the others where they were', function (): void {
    $jobs = new Channel(1);
    $quit = new Channel(1);
    $jobs->send('job');
    $quit->send('stop');

    expect(Channel::select($jobs, $quit))->toBe([0, 'job'])
        ->and(Channel::select(jobs: $jobs, quit: $quit))->toBe(['quit', 'stop']);
});

it('sends and receives outside a runtime', function (): void {
    $channel = new Channel(1);
    $channel->send('outside');

    expect($channel->receive())->toBe('outside');
});

it('selects the first ready channel in argument order', function (): void {
    $a = new Channel(1);
    $b = new Channel(1);
    $a->send('a');
    $b->send('b');

    expect(Channel::select($a, $b))->toBe([0, 'a'])->and($b->receive())->toBe('b');
});

it('waits on every channel when none is ready, and leaves none of its waiters behind', function (): void {
    [$result, $clock] = Virtual::run(static fn(FakeClock $clock): array => Scope::open(static function (Scope $scope) use ($clock): array {
        $a = new Channel();
        $b = new Channel();
        $scope->spawn(static function () use ($b): void {
            Task::sleep(1);
            $b->send('late');
        });
        $selected = Channel::select($a, $b);
        $at = Virtual::elapsed($clock);
        $sender = $scope->spawn(static fn() => $a->send('later'));
        Task::sleep(1);

        return [$selected, $at, $sender->done, $a->receive()];
    }));

    expect($result)->toBe([[1, 'late'], 1.0, false, 'later'])->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('wakes a waiting select with the first value only, so no other channel loses one', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $a = new Channel();
        $b = new Channel();
        $c = new Channel();
        $selector = $scope->spawn(static fn(): array => Channel::select($a, $b, $c));
        Task::pass();
        $scope->spawn(static fn() => $a->send('a'));
        $scope->spawn(static fn() => $b->send('b'));
        $scope->spawn($c->close(...));
        Task::pass();
        $log[] = $selector->await();
        $log[] = $b->receive();
        $log[] = Nobody::waitsOn($a, $b, $c);
    });

    expect($log)->toBe([[0, 'a'], 'b', true]);
});

it('skips a closed and empty channel', function (): void {
    $a = new Channel();
    $b = new Channel(1);
    $a->close();
    $b->send('b');

    expect(Channel::select($a, $b))->toBe([1, 'b']);
});

it('throws ChannelClosed when every channel is closed and empty', function (): void {
    $seen = [];
    Scope::open(static function (Scope $scope) use (&$seen): void {
        $a = new Channel();
        $b = new Channel();
        $a->close();
        $b->close();
        try {
            Channel::select($a, $b);
        } catch (ChannelClosed $closed) {
            $seen[] = $closed->sending;
        }

        $c = new Channel();
        $scope->spawn(static function () use ($a, $c, &$seen): void {
            try {
                Channel::select($a, $c);
            } catch (ChannelClosed $closed) {
                $seen[] = $closed->sending;
            }
        });
        Task::pass();
        $c->close();
    });

    expect($seen)->toBe([false, false]);
});

it('keeps waiting on the others when a channel closes during the wait', function (): void {
    [$result, $clock] = Virtual::scope(static function (Scope $scope): array {
        $a = new Channel();
        $b = new Channel();
        $scope->spawn(static function () use ($a): void {
            Task::sleep(1);
            $a->close();
        });
        $scope->spawn(static function () use ($b): void {
            Task::sleep(2);
            $b->send('b');
        });

        return Channel::select($a, $b);
    });

    expect($result)->toBe([1, 'b'])->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('allows the same channel twice', function (): void {
    $a = new Channel(1);
    $a->send('ready');
    $log = [Channel::select($a, $a)];
    Scope::open(static function (Scope $scope) use ($a, &$log): void {
        $selector = $scope->spawn(static fn(): array => Channel::select($a, $a));
        Task::pass();
        $a->send('waited');
        $log[] = $selector->await();
        $log[] = Nobody::waitsOn($a);
    });

    expect($log)->toBe([[0, 'ready'], [0, 'waited'], true]);
});

it('rejects a select of no channels', function (): void {
    try {
        Channel::select();
    } catch (InvalidOption $invalid) {
        expect($invalid->option)->toBe('from');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
});

it('leaves no waiter behind when a waiting select is cancelled', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $a = new Channel();
        $b = new Channel();
        $selector = $scope->spawn(static fn(): array => Channel::select($a, $b));
        Task::pass();
        $selector->cancel();
        Task::pass();
        $log[] = Nobody::waitsOn($a, $b);
        $sender = $scope->spawn(static fn() => $a->send('a'));
        Task::pass();
        Task::pass();
        $log[] = $sender->done;
        $log[] = $a->receive();
    });

    expect($log)->toBe([true, false, 'a']);
});

it('delivers nothing from a sender cancelled while it waited', function (): void {
    $seen = null;
    Scope::open(static function (Scope $scope) use (&$seen): void {
        $channel = new Channel();
        $sender = $scope->spawn(static fn() => $channel->send('never'));
        Task::pass();
        $sender->cancel();
        Task::pass();
        $channel->close();
        try {
            $seen = $channel->receive();
        } catch (ChannelClosed $closed) {
            $seen = $closed->sending;
        }
    });

    expect($seen)->toBeFalse();
});

it('lets go of the value of a send that was cancelled', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $channel = new Channel();
        $weak = null;
        $sender = $scope->spawn(static function () use ($channel, &$weak): void {
            $value = new stdClass();
            $weak = WeakReference::create($value);
            $channel->send($value);
        });
        Task::pass();
        $sender->cancel();
        Task::pass();
        $log[] = $sender->done;
        $log[] = $weak?->get();
    });

    expect($log)->toBe([true, null]);
});

it('gives a value that reached a receiver to it, even when it is cancelled before it runs', function (): void {
    $received = Scope::open(static function (Scope $scope): array {
        $channel = new Channel();
        $receiver = $scope->spawn(static fn(): mixed => $channel->receive());
        $selector = $scope->spawn(static fn(): array => Channel::select($channel));
        Task::pass();
        $channel->send('received');
        $channel->send('selected');
        $receiver->cancel();
        $selector->cancel();

        return [$receiver->await(), $selector->await(), Nobody::waitsOn($channel)];
    });

    expect($received)->toBe(['received', [0, 'selected'], true]);
});

it('keeps the value for the next receiver when the first is cancelled while it waits', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $channel = new Channel();
        $first = $scope->spawn(static fn(): mixed => $channel->receive());
        $second = $scope->spawn(static fn(): mixed => $channel->receive());
        Task::pass();
        $first->cancel();
        $channel->send('kept');
        $log[] = $second->await();
        try {
            $first->await();
        } catch (Cancelled) {
            $log[] = 'first cancelled';
        }
    });

    expect($log)->toBe(['kept', 'first cancelled']);
});

it('leaves no waiter of a torn-down run in a channel that outlives it', function (Closure $teardown, string $expected): void {
    $empty = new Channel();
    $full = new Channel(1);
    $clock = new ProbeClock();
    $runtime = new Runtime($clock);
    $armed = false;
    $caught = null;
    $clock->probe = static function () use (&$armed): void {
        if ($armed && Loop::strand() === null) {
            $armed = false;

            throw new DomainException('clock failed');
        }
    };

    try {
        $runtime->run(static function () use ($empty, $full, $teardown, &$armed): void {
            Scope::open(static function (Scope $scope) use ($empty, $full, $teardown, &$armed): void {
                $full->send('first');
                $scope->spawn(static fn(): mixed => $empty->receive());
                $scope->spawn(static fn(): array => Channel::select($empty, $empty));
                $scope->spawn(static fn() => $full->send('lost'));
                Task::pass();
                $armed = true;
                $teardown();
            });
        });
    } catch (DomainException|ForeignSuspension $error) {
        $caught = $error::class;
    }

    $armed = false;
    $torn = Nobody::waitsOn($empty) && Nobody::waitsOn($full);
    $log = $runtime->run(static fn(): array => Scope::open(static function (Scope $scope) use ($empty, $full): array {
        $receiver = $scope->spawn(static fn(): mixed => $empty->receive());
        $selector = $scope->spawn(static fn(): array => Channel::select($empty, $empty));
        Task::pass();
        $empty->send('one');
        $empty->send('two');
        $scope->spawn(static fn() => $full->send('second'));

        return [$receiver->await(), $selector->await(), $full->receive(), $full->receive()];
    }));

    expect($caught)->toBe($expected)->and($torn)->toBeTrue()->and($log)->toBe(['one', [0, 'two'], 'first', 'second']);
})->with([
    'by a foreign suspension' => [static fn() => Fiber::suspend(), ForeignSuspension::class],
    'by a failed drive' => [static fn() => Task::sleep(5), DomainException::class],
]);

it('rejects a negative capacity', function (): void {
    try {
        new Channel(-1);
    } catch (InvalidOption $invalid) {
        expect($invalid->option)->toBe('capacity');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
});

it('makes a task that never has to wait give way', function (Closure $operation): void {
    $log = [];
    Scope::open(static function (Scope $scope) use ($operation, &$log): void {
        $empty = new Channel(1_000);
        $full = new Channel(1_000);
        for ($i = 0; $i < 1_000; ++$i) {
            $full->send($i);
        }
        $scope->spawn(static function () use ($operation, $empty, $full, &$log): void {
            for ($i = 0; $i < 1_000; ++$i) {
                $operation($empty, $full, $i);
            }
            $log[] = 'busy task finished';
        });
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'other task ran';
        });
    });

    expect($log)->toBe(['other task ran', 'busy task finished']);
})->with([
    'receiving' => [static fn(Channel $empty, Channel $full): mixed => $full->receive()],
    'sending' => [static fn(Channel $empty, Channel $full, int $i) => $empty->send($i)],
    'selecting' => [static fn(Channel $empty, Channel $full): array => Channel::select($empty, $full)],
]);

it('loses no value when a cancellation reaches a task as its budget passes', function (Closure $take): void {
    $full = new Channel(Loop::BUDGET * 2);
    $taken = [];
    Scope::open(static function (Scope $scope) use ($full, $take, &$taken): void {
        for ($i = 0; $i < Loop::BUDGET * 2; ++$i) {
            $full->send($i);
        }
        $busy = $scope->spawn(static function () use ($full, $take, &$taken): void {
            for (;;) {
                $taken[] = $take($full);
            }
        });
        $scope->spawn(static function () use ($busy): void {
            $busy->cancel();
        });
    });

    expect($taken)->toBe(range(0, Loop::BUDGET - 2))->and($full->receive())->toBe(Loop::BUDGET - 1);
})->with([
    'receiving' => [static fn(Channel $channel): mixed => $channel->receive()],
    'selecting' => [static fn(Channel $channel): mixed => Channel::select($channel)[1]],
]);

it('buffers nothing from a send that a cancellation reaches as its budget passes', function (): void {
    $channel = new Channel(Loop::BUDGET * 2);
    Scope::open(static function (Scope $scope) use ($channel): void {
        $busy = $scope->spawn(static function () use ($channel): void {
            for ($i = 0; ; ++$i) {
                $channel->send($i);
            }
        });
        $scope->spawn(static function () use ($busy): void {
            $busy->cancel();
        });
    });
    $channel->close();

    expect(iterator_to_array($channel))->toBe(range(0, Loop::BUDGET - 2));
});
