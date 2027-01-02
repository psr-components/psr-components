# Scopes and cancellation

A scope is a block of code that owns the tasks started in it.

## Structure

`Scope::open($body)` runs `$body($scope)` in the calling task and returns its value when every task spawned on `$scope` has finished. Only `$scope->spawn()`, `Scope::all()` and `Scope::race()` start a task, so no task outlives its scope, and `Runtime::run()` returns only when no task is left. A task can open scopes of its own, which form a tree under it.

Any task can spawn on a scope that is still open and await any task. `spawn()` throws `ScopeClosed` on a scope that has returned, and `FiberLimit` at the process's [Fiber limit](backends.md#how-many-tasks). Both start nothing and leave the scope as it was.

A spawned task starts when its spawner waits. The runtime resumes every task from its own loop, never from inside another task.

With `eager: true`, `spawn()` starts the task inside the call:

- The task runs until it finishes or first waits through this package. Then `spawn()` returns its `Task`, already done when the work never waited.
- Use it for work whose first step usually finishes at once or should begin at once, such as sending a request.
- Until its first wait, the task is the current task. `Task::pass()` there returns control to the spawner and puts the task behind the tasks already ready.
- A task that throws before it waits fails its scope as any task does, and `spawn()` returns its `Task` without throwing.
- On a scope that is already canceled, the task ends canceled without running.
- Outside a running task of the scope's own runtime, `eager: true` changes nothing: the task starts when its spawner waits. That covers a task of a nested runtime, a Fiber the runtime does not own, and a `finally` block of a task that is [torn down](#when-a-run-is-torn-down). In the last case the new task is canceled and its work never runs.

`Scope::all()` and `Scope::race()` always start their tasks when the caller waits.

## The failure rule

The first throwable that escapes a scope's body or one of its tasks fails the scope. The scope cancels everything else in it and waits for it to unwind, then `open()` rethrows that throwable unchanged. `catch (NetworkError)` around `Scope::all()` therefore works as it does around one call. `$task->await()` also rethrows the throwable the task threw.

A throwable raised later, while the scope unwinds, is [logged](runtime.md#logging) as a `warning` and dropped. It never replaces the first failure.

A canceled task that ends with its `Cancelled` does not fail its scope. A `Cancelled` that escapes a task nobody canceled, such as one `await()` rethrew from a canceled task, is that task's failure.

In `Scope::race()`, the first task to finish decides the outcome: its value or its throwable. A throwable a loser raises while it unwinds is logged and dropped.

One thing can replace a winner's value. `race()` pulls `$work` in the calling task, so a task can win while a generator that waits is still being pulled. The winner cancels the pull, and a generator that lets `Cancelled` through ends the pull quietly. Anything else the pull then throws, such as from the generator's own `finally` block, `race()` throws in place of the winner's value. A closure yielded after the race is won never runs. When the winner threw, its throwable stays the outcome, and the later one is logged and dropped.

## Cancellation

Any of these cancels a task:

- `$task->cancel()`
- `$scope->cancel()` on the scope it runs in, which cancels the scope's tasks but not its body
- a failure or a timeout of a scope around it
- the cancellation of the task that owns that scope

Canceling a task cancels everything under it. Canceling a task that has finished, or a scope that has returned, does nothing.

A canceled task gets `Cancelled` where it waits: `Task::sleep()`, `Task::pass()`, `await()`, `Io`, a channel, a `Condition`, or a `Semaphore` with no permit free. A task canceled while its `Scope::open()` waits for the scope's tasks goes on waiting until they have unwound. A task canceled before it started never runs.

`Cancelled` extends `Error`, not `Exception`, so `catch (Exception)` lets it through.

Cancellation repeats. Until the task has left the canceled scope, every later wait throws `Cancelled` again, at once and without suspending, so even `catch (Throwable)` only defers it. A scope canceled from outside rethrows `Cancelled` to the code that opened it, and the task goes on unwinding.

`finally` blocks run as the task unwinds. A wait in one throws `Cancelled` too, so put clean-up that has to wait in `Scope::shield()`:

```php
$scope->spawn(function () use ($connection): void {
    try {
        serve($connection);
    } finally {
        Scope::shield(function () use ($connection): void {
            Io::writable($connection);
            fwrite($connection, "closing\n");
        }, timeout: 1);
        fclose($connection);
    }
});
```

Inside a shield the task waits as if nothing had been canceled. A shield that is already running when its task is canceled runs to its end, and so do the tasks and scopes inside it. The cancellation then reaches the task at its next wait. The timeout is required, so clean-up cannot hang, and a deadline of a scope around the shield does not cut it short.

## Timeouts

`Scope::open($body, timeout: 2.5)` takes seconds as an int or a float, from 0 to 9,223,372,036. The deadline is fixed when the scope opens and takes effect where the body and its tasks wait. Code that blocks without waiting through this package is not interrupted: its next wait after the deadline throws at once. A timeout of 0 times out at the body's first wait.

When the deadline passes, the scope is canceled, body included, and `open()` waits for everything in it to unwind. It then throws `TimedOut`, whose `$seconds` is the scope's timeout, if the timeout interrupted the body or a task still running after the body returned. A body that catches the `Cancelled` of its timeout and returns keeps its value, and a scope whose body and tasks finished in time returns normally. If a task failed before the deadline, `open()` rethrows that failure instead.

Nested scopes keep their own deadlines. When an inner deadline passes first, the inner `open()` throws `TimedOut`. When the outer one passes first, the inner `open()` throws `Cancelled` and the outer `open()` throws `TimedOut`.

`Scope::all()` and `Scope::race()` take no timeout. Put them in a scope that has one: when its deadline passes they throw `Cancelled`, and that scope's `open()` throws `TimedOut`.

A wait's own timeout is a different thing. `$condition->wait(timeout: 0.5)` returns `false` when half a second passes with no wake, counts real time whatever the runtime's clock, and cancels nothing. A scope's `timeout` cancels the scope, makes `open()` throw `TimedOut`, and follows the runtime's clock, so under a `FakeClock` it passes in virtual time.

## Isolating a task

A task that must not fail its scope catches its own exceptions. `catch (Exception)` lets `Cancelled` through:

```php
$outcomes = Scope::all(array_map(
    static fn(string $url): Closure => static function () use ($url): array {
        try {
            return ['ok', fetch($url)];
        } catch (Exception $exception) {
            return ['failed', $exception];
        }
    },
    $urls,
));
```

## A server's accept loop

`accept()` waits for the next connection and takes it, so the loop needs no readiness wait. Each connection runs in its own task and catches its own failures, so one bad client does not stop the server:

```php
use PsrComponents\Async\Exceptions\{FiberLimit, ListenFailed};
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\{Runtime, Scope, Semaphore, Task};

$listener = Tcp::listen('127.0.0.1', 8080);
$slots = new Semaphore(1_000);

new Runtime(logger: $logger)->run(function () use ($listener, $slots, $logger): void {
    Scope::open(function (Scope $scope) use ($listener, $slots, $logger): void {
        for (;;) {
            $slots->hold(static fn(): null => null);

            try {
                $connection = $listener->accept();
            } catch (ListenFailed) {
                Task::sleep(0.1);

                continue;
            }

            try {
                $scope->spawn(static function () use ($connection, $slots, $logger): void {
                    try {
                        $slots->hold(static fn() => serve($connection));
                    } catch (Exception $exception) {
                        $logger->error('A connection failed: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
                    } finally {
                        $connection->close();
                    }
                });
            } catch (FiberLimit) {
                $connection->close();
            }
        }
    });
});
```

- The `Semaphore` bounds the server. A task serves its connection while it holds a permit, and the empty `hold()` at the top of the loop waits for a free permit before the loop accepts again. The rest of a flood waits in the kernel's backlog. Size the `Semaphore` well under what the process can hold ([how many tasks](backends.md#how-many-tasks)).
- Other parts of the program hold tasks too, so `spawn()` can still throw `FiberLimit`. It then starts nothing and disturbs no connection, so the loop closes that one connection and goes on.
- `ListenFailed` from `accept()` means the process is out of file descriptors or memory. The listener still works, so the loop pauses while finished connections give their descriptors back, then accepts again.
- A loop that does not catch `FiberLimit` or `ListenFailed` fails the scope, which cancels every connection.

Stop the server in one of two ways:

- Run the accept loop in a task of its own and cancel that task from another one. The accept loop and every connection get `Cancelled`, their `finally` blocks close their connections, and the scope returns when all have unwound.
- Close the listener from another task, as [signals](sockets.md#signals) shows. `accept()` then throws `SocketClosed`, so a loop that catches it around the `for` returns when the connections it started have finished.

## When a run is torn down

A task usually unwinds through its waits. Three things tear tasks down instead:

- A task that suspends its own Fiber fails with `ForeignSuspension`, and every scope it still holds open is torn down with it.
- A run whose loop fails, such as when its clock throws, is torn down whole, and `run()` throws what failed. So is a run that deadlocks again while its first `Deadlock` unwinds, and `run()` still throws the first.
- A run started in a Fiber is torn down whole when that Fiber is destroyed before `run()` has returned.

Torn-down tasks unwind deepest first and their `finally` blocks run, but every wait in them, a shield included, throws `Cancelled` at once. A throwable raised then is logged and dropped, as [the failure rule](#the-failure-rule) says.

A value that a channel has handed to a receiver is lost when the receiver is torn down before it runs. A `Semaphore` permit is never lost, even when it was handed to a task that is torn down before it runs. A run ends, by any path, with no stream watched.
