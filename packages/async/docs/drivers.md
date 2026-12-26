# Backends and limits

The runtime waits on streams and timers through one of two drivers, picked when a `Runtime` is created. This page covers how it picks, how readiness works on both, how many tasks a process can hold, forking, deadlock reports, and `Waiting::wait()` inside a task.

## Choosing a driver

| `Backend` | Waits with | Used |
| --- | --- | --- |
| `Poll` | PHP 8.6's `Io\Poll` | on PHP 8.6 or later, except on Windows |
| `Select` | `stream_select()` | everywhere else |

`$runtime->backend` says which one a runtime uses, and a logger hears it once, at `debug`, at the runtime's first `run()`. There is no setting to choose. `Backend::Extension` is reserved for a C extension and is never picked in this release. Apart from speed, the descriptor limit, how soon a closed stream is noticed and the forking rules below, a program sees no difference between the two.

## The 1,024-descriptor limit of `stream_select()`

`stream_select()` is built on `select()`, whose descriptor sets hold descriptors 0 to 1,023. Waiting on a stream whose descriptor is 1,024 or higher throws `DescriptorLimit` from the `Io` call. A process that keeps more than about a thousand files and sockets open needs PHP 8.6, where `Io\Poll` has no such limit.

## Readiness

Readiness is level-triggered on both drivers. `Io::readable()` returns whenever a read would not block: data, the end of the stream, a remote close, or an error. Bytes PHP or OpenSSL has already buffered count, as they do for `stream_select()`. Waiting again without reading returns again at once. Several tasks may wait on one stream and direction, and all of them wake.

What `Io` accepts:

- A socket or a pipe is watched until it is ready.
- A regular file, `php://temp` and a device that cannot be polled, such as `/dev/null`, are ready at once for reading and writing on both drivers, as `select()` reports them.
- A stream that cannot be watched for readiness at all, such as `php://memory` or a directory handle, throws `InvalidOption` naming `stream`.
- Anything that is not an open stream, a closed one included, throws `InvalidOption` naming `stream` at once, in the calling task, and every other task goes on waiting.

A stream that other code closes while a task waits on it does not wake the task, on either driver. Cancel the task, then close the stream. If nothing else can wake anything, the run ends with `Deadlock` naming that task: at once on `stream_select()`, and within about a second on `Io\Poll`, which looks for closed streams after a second of waiting with nothing ready. A run ends, by any path, with no stream watched.

## How many tasks

A waiting task holds a Fiber, and each costs about 18 KB of `memory_limit`, PHP's 16 KB Fiber VM stack plus the task. At the default `memory_limit` of 128M, PHP's own memory-limit fatal error comes first, near 7,000 waiting tasks. Size `memory_limit` as what the program needs without them plus 18 KB for each task that waits at the same time: 10,000 tasks take about 180 MB more, and 100,000 about 1.8 GB.

On Linux, each Fiber's C stack is a separate memory mapping, and the kernel's `vm.max_map_count` limits how many mappings a process may hold. Past that, PHP dies of an allocator fatal error, at about 130,500 Fibers when the limit is 262,144. The runtime caps the Fibers alive in the process, the ones it keeps for reuse included, at 7/16 of `vm.max_map_count`, and throws `FiberLimit` from the task it would have started instead: 114,688 Fibers at Docker Desktop's 262,144, and 28,669 at the kernel's classic default of 65,530. `FiberLimit` fails the scope like any other throwable, and the runtime goes on working. The runtime reads the limit once per process, when the process first holds 4,096 live Fibers. Where it cannot be read, on macOS and Windows, there is no cap.

Two settings move the limit:

- Raise `vm.max_map_count`, with `sysctl -w vm.max_map_count=262144` or higher, on the host when the program runs in a container.
- Lower `fiber.stack_size`. Each Fiber reserves that much address space for its C stack, so a large value runs out of address space before mappings: with `fiber.stack_size=4G`, `FiberLimit` is thrown near 65,534 Fibers.

These figures were measured in the `php:8.5-cli` Docker image.

## Forking

`stream_select()` keeps no state in the kernel, so a forked child of a `Select` runtime starts clean. `Io\Poll` keeps a poll context in the kernel, which a child inherits. A child gets a context of its own at its first wait, watch or unwatch, and lets go of what it inherited at exit without touching it, so the parent goes on watching what it watched.

One hazard remains. A child that closes, with `fclose()`, a stream it inherited that the parent is watching, before the child's own first `Io` call, removes the parent's registration for that stream. Leave inherited streams open in the child and let its exit close them.

## Deadlock reports

When no task can run, no timer is set and no stream is watched, nothing can wake the tasks that wait. A scope's pending deadline counts as a timer. The runtime then records where each task waits, as the first `file:line` of its Fiber outside this package, or its innermost frame when it has none, cancels the root task, lets everything unwind and throws `Deadlock` from `run()`, in place of whatever the root ended with. `Deadlock::$waiting` holds the places, and the message lists them. A call outside a runtime that can never be woken, such as `Condition::wait()` from a script, throws `Deadlock` at once. The runtime can run again after a deadlock.

Under a `VirtualClock`, time stands still while any task waits on a stream, so a run whose only hope is a stream that never becomes ready waits for it, as it would under a real clock.

## `Waiting::wait()` inside a task

`PsrComponents\Clock\Waiting::wait($clock, $seconds)` is how code that may run in a Fiber waits without blocking every Fiber. While `run()` runs, the runtime is the `Scheduler` that `Waiting` hands waits to:

- With a clock that is not a `VirtualClock`, a wait in a task sleeps on the runtime's timers, like `Task::sleep()`, and suspends only that task.
- With a `VirtualClock`, a wait in a task calls that clock's `sleep()`, which moves it forward by the whole wait at once, then lets the other tasks run for one turn. Such waits do not overlap: two tasks that each wait 2 seconds this way move a `FakeClock` 4 seconds, where two `Task::sleep(2)` calls move it 2.
- In a Fiber the runtime does not run, such as one a task started itself, it returns `false` without waiting, as `Waiting` does under any scheduler.
