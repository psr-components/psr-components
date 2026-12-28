<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Watched;

it('ends a read that was waiting when another task closes the connection', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('ends a read parked in an outer runtime when a nested runtime closes the connection', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('ends a read woken by its bytes when the connection closes before it runs', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $seen[] = $a->read();
                } catch (SocketClosed) {
                    $seen[] = 'closed';
                }
            });
            Task::pass();
            $b->write('x');
            Task::pass();
            $a->close();
        });
    });

    expect($seen)->toBe(['closed']);
})->with(Backends::runners());

it('ends every operation waiting its turn when the connection closes', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('ends a read handed its turn when the reader before it closes the connection', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('gives the turn past a reader that was cancelled while it waited for it', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
        Scope::open(static function (Scope $scope) use ($a, $b, &$seen): void {
            $scope->spawn(static function () use ($a, &$seen): void {
                $seen[] = $a->read(1);
            });
            $queued = $scope->spawn(static function () use ($a, &$seen): void {
                try {
                    $seen[] = $a->read(1);
                } catch (Cancelled) {
                    $seen[] = 'cancelled';
                }
            });
            Task::pass();
            $b->write('xy');
            Task::pass();
            $queued->cancel();
        });
        $seen[] = $a->read();
    });

    expect($seen)->toBe(['x', 'cancelled', 'y']);
})->with(Backends::runners());

it('stops a queued writer after a write was cut short, and the peer reads only what left before the cut', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
        });
        expect(static fn() => $a->write('more'))->toThrow(ConnectionLost::class);
        $a->close();
        $read = '';

        while (($bytes = $b->read()) !== '') {
            $read .= $bytes;
        }

        $seen[] = [strlen($read) > 0, strlen($read) < strlen($large), trim($read, 'a')];
    });

    expect($seen)->toBe([[true, true], [true, true, '']]);
})->with(Backends::runners());

it('throws DescriptorLimit from the first read that has to wait on stream_select, and not from one that does not', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $files = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $files[] = fopen(__FILE__, 'r');
        }

        new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static function (): void {
            [$a, $b] = Sockets::pair();
            $b->write('ready');

            expect($a->read())->toBe('ready')
                ->and($a->read(timeout: 0))->toBeNull()
                ->and(static fn() => $a->read(timeout: 0.01))->toThrow(static function (DescriptorLimit $error): void {
                    expect($error->limit)->toBe(1_024);
                });
        });
    } finally {
        array_map(fclose(...), array_filter($files, is_resource(...)));
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('reads what has arrived, at most the limit', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
        $b->write('abcdef');

        expect($a->read(4))->toBe('abcd')->and($a->read())->toBe('ef');
    });
})->with(Backends::runners());

it('returns null when the timeout passes, and the bytes that come later to the next read', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
        $began = hrtime(true);
        $read = $a->read(timeout: 0.02);
        $elapsed = hrtime(true) - $began;
        $b->write('late');

        expect($read)->toBeNull()
            ->and($elapsed)->toBeGreaterThanOrEqual(20_000_000)->toBeLessThan(1_000_000_000)
            ->and($a->read())->toBe('late');
    });
})->with(Backends::runners());

it('never suspends with a timeout of 0', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
            $seen[] = $drained;
            $done = true;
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
})->with(Backends::runners());

it('answers at once with a timeout of 0 while another task holds the turn', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('returns \'\' at the end of the stream, and from then on', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
        $b->close();

        expect($a->read())->toBe('')->and($a->read())->toBe('');
    });
})->with(Backends::runners());

it('writes every byte before it returns', function (Closure $run): void {
    $count = 0;
    $run(static function () use (&$count): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('throws TimedOut naming the write when the peer does not read', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
        $began = hrtime(true);

        expect(static fn() => $a->write(str_repeat('a', 8 * 1_048_576), timeout: 0.02))->toThrow(static function (TimedOut $timedOut): void {
            expect($timedOut->operation)->toBe('write')->and($timedOut->seconds)->toBe(0.02);
        })
            ->and(hrtime(true) - $began)->toBeGreaterThanOrEqual(20_000_000)
            ->and(static fn() => $a->write('x'))->toThrow(static function (ConnectionLost $lost): void {
                expect($lost->cut)->toBeTrue();
            });

        $b->write('still');

        expect($a->read())->toBe('still');
    });
})->with(Backends::runners());

it('leaves the connection as it was when a write is stopped before its first byte', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('makes a second reader wait its turn in the order of arrival', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('never interleaves two tasks\' writes', function (Closure $run): void {
    $read = '';
    $run(static function () use (&$read): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('loses nothing when a read is cancelled', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('gives Cancelled to a cancelled task at the operation', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('throws ConnectionLost when a write finds the peer gone', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
        $b->close();
        $lost = null;

        try {
            $a->write('x');
            $a->write('x');
        } catch (ConnectionLost $error) {
            $lost = $error;
        }

        expect($lost)->toBeInstanceOf(ConnectionLost::class)
            ->and($lost?->remote)->toBe($a->remote)
            ->and($lost?->cut)->toBeFalse()
            ->and(static fn() => $a->read())->toThrow(ConnectionLost::class)
            ->and(static fn() => $a->write('y'))->toThrow(ConnectionLost::class)
            ->and(static fn() => $a->write(''))->toThrow(ConnectionLost::class);
    });
})->with(Backends::runners());

it('throws ConnectionLost when the peer resets the connection, and from then on', function (Closure $run): void {
    $run(static function (): void {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        expect($listener)->not->toBeFalse();
        $client = stream_socket_client('tcp://' . stream_socket_get_name($listener, false));
        $server = stream_socket_accept($listener, 5);
        fclose($listener);
        expect($client)->not->toBeFalse()->and($server)->not->toBeFalse();
        $a = Sockets::adopt($client);
        $a->write('unread');
        usleep(10_000);
        fclose($server);

        expect(static fn() => $a->read())->toThrow(static function (ConnectionLost $lost) use ($a): void {
            expect($lost->remote)->toBe($a->remote)->and($lost->cut)->toBeFalse();
        })
            ->and(static fn() => $a->read())->toThrow(ConnectionLost::class);
    });
})->with(Backends::runners());

it('lets other tasks run when its peer is always ready', function (Closure $run): void {
    $runs = 0;
    $run(static function () use (&$runs): void {
        [$a, $b] = Sockets::pair();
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
})->with(Backends::runners());

it('works outside a runtime', function (): void {
    [$a, $b] = Sockets::pair();
    $a->write('outside');

    expect($b->read())->toBe('outside');
});

it('closes when it is collected', function (Closure $run): void {
    $run(static function (): void {
        [$a, $b] = Sockets::pair();
        unset($a);

        expect($b->read())->toBe('');
    });
})->with(Backends::runners());

it('refuses a limit below 1', function (): void {
    [$a, $b] = Sockets::pair();

    expect(static fn() => $a->read(0))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('limit');
    });
});
