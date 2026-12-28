# Scopes and cancellation

A scope is a block of code that owns the tasks started in it. This page covers how scopes nest, what happens when something in one fails, how cancellation and timeouts reach a task, and how a server keeps one connection from taking down the rest.

## Structure

`Scope::open($body)` runs `$body($scope)` in the calling task and returns its value once every task spawned on `$scope` has finished. A task starts only through a scope, with `$scope->spawn()`, `Scope::all()` or `Scope::race()`, so no task outlives the `open()` call that owns it, and `Runtime::run()` returns only when nothing is left. Scopes nest: a task can open scopes of its own, and those scopes and their tasks form a tree under it.

A `Scope` and a `Task` can be handed to other tasks. Any task can spawn on a scope that is still open and await any task. `spawn()` on a scope that has returned throws `ScopeClosed`, and at the process's [Fiber limit](drivers.md#how-many-tasks) it throws `FiberLimit`; either way it starts nothing and leaves the scope as it was.

A spawned task starts once the task that spawned it waits, and the runtime resumes every task from its own loop, never from inside another task, so stack depth stays the same however many tasks wake at once.

`$scope->spawn($work, eager: true)` is the one exception, and only for the start. The task starts inside the call, on its own Fiber, and runs until it first waits through this package (a sleep, `Task::pass()`, `Io`, a `Condition` or a channel, `await()`, or a scope waiting for its tasks) or finishes; then `spawn()` returns its `Task`, already done when the work never waited. Use it for work whose first step usually finishes at once or should begin at once, such as sending a request, which then goes out before the spawner moves on instead of when the spawner next waits. Until it first waits, the task is the current task: `Task::pass()` there hands control back to the spawner inside `spawn()` and puts the task behind the tasks already ready. A task that throws before it waits fails its scope as any task does, and `spawn()` returns its `Task` without throwing. On a scope that is already canceled the task ends canceled without running, before `spawn()` returns. An eager spawn inside an eager task's first stretch nests one more start on the stack, but every later resume comes from the loop, so resumes still never nest. Called from anywhere but a running task of the scope's own runtime, such as a task of a nested runtime, a Fiber the runtime does not own, or a `finally` block of a task that runs while that task is torn down, `eager: true` starts the task once its spawner waits, as without it; in a task being torn down that means the task is canceled and run in place when the scope waits for it, so its work never runs. `Scope::all()` and `Scope::race()` always start their tasks once the caller waits.

## The failure rule

The first throwable that escapes a scope's body or one of its tasks fails the scope. The scope cancels everything else in it, waits for it to unwind, and then `open()` rethrows that throwable unchanged. Because the throwable is the original, `catch (NetworkError)` around `Scope::all()` works as it would around one call. `$task->await()` likewise rethrows the same throwable the task threw.

A throwable raised after that, while the scope unwinds, is written to the logger as a `warning`, `A scope dropped {class} while it unwound: {message}`, with the throwable under `exception`, and dropped. Without a logger it is dropped. It never replaces the failure that came first.

A canceled task that ends with its `Cancelled` does not fail its scope. A `Cancelled` that escapes a task nobody canceled, such as one `await()` rethrew from a canceled task, is that task's failure like any other throwable.

In `Scope::race()`, the first task to finish decides the outcome, whether it returned or threw, and a loser cannot change it: a throwable a loser raises while it unwinds is logged and dropped like any other raised during an unwind.

One thing can replace a winner's value. `race()` pulls `$work` and starts its closures in the calling task, so when `$work` is a generator that waits, a task can finish while later items are still being pulled. The winner cancels the pull, and a generator that lets `Cancelled` through ends the pull quietly. Anything else thrown there after a task has won is the failure of the race, and `race()` throws it in place of the winner's value: what the generator's own `finally` block throws, the `InvalidOption` for an item that is not a closure, or `FiberLimit` for a closure that cannot start, the last two from a generator that caught `Cancelled` or waited inside a shield and went on yielding. A closure it yields after the race is won never runs. When the winner threw, its throwable stays the outcome, and the later one is logged and dropped.

## Cancellation

A task is canceled by `$task->cancel()`, by `$scope->cancel()` on the scope it runs in (which cancels the scope's tasks, not its body), by a failure or a timeout of a scope around it, or by the cancellation of the task that owns that scope. Canceling a task cancels everything under it. Canceling a task that has finished, or a scope that has returned, does nothing.

A canceled task gets `Cancelled` at the point where it waits: `Task::sleep()`, `Task::pass()`, `await()`, `Io`, a channel, a `Condition`, or a `Semaphore` with no permit free. A task canceled while its `Scope::open()` waits for the scope's tasks goes on waiting until they have unwound. A task canceled before it started never runs.

`Cancelled` extends `Error`, not `Exception`, so the `catch (Exception)` that code uses for its own failures lets it through. Python moved `CancelledError` out of `Exception` in 3.8 for the same reason.

Cancellation repeats. Until the task has left the canceled scope, every later wait throws `Cancelled` again, at once and without suspending, so even `catch (Throwable)` only defers it. A scope canceled from outside rethrows `Cancelled` to the code that opened it, and the task goes on unwinding.

`finally` blocks run as the task unwinds. A wait in one throws `Cancelled` like any other, so clean-up that has to wait goes in `Scope::shield()`:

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

Inside a shield the task waits as if nothing had been canceled. A shield that is already running when its task is canceled runs to its end, and so do the tasks and scopes inside it. When it returns, the cancellation reaches the task at its next wait. The timeout is required, so clean-up cannot hang, and it is the shield's own: a deadline of a scope around it does not cut it short.

## Timeouts

`Scope::open($body, timeout: 2.5)` takes seconds as an int or a float, from 0 to 9,223,372,036. The deadline is fixed when the scope opens and enforced where the body and its tasks wait. Code that blocks without waiting through this package is not interrupted: a deadline that passes while it blocks takes effect at the next wait, which then throws at once. A timeout of 0 times out at the body's first wait.

When the deadline passes, the scope is canceled, body included, and `open()` waits for everything in it to unwind. It then throws `TimedOut`, whose `$seconds` is the scope's timeout, if the timeout interrupted something: the body, or a task still running after the body returned. A body that catches the `Cancelled` of its timeout and returns keeps its value, and a scope whose body and tasks finished in time returns normally. If a task failed before the deadline, `open()` rethrows that failure instead.

Nested scopes keep their own deadlines. When an inner deadline passes first, the inner `open()` throws `TimedOut`; when the outer one passes first, the inner scope is canceled with the rest, its `open()` throws `Cancelled`, and the outer `open()` throws `TimedOut`.

`Scope::all()` and `Scope::race()` take no timeout. Put them in a scope that has one: when its deadline passes they throw `Cancelled`, and that scope's `open()` throws `TimedOut`.

A wait's own timeout is a different thing. `$condition->wait(timeout: 0.5)` returns `false` when half a second passes with no wake, counts real time whatever the runtime's clock, and cancels nothing: the task carries on from the wait. A scope's `timeout` cancels the scope and everything in it, makes `open()` throw `TimedOut`, and follows the runtime's clock, so under a `FakeClock` it passes in virtual time.

## Isolating a task

A task that must not bring its scope down catches its own exceptions. Catching `Exception` leaves `Cancelled` to do its work:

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

Every URL gets an outcome under its key, and one that fails leaves the others running.

## A server's accept loop

`accept()` waits for the next connection and takes it, so the loop needs no readiness wait of its own. Each connection runs in its own task and catches its own failures, so one bad client does not stop the server:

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

The `Semaphore` bounds the server. A connection is served while its task holds a permit, and the empty `hold()` at the top of the loop waits until a permit is free before the loop accepts again. At most one connection is accepted and waiting for its permit, and the rest of a flood waits in the kernel's backlog instead of each taking a task. Size the `Semaphore` well under what the process can hold ([how many tasks](drivers.md#how-many-tasks)).

Catching `FiberLimit` covers the case where the process reaches its Fiber limit anyway, because other parts of the program hold tasks too. `spawn()` then throws it to the loop and starts nothing, and no connection already being served is disturbed, so the loop closes that one connection and goes on. A loop that does not catch it fails the scope, and every connection is canceled with it.

`ListenFailed` from `accept()` means the process is out of file descriptors or memory. The listener still works, so the loop pauses for a moment, in which connections that finish give their descriptors back, and then accepts again; without the pause it would fail again at once. A loop that does not catch it fails the scope too.

To stop the server, run the accept loop in a task of its own and cancel that task from another one: the accept loop and every connection get `Cancelled`, their `finally` blocks close their connections, and the scope returns once they have all unwound. Closing the listener from another task stops it too: `accept()` then throws `SocketClosed`, so a loop that catches it around the `for` returns once the connections it started have finished ([signals](sockets.md#signals) shows a task that closes the listener).

## When a run is torn down

A task usually unwinds through its waits, as described here. Three things tear tasks down instead. A task that suspends its own Fiber fails with `ForeignSuspension`, and every scope it still holds open is torn down with it. A run whose loop fails, such as when its clock throws, is torn down whole, and `run()` throws what failed; so is a run that deadlocks again while its first `Deadlock` unwinds, and `run()` still throws the first. A run that was started in a Fiber is torn down whole when that Fiber is destroyed before `run()` has returned. Torn-down tasks are unwound deepest first and their `finally` blocks run, but every wait in them, a shield included, throws `Cancelled` at once. A throwable raised then is logged and dropped, as the failure rule says.

A value a channel has already handed to a receiver that is torn down before it runs is lost with that run. A `Semaphore` permit is never lost, even when it was handed to a task that is torn down before it runs. A run ends, by any path, with no stream watched.
