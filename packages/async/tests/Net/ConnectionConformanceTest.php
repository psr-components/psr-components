<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Carriers;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Watched;

afterEach(function (): void {
    gc_collect_cycles();
});

it('ends a read that was waiting when another task closes the connection', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, &$seen): void {
            $reader = $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->read();
                } catch (SocketClosed $closed) {
                    $seen[] = $closed::class;
                }
            });
            Task::pass();
            $a->close();
            $a->close();
            $reader->await();
            $seen[] = Watched::count();
        });
        expect(static fn() => $a->read(timeout: 0))->toThrow(SocketClosed::class)
            ->and(static fn() => $a->write('x'))->toThrow(SocketClosed::class)
            ->and($b->read())->toBe('');
    });

    expect($seen)->toBe([SocketClosed::class, 0]);
})->with(Carriers::all());

it('ends a read parked in an outer runtime when a nested runtime closes the connection', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->read();
                } catch (SocketClosed) {
                    $seen[] = 'reader';
                }
            });
            Task::pass();
            new Runtime()->run(static function () use ($a, &$seen): void {
                $a->close();
                $seen[] = 'closed';
            });
        });
    });

    expect($seen)->toBe(['closed', 'reader']);
})->with(Carriers::all());

it('ends a read woken by its bytes when the connection closes before it runs', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $seen[] = $a->read();
                } catch (SocketClosed) {
                    $seen[] = 'closed';
                }
            });
            Task::pass();
            $scope->spawn(static function () use ($a): void {
                $a->close();
            });
            $b->write('x');
            Task::pass();
        });
    });

    expect($seen)->toBe(['closed']);
})->with(Carriers::all());

it('ends every operation waiting its turn when the connection closes', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, &$seen): void {
            foreach (['reader', 'queued reader'] as $name) {
                $scope->spawn(static function () use ($a, $name, &$seen): void {
                    try {
                        $a->read();
                    } catch (SocketClosed) {
                        $seen[] = $name;
                    }
                });
            }

            foreach (['writer', 'queued writer'] as $name) {
                $scope->spawn(static function () use ($a, $name, &$seen): void {
                    try {
                        $a->write(str_repeat('w', 8 * 1_048_576));
                    } catch (SocketClosed) {
                        $seen[] = $name;
                    }
                });
            }

            Task::pass();
            $a->close();
            $seen[] = Watched::count();
        });
    });
    $count = array_shift($seen);
    sort($seen);

    expect($count)->toBe(0)->and($seen)->toBe(['queued reader', 'queued writer', 'reader', 'writer']);
})->with(Carriers::all());

it('ends a read handed its turn when the reader before it closes the connection', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen[] = $a->read();
                $a->close();
            });
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $seen[] = $a->read();
                } catch (SocketClosed) {
                    $seen[] = 'closed';
                }
            });
            Task::pass();
            $b->write('x');
        });
    });

    expect($seen)->toBe(['x', 'closed']);
})->with(Carriers::all());

it('closes when it is collected', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        unset($a);

        expect($b->read())->toBe('');
    });
})->with(Carriers::all());

it('makes a second reader wait its turn in the order of arrival', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            for ($rank = 1; $rank <= 3; ++$rank) {
                $scope->spawn(static function () use ($a, $rank, &$seen): void {
                    $seen[$rank] = $a->read(1);
                });
            }

            Task::pass();
            $b->write('1');
            $b->write('2');
            $b->write('3');
        });
    });
    ksort($seen);

    expect($seen)->toBe([1 => '1', 2 => '2', 3 => '3']);
})->with(Carriers::all());

it('never interleaves two tasks\' writes', function (Closure $run, Closure $pair): void {
    $read = '';
    $run(static function () use ($pair, &$read): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$read): void {
            foreach (['a', 'b'] as $byte) {
                $scope->spawn(static function () use ($a, $byte): void {
                    $a->write(str_repeat($byte, 2 * 1_048_576));
                });
            }

            while (strlen($read) < 4 * 1_048_576) {
                $read .= $b->read();
            }
        });
    });

    $first = $read[0];

    expect(strlen($read))->toBe(4 * 1_048_576)
        ->and(strspn($read, $first))->toBe(2 * 1_048_576)
        ->and(strspn($read, $first === 'a' ? 'b' : 'a', 2 * 1_048_576))->toBe(2 * 1_048_576);
})->with(Carriers::all());

it('lets one task read while another writes', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen[] = $a->read();
            });
            Task::pass();
            $scope->spawn(static function () use ($a): void {
                $a->write('ping');
            });
            $seen[] = $b->read();
            $b->write('pong');
        });
    });

    expect($seen)->toBe(['ping', 'pong']);
})->with(Carriers::all());

it('serves the next reader in line when a queued reader\'s timeout passes', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen[] = $a->read(1);
            });
            $timed = $scope->spawn(static fn(): ?string => $a->read(1, timeout: 0.02));
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen[] = $a->read(1);
            });
            $seen[] = $timed->await();
            $b->write('12');
        });
    });

    expect($seen)->toBe([null, '1', '2']);
})->with(Carriers::all());

it('gives the turn past a reader that was cancelled while it waited for it', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen['first'] = $a->read(1);
            });
            $queued = $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $seen['queued'] = $a->read(1);
                } catch (Cancelled) {
                    $seen['queued'] = 'cancelled';
                }
            });
            Task::pass();
            $scope->spawn(static function () use ($queued): void {
                $queued->cancel();
            });
            $b->write('xy');
        });
        $seen['next'] = $a->read();
    });
    ksort($seen);

    expect($seen)->toBe(['first' => 'x', 'next' => 'y', 'queued' => 'cancelled']);
})->with(Carriers::all());

it('reads what has arrived, at most the limit', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $b->write('abcdef');

        expect($a->read(4))->toBe('abcd')->and($a->read())->toBe('ef');
    });
})->with(Carriers::all());

it('takes what a short read left behind without waiting, after a read that had to wait', function (Closure $run, Closure $pair): void {
    $seen = $run(static function () use ($pair): array {
        [$a, $b] = $pair();

        return Scope::open(static function (Scope $scope) use ($a, $b): array {
            $first = $scope->spawn(static fn(): ?string => $a->read(4_096));
            Task::pass();
            $b->write(str_repeat('a', 100));
            $seen = [$first->await()];
            $b->write(str_repeat('b', 100));
            $seen[] = $a->read(10);
            $seen[] = $a->read(4_096, timeout: 1);

            return $seen;
        });
    });

    expect($seen)->toBe([str_repeat('a', 100), str_repeat('b', 10), str_repeat('b', 90)]);
})->with(Carriers::all());

it('returns null when the timeout passes, and the bytes that come later to the next read', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $began = hrtime(true);
        $read = $a->read(timeout: 0.02);
        $elapsed = hrtime(true) - $began;
        $b->write('late');

        expect($read)->toBeNull()
            ->and($elapsed)->toBeGreaterThanOrEqual(20_000_000)->toBeLessThan(1_000_000_000)
            ->and($a->read())->toBe('late');
    });
})->with(Carriers::all());

it('throws TimedOut naming the write when the peer does not read', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $began = hrtime(true);

        expect(static fn() => $a->write(str_repeat('a', 8 * 1_048_576), timeout: 0.02))->toThrow(static function (TimedOut $timedOut): void {
            expect($timedOut->operation)->toBe('write')->and($timedOut->seconds)->toBe(0.02);
        })
            ->and(hrtime(true) - $began)->toBeGreaterThanOrEqual(20_000_000)->toBeLessThan(1_000_000_000)
            ->and(static fn() => $a->write('x'))->toThrow(static function (ConnectionLost $lost): void {
                expect($lost->cut)->toBeTrue();
            });

        $b->write('still');

        expect($a->read())->toBe('still');
    });
})->with(Carriers::all());

it('never suspends with a timeout of 0', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $runs = 0;
            $done = false;
            $drained = '';
            $scope->spawn(static function () use (&$runs, &$done): void {
                while (!$done) {
                    ++$runs;
                    Task::pass();
                }
            });

            for ($i = 0; $i < 150; ++$i) {
                $a->read(timeout: 0);
                $a->write('x', timeout: 0);
                $drained .= $b->read(timeout: 0);
            }

            $seen[] = $runs;
            $done = true;

            while (strlen($drained) < 150) {
                $drained .= $b->read();
            }

            $seen[] = $drained;
            $task = null;
            $task = $scope->spawn(static function () use ($a, &$task, &$seen): void {
                $task?->cancel();
                $seen[] = [$a->read(timeout: 0), $a->write('y', timeout: 0)];

                try {
                    Task::pass();
                } catch (Cancelled) {
                    $seen[] = 'cancelled';
                }
            });
        });
    });

    expect($seen)->toBe([0, str_repeat('x', 150), [null, null], 'cancelled']);
})->with(Carriers::all());

it('answers at once with a timeout of 0 while another task holds the turn', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen[] = $a->read();
            });
            $scope->spawn(static function () use ($a): void {
                $a->write(str_repeat('w', 8 * 1_048_576));
            });
            Task::pass();
            $seen[] = $a->read(timeout: 0);
            $seen[] = $a->read(timeout: 0.000_000_001);

            try {
                $a->write('x', timeout: 0);
            } catch (TimedOut $timedOut) {
                $seen[] = [$timedOut->operation, $timedOut->seconds];
            }

            $b->write('r');
            $read = 0;

            while ($read < 8 * 1_048_576) {
                $read += strlen((string) $b->read());
            }

            $seen[] = $read;
        });
        $a->write('after');
        $seen[] = $b->read();
    });

    expect($seen)->toBe([null, null, ['write', 0.0], 'r', 8 * 1_048_576, 'after']);
})->with(Carriers::all());

it('refuses a negative timeout', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();

        expect(static fn() => $a->read(timeout: -1))->toThrow(static function (InvalidOption $error): void {
            expect($error->option)->toBe('timeout');
        })
            ->and(static fn() => $a->write('x', timeout: -0.5))->toThrow(static function (InvalidOption $error): void {
                expect($error->option)->toBe('timeout');
            });

        $b->write('kept');

        expect($a->read())->toBe('kept');
    });
})->with(Carriers::all());

it('loses nothing when a read is cancelled', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $reader = $scope->spawn(static fn(): ?string => $a->read());
            Task::pass();
            $reader->cancel();

            try {
                $reader->await();
            } catch (Cancelled) {
                $seen[] = 'cancelled';
            }

            $b->write('kept');
            $seen[] = $a->read();
        });
    });

    expect($seen)->toBe(['cancelled', 'kept']);
})->with(Carriers::all());

it('gives Cancelled to a cancelled task at the operation', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        $b->write('x');
        Scope::open(static function (Scope $scope) use ($a, &$seen): void {
            $task = null;
            $task = $scope->spawn(static function () use ($a, &$task, &$seen): void {
                $task?->cancel();

                try {
                    $a->read();
                } catch (Cancelled) {
                    $seen[] = 'read';
                }

                try {
                    $a->write('y');
                } catch (Cancelled) {
                    $seen[] = 'write';
                }
            });
        });
        $seen[] = $a->read();
        $seen[] = $b->read(timeout: 0);
    });

    expect($seen)->toBe(['read', 'write', 'x', null]);
})->with(Carriers::all());

it('stops a queued writer after a write was cut short, and the peer reads only what left before the cut', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        $large = str_repeat('a', 8 * 1_048_576);
        Scope::open(static function (Scope $scope) use ($a, $large, &$seen): void {
            $first = $scope->spawn(static function () use ($a, $large): void {
                $a->write($large);
            });
            $second = $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->write('zzz');
                } catch (ConnectionLost $lost) {
                    $seen[] = [$lost->cut, str_contains($lost->getMessage(), 'cut short')];
                }
            });
            Task::pass();
            $first->cancel();
            $second->await();
        }, timeout: 2);
        expect(static fn() => $a->write('more'))->toThrow(ConnectionLost::class);
        $a->close();
        $read = '';

        while (($bytes = $b->read()) !== '') {
            $read .= $bytes;
        }

        $seen[] = [strlen($read) > 0, strlen($read) < strlen($large), trim($read, 'a')];
    });

    expect($seen)->toBe([[true, true], [true, true, '']]);
})->with(Carriers::all());

it('stops a queued writer after a write was cut short by its timeout, and the peer reads only what left before the cut', function (Closure $run, Closure $pair): void {
    $seen = [];
    $run(static function () use ($pair, &$seen): void {
        [$a, $b] = $pair();
        $large = str_repeat('a', 8 * 1_048_576);
        Scope::open(static function (Scope $scope) use ($a, $large, &$seen): void {
            $scope->spawn(static function () use ($a, $large, &$seen): void {
                try {
                    $a->write($large, timeout: 0.02);
                } catch (TimedOut $timedOut) {
                    $seen[] = $timedOut->operation;
                }
            });
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $a->write('zzz');
                } catch (ConnectionLost $lost) {
                    $seen[] = [$lost->cut, str_contains($lost->getMessage(), 'cut short')];
                }
            });
        }, timeout: 2);
        $a->close();
        $read = '';

        while (($bytes = $b->read()) !== '') {
            $read .= $bytes;
        }

        $seen[] = [strlen($read) > 0, strlen($read) < strlen($large), trim($read, 'a')];
    });

    expect($seen)->toBe(['write', [true, true], [true, true, '']]);
})->with(Carriers::all());

it('leaves the connection as it was when a write is stopped before its first byte', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $large = str_repeat('a', 8 * 1_048_576);
        Scope::open(static function (Scope $scope) use ($a, $b, $large): void {
            $first = $scope->spawn(static function () use ($a, $large): void {
                $a->write($large);
            });
            $second = $scope->spawn(static function () use ($a): void {
                $a->write('second');
            });
            Task::pass();
            $second->cancel();
            $read = '';

            while (strlen($read) < strlen($large)) {
                $read .= $b->read();
            }

            $first->await();

            expect(static fn() => $second->await())->toThrow(Cancelled::class)
                ->and($read)->toBe($large);
        });
        $a->write('third');

        expect($b->read())->toBe('third');
    });
})->with(Carriers::all());

it('returns \'\' at the end of the stream, and from then on', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $b->close();

        expect($a->read())->toBe('')->and($a->read())->toBe('');
    });
})->with(Carriers::all());

it('reads the bytes sent before the peer closed before the end', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $b->write('last');
        $b->close();

        expect($a->read())->toBe('last')->and($a->read())->toBe('');
    });
})->with(Carriers::all());

it('writes every byte before it returns', function (Closure $run, Closure $pair): void {
    $count = 0;
    $run(static function () use ($pair, &$count): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$count): void {
            $scope->spawn(static function () use ($b, &$count): void {
                while (($bytes = $b->read()) !== '') {
                    $count += strlen($bytes);
                }
            });
            $a->write(str_repeat('a', 4 * 1_048_576));
            $a->close();
        });
    });

    expect($count)->toBe(4_194_304);
})->with(Carriers::all());

it('throws ConnectionLost when a write finds the peer gone, and still reads what the peer had sent', function (Closure $run, Closure $pair, array $reads): void {
    $seen = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        $b->write('last');
        $b->close();
        $lost = Sockets::lose(static fn() => $a->write('x'));

        expect($lost)->toBeInstanceOf(ConnectionLost::class)
            ->and($lost?->remote)->toBe($a->remote)
            ->and($lost?->cut)->toBeFalse()
            ->and(static fn() => $a->write('y'))->toThrow(ConnectionLost::class)
            ->and(static fn() => $a->write(''))->toThrow(ConnectionLost::class);

        $seen = [];

        for ($i = 0; $i < 3; ++$i) {
            try {
                $seen[] = $a->read(timeout: 1);
            } catch (ConnectionLost $reset) {
                $seen[] = $reset::class;
            }
        }

        $a->close();

        return $seen;
    });

    expect($seen)->toBe($reads);
})->with(static function (): Generator {
    foreach (Carriers::all() as $name => [$run, $pair]) {
        yield $name => [$run, $pair, match (true) {
            str_starts_with($name, 'tls ') && OPENSSL_VERSION_NUMBER >= 0x40000000 => [ConnectionLost::class, ConnectionLost::class, ConnectionLost::class],
            str_starts_with($name, 'tcp ') && PHP_OS_FAMILY === 'Darwin' => ['last', ConnectionLost::class, ConnectionLost::class],
            default => ['last', '', ''],
        }];
    }
});

it('lets other tasks run when its peer is always ready', function (Closure $run, Closure $pair): void {
    $runs = 0;
    $run(static function () use ($pair, &$runs): void {
        [$a, $b] = $pair();
        $b->write(str_repeat('x', 1_000));
        Scope::open(static function (Scope $scope) use ($a, &$runs): void {
            $done = false;
            $scope->spawn(static function () use (&$runs, &$done): void {
                while (!$done) {
                    ++$runs;
                    Task::pass();
                }
            });

            for ($i = 0; $i < 1_000; ++$i) {
                $a->read(1);
            }

            $done = true;
        });
    });

    expect($runs)->toBeGreaterThanOrEqual(7);
})->with(Carriers::all());

it('lets other tasks run when it writes to a peer that is always ready', function (Closure $run, Closure $pair): void {
    $runs = 0;
    $run(static function () use ($pair, &$runs): void {
        [$a, $b] = $pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$runs): void {
            $done = false;
            $scope->spawn(static function () use (&$runs, &$done): void {
                while (!$done) {
                    ++$runs;
                    Task::pass();
                }
            });

            for ($i = 1; $i <= 1_000; ++$i) {
                $a->write('x');

                if ($i % 100 === 0) {
                    do {
                        $drained = $b->read(timeout: 0);
                    } while ($drained !== null);
                }
            }

            $done = true;
        });
    });

    expect($runs)->toBeGreaterThanOrEqual(7);
})->with(Carriers::all());

it('writes as many leading bytes as the connection takes now and returns how many', function (Closure $run, Closure $pair): void {
    $bytes = str_repeat('abcdefgh', 1_048_576);
    [$taken, $received, $more] = $run(static function () use ($pair, $bytes): array {
        [$a, $b] = $pair();
        $taken = $a->writeSome($bytes, timeout: 0);
        $received = Sockets::receive($b, $taken);

        return [$taken, $received, $b->read(timeout: 0.05)];
    });

    expect($taken)->toBeGreaterThan(0)->toBeLessThan(strlen($bytes))
        ->and($received)->toBe(substr($bytes, 0, $taken))
        ->and($more)->toBeNull();
})->with(Carriers::all());

it('returns 0 at timeout: 0 on a connection that gained no room over a wait of 0.3 s, past the 200 ms a delayed ACK can take, takes nothing, without suspending, and the connection still works', function (Closure $run, Closure $pair): void {
    [$last, $passes, $intact, $tail] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        [$fill, $owed] = Sockets::fill($a, settle: 0.3);

        return Scope::open(static function (Scope $scope) use ($a, $b, $fill, $owed): array {
            $passes = 0;
            $done = false;
            $scope->spawn(static function () use (&$passes, &$done): void {
                while (!$done) {
                    ++$passes;
                    Task::pass();
                }
            });
            $last = $a->writeSome($owed . 'x', timeout: 0);
            $seen = $passes;
            $done = true;
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($fill) + strlen($owed) + 2));
            $a->write($owed . 'xy');
            $received = $reading->await();

            return [$last, $seen, str_starts_with($received, $fill), substr($received, strlen($fill)) === $owed . 'xy'];
        });
    });

    expect($last)->toBe(0)->and($passes)->toBe(0)->and($intact)->toBeTrue()->and($tail)->toBeTrue();
})->with(Carriers::all());

it('returns 0 when its timeout of 0.05 s passes with nothing taken on a connection that gained no room over a wait of 0.3 s, past the 200 ms a delayed ACK can take, and leaves the connection writing and reading', function (Closure $run, Closure $pair): void {
    [$result, $waited, $intact, $tail, $back] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        [$fill, $owed] = Sockets::fill($a, settle: 0.3);
        $began = hrtime(true);
        $result = $a->writeSome($owed . 'x', timeout: 0.05);
        $waited = hrtime(true) - $began;
        $received = Scope::open(static function (Scope $scope) use ($a, $b, $fill, $owed): string {
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($fill) + strlen($owed) + 2));
            $a->write($owed . 'xy');

            return $reading->await();
        });
        $b->write('back');

        return [$result, $waited, str_starts_with($received, $fill), substr($received, strlen($fill)) === $owed . 'xy', $a->read(timeout: 1)];
    });

    expect($result)->toBe(0)
        ->and($waited)->toBeGreaterThanOrEqual(50_000_000)->toBeLessThan(1_000_000_000)
        ->and($intact)->toBeTrue()
        ->and($tail)->toBeTrue()
        ->and($back)->toBe('back');
})->with(Carriers::all());

it('delivers each byte once when the caller offers the unwritten remainder again while the peer reads', function (Closure $run, Closure $pair): void {
    $bytes = implode('', array_map(static fn(int $count): string => pack('N', $count), range(0, 1_048_575)));
    $received = $run(static function () use ($pair, $bytes): string {
        [$a, $b] = $pair();

        return Scope::open(static function (Scope $scope) use ($a, $b, $bytes): string {
            $scope->spawn(static function () use ($a, $bytes): void {
                $offset = 0;

                while ($offset < strlen($bytes)) {
                    $offset += $a->writeSome(substr($bytes, $offset), timeout: 5);
                }
            });

            return Sockets::receive($b, strlen($bytes));
        });
    });

    expect($received)->toBe($bytes);
})->with(Carriers::all());

it('leaves the connection usable when its task is cancelled while it waits for room', function (Closure $run, Closure $pair): void {
    [$thrown, $intact] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        $payload = str_repeat('0123456789abcdef', 2_097_152);

        return Scope::open(static function (Scope $scope) use ($a, $b, $payload): array {
            $offset = 0;
            $writer = $scope->spawn(static function () use ($a, $payload, &$offset): never {
                for (;;) {
                    $offset += $a->writeSome(substr($payload, $offset, 65_536));
                }
            });
            Task::sleep(0.05);
            $writer->cancel();
            $thrown = null;

            try {
                $writer->await();
            } catch (Cancelled $cancelled) {
                $thrown = $cancelled;
            }

            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, $offset + 65_537));
            $a->write(substr($payload, $offset, 65_536) . 'z');

            return [$thrown, $reading->await() === substr($payload, 0, $offset + 65_536) . 'z'];
        });
    });

    expect($thrown)->toBeInstanceOf(Cancelled::class)->and($intact)->toBeTrue();
})->with(Carriers::all());

it('refuses a write that does not begin with the bytes the last writeSome left uncounted, and takes them once they are offered', function (Closure $run, Closure $pair): void {
    [$refusals, $intact, $tail] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        [$fill, $owed] = Sockets::fill($a);
        $offered = $owed . str_repeat('-', 4_194_304) . 'abc';
        $taken = 0;

        do {
            $count = $a->writeSome(substr($offered, $taken), timeout: 0);
            $taken += $count;
        } while ($count > 0);
        $refusals = [];

        foreach ([static fn(): int => $a->writeSome('zzz', timeout: 0), static fn() => $a->write('zzz', timeout: 0)] as $attempt) {
            try {
                $attempt();
            } catch (InvalidOption $refused) {
                $refusals[] = $refused->option;
            }
        }

        $sent = $fill . substr($offered, 0, $taken);
        $rest = substr($offered, $taken) . 'd';
        $received = Scope::open(static function (Scope $scope) use ($a, $b, $sent, $rest): string {
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($sent) + strlen($rest)));
            $a->write($rest);

            return $reading->await();
        });

        return [$refusals, $received === $sent . $rest, substr($received, -4)];
    });

    expect($refusals)->toBe(['bytes', 'bytes'])->and($intact)->toBeTrue()->and($tail)->toBe('abcd');
})->with(Carriers::all());

it('owes nothing after a call that attempted no write', function (Closure $run, Closure $pair): void {
    $large = str_repeat('w', 8 * 1_048_576);
    [$result, $received] = $run(static function () use ($pair, $large): array {
        [$a, $b] = $pair();

        return Scope::open(static function (Scope $scope) use ($a, $b, $large): array {
            $writer = $scope->spawn(static function () use ($a, $large): void {
                $a->write($large);
            });
            Task::pass();
            $result = $a->writeSome('x', timeout: 0);
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($large) + 1));
            $writer->await();
            $a->write('y');

            return [$result, $reading->await()];
        });
    });

    expect($result)->toBe(0)->and($received)->toEndWith('y')->and(strlen($received))->toBe(strlen($large) + 1);
})->with(Carriers::all());

it('takes an empty write as a no-op while bytes are owed, and still owes them', function (Closure $run, Closure $pair): void {
    [$empty, $refused, $intact] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        [$fill, $owed] = Sockets::fill($a);
        $offered = $owed . str_repeat('-', 4_194_304) . 'abc';
        $taken = 0;

        do {
            $count = $a->writeSome(substr($offered, $taken), timeout: 0);
            $taken += $count;
        } while ($count > 0);
        $a->write('');
        $empty = $a->writeSome('');
        $refused = null;

        try {
            $a->write('zzz', timeout: 0);
        } catch (InvalidOption $refusal) {
            $refused = $refusal->option;
        }

        $sent = $fill . substr($offered, 0, $taken);
        $rest = substr($offered, $taken) . 'd';
        $received = Scope::open(static function (Scope $scope) use ($a, $b, $sent, $rest): string {
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($sent) + strlen($rest)));
            $a->write($rest);

            return $reading->await();
        });

        return [$empty, $refused, $received === $sent . $rest];
    });

    expect($empty)->toBe(0)->and($refused)->toBe('bytes')->and($intact)->toBeTrue();
})->with(Carriers::all());

it('never throws Cancelled at timeout: 0 in a task that was cancelled before the call, and returns its count', function (Closure $run, Closure $pair): void {
    [$seen, $intact] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();

        return Scope::open(static function (Scope $scope) use ($a, $b): array {
            $seen = [];
            $filled = '';
            $offered = '';
            $writer = $scope->spawn(static function () use ($a, &$seen, &$filled, &$offered): void {
                try {
                    Task::sleep(10);
                } catch (Cancelled) {
                    $seen[] = 'cancelled';
                }

                $seen[] = $a->writeSome('x', timeout: 0);
                [$filled, $owed] = Sockets::fill($a);
                $offered = $owed . 'y';
                $seen[] = $a->writeSome($offered, timeout: 0);
            });
            Task::pass();
            $writer->cancel();

            try {
                $writer->await();
            } catch (Cancelled) {
                $seen[] = 'awaited';
            }

            $counted = is_int($seen[2] ?? null) ? $seen[2] : 0;
            $expected = 'x' . $filled . $offered;
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($expected)));
            $a->write(substr($offered, $counted));

            return [$seen, $reading->await() === $expected];
        });
    });

    expect(array_slice($seen, 0, 2))->toBe(['cancelled', 1])
        ->and($seen[2] ?? null)->toBeInt()
        ->and(count($seen))->toBe(3)
        ->and($intact)->toBeTrue();
})->with(Carriers::all());

it('refuses to secure a connection while bytes a writeSome left uncounted are owed, and leaves it as it was', function (Closure $run, Closure $pair): void {
    [$refused, $message, $tls, $intact] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        [$fill, $owed] = Sockets::fill($a);
        $offered = $owed . str_repeat('-', 4_194_304);
        $taken = 0;

        do {
            $count = $a->writeSome(substr($offered, $taken), timeout: 0);
            $taken += $count;
        } while ($count > 0);
        $refused = null;
        $message = '';

        try {
            $a->secure(new TlsClient('localhost'), timeout: 1);
        } catch (InvalidOption $refusal) {
            $refused = $refusal->option;
            $message = $refusal->getMessage();
        }

        $sent = $fill . $offered;
        $received = Scope::open(static function (Scope $scope) use ($a, $b, $sent, $offered, $taken): string {
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($sent)));
            $a->write(substr($offered, $taken));

            return $reading->await();
        });

        return [$refused, $message, $a->tls, $received === $sent];
    });

    expect($refused)->toBe('tls')
        ->and($message)->toContain('writeSome()')->toContain('finish the short write first')
        ->and($tls)->toBeNull()
        ->and($intact)->toBeTrue();
})->with(Carriers::only('tcp'));

it('writes an offer of 8 MiB to a peer that reads freely in a few calls, never 16 KiB at a time', function (Closure $run, Closure $pair): void {
    [$calls, $intact] = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        $big = str_repeat('0123456789abcdef', 524_288);

        return Scope::open(static function (Scope $scope) use ($a, $b, $big): array {
            $reading = $scope->spawn(static fn(): string => Sockets::receive($b, strlen($big)));
            $calls = 0;
            $offset = 0;

            while ($offset < strlen($big)) {
                $offset += $a->writeSome(substr($big, $offset), timeout: 5);
                ++$calls;
            }

            return [$calls, $reading->await() === $big];
        });
    });

    expect($calls)->toBeLessThanOrEqual(128)->and($intact)->toBeTrue();
})->with(Carriers::only('tcp', 'tls'));

it('returns 0 for an empty string without waiting, on a full connection too', function (Closure $run, Closure $pair): void {
    $seen = $run(static function () use ($pair): array {
        [$a, $b] = $pair();
        $empty = $a->writeSome('');
        Sockets::fill($a);

        return [$empty, $a->writeSome('')];
    });

    expect($seen)->toBe([0, 0]);
})->with(Carriers::all());

it('returns 0 at timeout: 0 while another task holds the write side', function (Closure $run, Closure $pair): void {
    $large = str_repeat('w', 8 * 1_048_576);
    [$result, $received] = $run(static function () use ($pair, $large): array {
        [$a, $b] = $pair();

        return Scope::open(static function (Scope $scope) use ($a, $b, $large): array {
            $scope->spawn(static function () use ($a, $large): void {
                $a->write($large);
            });
            Task::pass();
            $result = $a->writeSome('x', timeout: 0);
            $received = Sockets::receive($b, strlen($large));

            return [$result, $received . ($b->read(timeout: 0.05) ?? '')];
        });
    });

    expect($result)->toBe(0)->and($received === $large)->toBeTrue();
})->with(Carriers::all());

it('throws ConnectionLost once a write has cut the connection', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();

        expect(static fn() => $a->write(str_repeat('a', 8 * 1_048_576), timeout: 0.02))->toThrow(TimedOut::class)
            ->and(static fn() => $a->writeSome('x'))->toThrow(static function (ConnectionLost $lost): void {
                expect($lost->cut)->toBeTrue();
            });
    });
})->with(Carriers::all());

it('throws ConnectionLost when the peer is gone, SocketClosed once closed, and InvalidOption for a negative timeout', function (Closure $run, Closure $pair): void {
    $run(static function () use ($pair): void {
        [$a, $b] = $pair();
        $b->close();
        $lost = Sockets::lose(static fn(): int => $a->writeSome('x'));

        expect($lost)->toBeInstanceOf(ConnectionLost::class)
            ->and($lost?->cut)->toBeFalse()
            ->and(static fn() => $a->writeSome('x'))->toThrow(ConnectionLost::class)
            ->and(static fn() => $a->writeSome('x', timeout: -1))->toThrow(static function (InvalidOption $refused): void {
                expect($refused->option)->toBe('timeout');
            });

        $a->close();

        expect(static fn() => $a->writeSome('x'))->toThrow(SocketClosed::class);
    });
})->with(Carriers::all());

it('works outside a runtime', function (Closure $run, Closure $pair): void {
    [$a, $b] = $pair();
    $a->write('outside');

    expect($b->read())->toBe('outside')
        ->and($a->writeSome('x'))->toBe(1)
        ->and($b->read())->toBe('x');

    $a->close();

    expect($b->read())->toBe('');
})->with(Carriers::all());

it('uses a connection opened in one run in the next', function (Closure $run, Closure $pair): void {
    $ends = [];
    $run(static function () use ($pair, &$ends): void {
        $ends = $pair();
        $ends[0]->write('opened');
    });
    $read = $run(static function () use (&$ends): array {
        [$a, $b] = $ends;
        $b->write('used');

        return [$b->read(), $a->read()];
    });

    expect($read)->toBe(['opened', 'used']);
})->with(Carriers::all());

it('refuses a limit below 1', function (Closure $run, Closure $pair): void {
    [$a, $b] = $pair();

    expect(static fn() => $a->read(0))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('limit');
    });
})->with(Carriers::all());
