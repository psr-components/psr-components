# Runtimes

A `Runtime` runs tasks on one clock, with an optional logger. [Backends and limits](backends.md) says how it waits.

## With no runtime

A call that can wait, made outside any task, runs on a default runtime with the system clock and no logger, and returns when it has finished. That covers a script, a php-fpm request, and another library's Fiber. `Task::sleep()` there just sleeps.

Create a `Runtime` to choose the clock and the logger:

```php
use PsrComponents\Async\Runtime;

new Runtime($clock, logger: $logger)->run($main);
```

## Runs inside a task

Inside a task, `run()` of the same runtime runs `$main` in place, and `run()` of another runtime runs to its end while the outer runtime waits.

`Runtime::running()` says whether the caller is a task of any runtime, so a library can run in place inside a task and start its own run outside one.

Code that suspends a task's Fiber itself, such as a Revolt or AMPHP library, fails the task with `ForeignSuspension`.

## Blocking calls

One task runs at a time, and the runtime switches tasks only where a task waits through this package. PDO, curl, `file_get_contents()`, `sleep()`, and long computations block every task.

Call `Task::pass()` in a long loop to let the other tasks run. A cancellation also reaches the loop there.

## Logging

Pass a PSR-3 logger to `Runtime`. The context keys are public API:

| Level     | Message                                                                                         | Context                           |
| --------- | ----------------------------------------------------------------------------------------------- | --------------------------------- |
| `debug`   | `The async runtime uses the {backend} backend.`                                                 | `backend`: `poll` or `select`     |
| `warning` | `A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.` | `seconds` (float), `file`, `line` |
| `warning` | `A scope dropped {class} while it unwound: {message}`                                           | `class`, `message`, `exception`   |

- The runtime writes the first record once for each `Runtime`, at its first `run()`.
- With a logger set, the runtime times a task in real time each time the task is resumed, against `stall` (0.1 seconds by default). A run started inside a task times nothing, since the outer task's time counts it.
- The time a task spawned with `eager: true` runs before its first wait counts toward its spawner's. When that time alone passes `stall`, a second record names the eager task.
- The loop writes the two warnings after the task has switched out, never from inside a task.
- Whatever the logger throws is ignored.
