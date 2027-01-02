# Backends and limits

The runtime waits on streams and timers through one of two backends, picked when a `Runtime` is created.

## Which backend a runtime uses

| `Backend` | Waits with          | Used                                   |
| --------- | ------------------- | -------------------------------------- |
| `Poll`    | PHP 8.6's `Io\Poll` | on PHP 8.6 or later, except on Windows |
| `Select`  | `stream_select()`   | everywhere else                        |

`$runtime->backend` says which backend a runtime uses, and the runtime [logs](runtime.md#logging) it once. No setting chooses the backend. `Backend::Extension` is reserved for a C extension and is never picked in this release.

To a program, the two backends differ only in speed, the descriptor limit, how soon a closed stream is noticed, what is thrown when the kernel refuses a stream, [a false UDP report](sockets.md#limits), and the forking rules.

## The 1,024-descriptor limit of `stream_select()`

`stream_select()` can watch only descriptors 0 to 1,023. An `Io` wait on a stream whose descriptor is 1,024 or higher throws `DescriptorLimit`. A socket of this package throws it from its first operation that has to wait. An operation that does not wait, because its peer is ready or its timeout is 0, still works.

A process that keeps more than about a thousand files and sockets open needs PHP 8.6, where `Io\Poll` has no such limit.

## Readiness

Readiness is level-triggered on both backends. `Io::readable()` returns whenever a read would not block: on data, the end of the stream, a remote close, or an error. Bytes that PHP or OpenSSL has already buffered count. A second wait without a read returns at once. Several tasks may wait on one stream and direction, and all of them wake.

`Io::readable()` and `Io::writable()` return `true` when the stream is ready, and `false` in two cases:

- `timeout`, in seconds, passes first. Nothing is canceled, where a scope's timeout cancels the scope. The timeout is real time, also under a virtual clock, which stands still while a task waits on a stream. A stream that is ready when its timeout falls due counts as ready, so `Io::readable($stream, timeout: 0)` checks without waiting.
- Another task wakes the `Condition` passed as `or`. A wake before the wait began is not seen.

What `Io` accepts:

- A socket or a pipe is watched until it is ready.
- A regular file, `php://temp` and a device that cannot be polled, such as `/dev/null`, are ready at once for reading and writing on both backends.
- A stream that cannot be watched for readiness, such as `php://memory` or a directory handle, throws `InvalidOption` naming `stream`.
- Anything that is not an open stream, a closed one included, throws `InvalidOption` naming `stream` in the calling task, and every other task goes on waiting.

On `Io\Poll`, the kernel can refuse to watch a socket or a pipe, as Linux does at its limit on epoll watches for one user (`fs.epoll.max_user_watches`). `Io::readable()` or `Io::writable()` then throws PHP's `Io\Poll\FailedHandleAddException` in the calling task, and every other task goes on waiting. A wait that the kernel fails, other than one a signal interrupts, fails the loop: the run is [torn down](scopes.md#when-a-run-is-torn-down), and `run()` throws PHP's `Io\Poll\FailedPollWaitException`.

A stream that other code closes while a task waits on it does not wake the task, on either backend. Cancel the task, then close the stream. A socket of this package is the exception: its `close()` ends every operation that waits on it with `SocketClosed` ([closing](sockets.md#closing)). If nothing else can wake anything, the run ends with `Deadlock` naming that task: at once on `stream_select()`, and within about a second on `Io\Poll`.

## Sockets and the operation seam

The [sockets](sockets.md) do not wait through `Io`. Each backend supplies the socket operations beside its readiness calls, and `Poll` and `Select` share one implementation.

A socket belongs to no runtime. Each operation waits on the runtime of the task that asks, so a connection opened in one run serves a task of the next run, or of a nested run.

## How many tasks

A waiting task holds a Fiber, which costs about 18 KB of `memory_limit`. At the default `memory_limit` of 128M, PHP's memory-limit fatal error comes near 7,000 waiting tasks. Set `memory_limit` to what the program needs without tasks, plus 18 KB for each task that waits at the same time: about 180 MB more for 10,000 tasks, and about 1.8 GB for 100,000. The runtime keeps up to 512 Fibers of ended tasks for the next tasks. A process that has had 512 tasks or more at once therefore holds about 8 MB more for as long as it runs.

On Linux, each Fiber's C stack is a separate memory mapping, and the kernel's `vm.max_map_count` limits the mappings of a process. Past that limit, PHP dies of an allocator fatal error. The runtime caps the Fibers alive in the process at 7/16 of `vm.max_map_count`: 114,688 Fibers at Docker Desktop's 262,144, and 28,669 at the kernel's classic default of 65,530.

- A task counts from the moment it is spawned, and a Fiber the runtime keeps for reuse is room for the next task.
- The runtime reads the limit once per process, when the Fibers alive and the tasks waiting to start first number 4,096.
- Where the limit cannot be read, on macOS and Windows, there is no cap.

At the cap:

- `$scope->spawn()` throws `FiberLimit` to its caller and starts nothing. The scope is not failed and no other task is disturbed, so the caller can catch it and drop that one piece of work.
- `Scope::all()` and `Scope::race()` cancel the tasks they had already spawned, wait for them to unwind and throw `FiberLimit` to their caller.
- `Runtime::run()`, and a call made outside any runtime, throws `FiberLimit` when its own first task cannot start.

The cap cannot foresee PHP itself failing to allocate a Fiber's stack, which happens when the process runs out of address space, and wherever there is no cap. The task then fails with `FiberLimit` when it would start, which fails its scope like any other throwable.

A server should not lean on the cap to shed load. Bound its connections with a `Semaphore`, and catch `FiberLimit` from `spawn()`, as [a server's accept loop](scopes.md#a-servers-accept-loop) does.

Two settings move the limit:

- Raise `vm.max_map_count`, with `sysctl -w vm.max_map_count=262144` or higher, on the host when the program runs in a container.
- Lower `fiber.stack_size`. Each Fiber reserves that much address space for its C stack, so a large value runs out of address space before mappings: with `fiber.stack_size=4G`, a task that would start fails with `FiberLimit` near 65,534 Fibers.

These figures were measured in the `php:8.5-cli` Docker image.

## Forking

A forked child of a `Select` runtime starts clean. `Io\Poll` keeps a poll context in the kernel, which a forked child inherits and, with epoll, shares with its parent. The child never changes that context: it makes one of its own when it first needs one, and the parent goes on watching what it watched. Two hazards remain.

First, until the child has a context of its own, `fclose()` in the child on a stream the parent is watching removes the parent's registration. The parent's wait on that stream is then never woken. A server that forks for each connection and closes the listening socket in the child meets it: the parent's next `Io::readable($server)` never returns. A stream the parent waited on earlier in the same turn is still watched, as that server's listening socket is after an accept. Leave inherited streams open in the child and let its exit close them.

Second, on kqueue, which macOS and BSD use, a descriptor the child opens can take the number of the inherited context's descriptor. The child then closes it when it lets go of that context. The child lets go when it first waits on a stream or first has a socket opened by this package, before that socket is opened. A socket this package opens in the child is therefore safe. A stream the child opens itself before then, such as with `fopen()` or `stream_socket_client()`, can be closed. That holds whether the child was forked in a run or between runs of a runtime that had waited on a stream. Open such a stream afterward, or fork before the runtime first waits on a stream.

A child forked inside a run also inherits every task parked in that run, because PHP copies their Fibers. A wait in the child lets those tasks go on there as well as in the parent, and the child's exit runs their `finally` blocks.

## Deadlock reports

A run deadlocks when no task can run, no timer is set and no stream is watched, so nothing can wake the tasks that wait. A scope's pending deadline counts as a timer. The runtime then cancels the root task, lets everything unwind and throws `Deadlock` from `run()`, in place of whatever the root task ended with.

`Deadlock::$waiting` holds where each task waited, and the message lists the places. A place is the first `file:line` of the task's Fiber outside this package, or its innermost frame when it has none. A call outside a runtime that can never be woken, such as `Condition::wait()` from a script, throws `Deadlock` at once. The runtime can run again after a deadlock.

Under a `VirtualClock`, time stands still while any task waits on a stream. A run whose only hope is a stream that never becomes ready therefore waits for it, as under a real clock.

## `Waiting::wait()` inside a task

`PsrComponents\Clock\Waiting::wait($clock, $seconds)` lets code that may run in a Fiber wait without blocking every Fiber. While `run()` runs, the runtime is the `Scheduler` that `Waiting` hands waits to:

- With a clock that is not a `VirtualClock`, a wait in a task sleeps on the runtime's timers, like `Task::sleep()`, and suspends only that task.
- With a `VirtualClock`, a wait in a task calls that clock's `sleep()`, which moves the clock forward by the whole wait at once. It then lets the other tasks run for one turn. Such waits do not overlap: two tasks that each wait 2 seconds this way move a `FakeClock` 4 seconds, where two `Task::sleep(2)` calls move it 2.
- In a Fiber the runtime does not run, such as one a task started itself, it returns `false` without waiting, as `Waiting` does under any scheduler.
