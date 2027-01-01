# Backends and limits

The runtime waits on streams and timers through one of two drivers, picked when a `Runtime` is created. This page covers how it picks, how readiness works on both, how sockets wait, how many tasks a process can hold, forking, deadlock reports, and `Waiting::wait()` inside a task.

## Choosing a driver

| `Backend` | Waits with          | Used                                   |
| --------- | ------------------- | -------------------------------------- |
| `Poll`    | PHP 8.6's `Io\Poll` | on PHP 8.6 or later, except on Windows |
| `Select`  | `stream_select()`   | everywhere else                        |

`$runtime->backend` says which one a runtime uses, and a logger hears it once, at `debug`, at the runtime's first `run()`. There is no setting to choose. `Backend::Extension` is reserved for a C extension and is never picked in this release. Apart from speed, the descriptor limit, how soon a closed stream is noticed, what is thrown when the kernel refuses a stream and the forking rules below, a program sees no difference between the two.

## The 1,024-descriptor limit of `stream_select()`

`stream_select()` is built on `select()`, whose descriptor sets hold descriptors 0 to 1,023. Waiting on a stream whose descriptor is 1,024 or higher throws `DescriptorLimit` from the `Io` call. A socket of this package throws it from its first operation that has to wait, and an operation that does not wait, because its peer is ready or its timeout is 0, still works. A process that keeps more than about a thousand files and sockets open needs PHP 8.6, where `Io\Poll` has no such limit.

## Readiness

Readiness is level-triggered on both drivers. `Io::readable()` returns whenever a read would not block: data, the end of the stream, a remote close, or an error. Bytes PHP or OpenSSL has already buffered count, as they do for `stream_select()`. Waiting again without reading returns again at once. Several tasks may wait on one stream and direction, and all of them wake.

`Io::readable()` and `Io::writable()` return `true` when the stream is ready. A `timeout` in seconds bounds the wait: it returns `false` when the timeout passes first, and cancels nothing, where a scope's timeout cancels the scope. The timeout is real time, also under a virtual clock, which stands still while a task waits on a stream. A stream that is ready when its timeout falls due counts as ready, so `Io::readable($stream, timeout: 0)` checks without waiting. `or: $condition` ends the wait with `false` when another task wakes the condition; as with every `Condition`, a wake before the wait began is not seen.

What `Io` accepts:

- A socket or a pipe is watched until it is ready.
- A regular file, `php://temp` and a device that cannot be polled, such as `/dev/null`, are ready at once for reading and writing on both drivers, as `select()` reports them.
- A stream that cannot be watched for readiness at all, such as `php://memory` or a directory handle, throws `InvalidOption` naming `stream`.
- Anything that is not an open stream, a closed one included, throws `InvalidOption` naming `stream` at once, in the calling task, and every other task goes on waiting.

On `Io\Poll`, the kernel can refuse to watch a socket or a pipe, as Linux does at its limit on epoll watches for one user (`fs.epoll.max_user_watches`). `Io::readable()` or `Io::writable()` then throws PHP's own `Io\Poll\FailedHandleAddException`, unchanged, in the calling task, and every other task goes on waiting. A wait that the kernel fails, other than one a signal interrupts, is a failure of the loop: the run is [torn down](scopes.md#when-a-run-is-torn-down), and `run()` throws PHP's `Io\Poll\FailedPollWaitException`.

A stream that other code closes while a task waits on it does not wake the task, on either driver. Cancel the task, then close the stream. A socket of this package is the exception: its `close()` ends every operation waiting on it with `SocketClosed`, in whichever runtime the task parked ([closing](sockets.md#closing)). If nothing else can wake anything, the run ends with `Deadlock` naming that task: at once on `stream_select()`, and within about a second on `Io\Poll`, which looks for closed streams after a second of waiting with nothing ready. A run ends, by any path, with no stream watched.

## Sockets and the operation seam

The [sockets](sockets.md) do not wait through `Io`. Each driver hands out an implementation of socket operations beside its readiness calls, and that implementation does what a socket asks of the system: connect, listen, bind, accept, read, write, peek, send, receive, the TLS handshake, and close. Both PHP drivers share one, which makes the stream call and, when the system says it would block, waits through the loop of the task that asked and tries again. One that completes operations itself, as a C extension could, implements the same calls. The rules that do not depend on how an operation is done live in the socket instead: one operation in each direction, a close that wakes every waiter, a write cut short, and `timeout: 0`. An operation asked with a timeout of 0 must return without suspending, since a zero-timeout `send()` or `receive()` of a `Udp` socket only checks that the turn is free and does not take it. A wait may carry a promise that the system has just said it would block and nothing is buffered. That promise is about reading: a write wait carries it too, also while OpenSSL holds a record it has taken, so an implementation must not read it on a write wait. On a connected datagram socket `send()` is handed the peer's endpoint only so that a refusal can be keyed by it, and an implementation must not address the datagram with it. An implementation reports an error the system reports on a connected datagram socket, found by a receive, as `PeerUnreachable`.

Beside the readiness calls each driver answers one question without waiting: whether a read of a stream would not block now, because data or an error is there. It wakes no waiter and leaves every watch as it was. At its first receive, and at every receive without ext-sockets, a receive on a connected datagram socket asks it before a read that no word from the driver came before, at `timeout: 0` and in the last look when its timeout passes, so it reads only once the system has said there is something to read, and a read that then gives nothing is a report. `stream_select()` cannot be asked about a descriptor numbered 1,024 or higher; that receive then reads without asking, so a zero-timeout receive still works there ([the descriptor limit](#the-1024-descriptor-limit-of-stream_select)).

A socket keeps the implementation that opened it for its whole life, and each operation waits on the runtime of the task that asks. A socket therefore belongs to no runtime: a connection opened in one run serves a task of the next, or of a nested run, and its state goes with it.

On `Io\Poll` a socket's wait is registered level-triggered, as `Io::readable()`'s is. A wait that follows an empty read, or a write the system took nothing of, skips the look for bytes OpenSSL has already decrypted, since that read has just shown there are none. Registering each socket once, edge-triggered, was measured too and not kept: on macOS a gated benchmark rose by more than the spread between runs ([the measurements](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#async)).

## How many tasks

A waiting task holds a Fiber, and each costs about 18 KB of `memory_limit`, PHP's 16 KB Fiber VM stack plus the task. At the default `memory_limit` of 128M, PHP's own memory-limit fatal error comes first, near 7,000 waiting tasks. Size `memory_limit` as what the program needs without them plus 18 KB for each task that waits at the same time: 10,000 tasks take about 180 MB more, and 100,000 about 1.8 GB. When tasks end, the runtime keeps up to 512 of their Fibers for the next tasks, about 16 KB each, so a process that has had 512 tasks or more at once holds about 8 MB more for as long as it runs.

On Linux, each Fiber's C stack is a separate memory mapping, and the kernel's `vm.max_map_count` limits how many mappings a process may hold. Past that, PHP dies of an allocator fatal error, at about 130,500 Fibers when the limit is 262,144. The runtime caps the Fibers alive in the process at 7/16 of `vm.max_map_count`: 114,688 Fibers at Docker Desktop's 262,144, and 28,669 at the kernel's classic default of 65,530. A task counts from the moment it is spawned, since it takes a Fiber when it starts, and a Fiber the runtime keeps for reuse is room for the next task. The runtime reads the limit once per process, when the Fibers alive and the tasks waiting to start first number 4,096. Where it cannot be read, on macOS and Windows, there is no cap.

At the cap, `$scope->spawn()` throws `FiberLimit` to its caller and starts nothing. The scope is not failed and no other task is disturbed, so the caller can catch it and drop that one piece of work. `Scope::all()` and `Scope::race()` cancel the tasks they had already spawned, wait for them to unwind and throw `FiberLimit` to their caller. `Runtime::run()`, and a call made outside any runtime, throws it when its own first task cannot start. `FiberLimit::$fibers` counts the Fibers in use and the tasks waiting to start.

The cap cannot foresee PHP itself failing to allocate a Fiber's stack, which happens when the process runs out of address space, and wherever there is no cap. That failure arrives later, when the task would start: the task fails with `FiberLimit`, which fails its scope like any other throwable.

A server should not lean on the cap to shed load. Bound the connections it serves at once with a `Semaphore`, and catch `FiberLimit` from `spawn()` to drop one connection if the cap is reached anyway, as [a server's accept loop](scopes.md#a-servers-accept-loop) does.

Two settings move the limit:

- Raise `vm.max_map_count`, with `sysctl -w vm.max_map_count=262144` or higher, on the host when the program runs in a container.
- Lower `fiber.stack_size`. Each Fiber reserves that much address space for its C stack, so a large value runs out of address space before mappings: with `fiber.stack_size=4G`, a task that would start fails with `FiberLimit` near 65,534 Fibers.

These figures were measured in the `php:8.5-cli` Docker image.

## Forking

`stream_select()` keeps no state in the kernel, so a forked child of a `Select` runtime starts clean. `Io\Poll` keeps a poll context in the kernel, which a forked child inherits and, with epoll, shares with its parent. The child never changes that context. It makes one of its own when it first needs one, and lets go of what it inherited, then, at exit, or when a socket is first opened for it, without touching it, so the parent goes on watching what it watched. A child forked inside a run while streams are watched makes its own when the turn in which it was forked ends, which is once every task that was ready to run in it has suspended or finished, or sooner when a task in the child waits on a stream that was not being watched at the fork.

Two hazards remain. Until the child has a context of its own, `fclose()` in the child on a stream the parent is watching removes the parent's registration, and the parent's wait on that stream is never woken. The usual way to meet it is a server that forks for each connection and closes the listening socket in the child at once: the parent's next `Io::readable($server)` never returns. Watching includes a stream the parent waited on earlier in the same turn, as that server did before it accepted, because the runtime leaves a stream registered until the turn ends. Leave inherited streams open in the child and let its exit close them.

The second is PHP's own, on kqueue, which macOS and BSD use: a child does not inherit the descriptor of a poll context, so a descriptor the child opens can take that descriptor's number, and letting go of the inherited context then closes it. A socket this package opens in a forked child is safe, because the child lets go of every context it inherited when it first waits on a stream or first has a socket opened here, before that socket is opened. A stream the child opens for itself before either, such as with `fopen()` or `stream_socket_client()`, can still take the inherited number and be closed, whether the child was forked in a run or between runs of a runtime that had waited on a stream. Open such a stream afterward, or fork before the runtime first waits on a stream.

A child forked inside a run also inherits every task parked in that run, because PHP copies their Fibers: a wait in the child lets those tasks go on there as well as in the parent, and the child's exit runs their `finally` blocks.

## Deadlock reports

When no task can run, no timer is set and no stream is watched, nothing can wake the tasks that wait. A scope's pending deadline counts as a timer. The runtime then records where each task waits, as the first `file:line` of its Fiber outside this package, or its innermost frame when it has none, cancels the root task, lets everything unwind and throws `Deadlock` from `run()`, in place of whatever the root ended with. `Deadlock::$waiting` holds the places, and the message lists them. A call outside a runtime that can never be woken, such as `Condition::wait()` from a script, throws `Deadlock` at once. The runtime can run again after a deadlock.

Under a `VirtualClock`, time stands still while any task waits on a stream, so a run whose only hope is a stream that never becomes ready waits for it, as it would under a real clock.

## `Waiting::wait()` inside a task

`PsrComponents\Clock\Waiting::wait($clock, $seconds)` is how code that may run in a Fiber waits without blocking every Fiber. While `run()` runs, the runtime is the `Scheduler` that `Waiting` hands waits to:

- With a clock that is not a `VirtualClock`, a wait in a task sleeps on the runtime's timers, like `Task::sleep()`, and suspends only that task.
- With a `VirtualClock`, a wait in a task calls that clock's `sleep()`, which moves it forward by the whole wait at once, then lets the other tasks run for one turn. Such waits do not overlap: two tasks that each wait 2 seconds this way move a `FakeClock` 4 seconds, where two `Task::sleep(2)` calls move it 2.
- In a Fiber the runtime does not run, such as one a task started itself, it returns `false` without waiting, as `Waiting` does under any scheduler.
