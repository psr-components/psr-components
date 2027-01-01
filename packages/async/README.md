# psr-components/async

A Fiber runtime for PHP 8.5 with structured concurrency, with no extension to install. Tasks live in scopes: a scope returns only once every task in it has finished, and a failure, a cancellation or a timeout unwinds all of them. It waits on streams with `stream_select()`, or with PHP 8.6's `Io\Poll`, and has its own TCP, Unix and UDP sockets, TLS as client and server, and signals. In [its benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#async) it switches between tasks faster than Revolt, AMPHP and ReactPHP, spawns and joins them faster than AMPHP and ReactPHP, and passes values between them faster than AMPHP.

## Installation

```bash
composer require psr-components/async
```

## Quickstart

```php
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\{Runtime, Scope};

[$user, $orders] = Scope::all([
    fn() => $api->user(7),
    fn() => $api->orders(7),
]);

new Runtime(logger: $logger)->run(function () use ($logger): void {
    $listener = Tcp::listen('127.0.0.1', 8080);

    Scope::open(function (Scope $scope) use ($listener, $logger): void {
        for (;;) {
            $connection = $listener->accept();
            $scope->spawn(static function () use ($connection, $logger): void {
                try {
                    serve($connection);
                } catch (Exception $exception) {
                    $logger->error('A connection failed.', ['exception' => $exception]);
                } finally {
                    $connection->close();
                }
            });
        }
    });
});

$reply = Scope::open(static function (): ?string {
    $connection = Tcp::connect('127.0.0.1', 8080);
    $connection->write("PING\n");

    return $connection->read();
}, timeout: 2.5);
```

The first call needs no runtime: it runs both closures at once, overlapping their waits, and returns their values when both have finished. The second listens on a port and serves each connection in a task of its own, which catches its own failures and closes its connection, so one client cannot stop the server. A real server bounds its connections with a `Semaphore`, catches `FiberLimit` from `spawn()`, which is thrown when the process cannot hold another Fiber, to drop that one connection, and pauses before it accepts again when `accept()` throws `ListenFailed`, which means the process is out of descriptors or memory ([a server's accept loop](docs/scopes.md#a-servers-accept-loop)). The third connects, sends a line and reads the reply, and throws `TimedOut` if all of that has not finished within 2.5 seconds.

## Usage

- **Scopes.** A task starts only through `$scope->spawn()`, `Scope::all()` or `Scope::race()`, so `Scope::open()` returns only when every task started in it has finished, and `Runtime::run()` only when nothing is left. A spawned task starts once the code that spawned it waits; `$scope->spawn($work, eager: true)` starts it inside the call instead and runs it until it first waits, for work whose first step usually finishes at once or should begin at once, such as sending a request ([eager start](docs/scopes.md#structure)). `$task->await()` returns the task's value or rethrows what it threw, and `$task->done` says whether it has finished. Scopes and tasks can be handed to other tasks.
- **Failure.** The first throwable from a scope's body or one of its tasks fails the scope: the rest are canceled, and `open()` waits for them to unwind, then rethrows that throwable unchanged. A throwable raised while the scope unwinds is logged and dropped. A task that must not bring its scope down catches its own exceptions.
- **Cancellation.** `$task->cancel()` cancels a task and everything under it, and `$scope->cancel()` cancels the tasks of a scope but not its body. A canceled task gets `Cancelled` where it waits, and again at every later wait until it has left the canceled scope; a task canceled before it started never runs. `finally` blocks run, and clean-up that has to wait goes in `Scope::shield($body, timeout: 5)`, whose timeout is required. See [scopes and cancellation](docs/scopes.md).
- **Timeouts.** `Scope::open($body, timeout: 2.5)` sets a deadline when the scope opens. When it passes, the scope is canceled, body included, and `open()` throws `TimedOut` once everything has unwound, unless nothing was interrupted. A blocking call is not interrupted: the deadline is enforced where the body and its tasks wait.
- **Groups.** `Scope::all($work, limit: 10)` runs every closure, at most `limit` at once, and returns their values under the keys of the input; a generator is pulled only as slots free up. `Scope::race($work)` returns the value of the first closure to finish, or rethrows its throwable, and cancels the rest. A throwable a loser raises while it unwinds is logged and dropped. Any throwable but `Cancelled` raised while `$work` is still being pulled, after a closure has won with a value, is thrown in place of that value, which takes a generator that waits while it is pulled ([the failure rule](docs/scopes.md#the-failure-rule)). A race ignores keys.
- **Channels.** `new Channel(capacity: 10)`: `send()` waits while the channel is full and `receive()` while it is empty, and with a capacity of 0 every send waits for a receiver. Once it is closed, receivers drain what it holds and then get `ChannelClosed`, where `foreach ($channel as $value)` stops. `Channel::select($a, $b)` waits on several channels and returns `[$key, $value]` for exactly one, `$key` being the argument's position or name, and no other channel loses a value.
- **Condition and Semaphore.** `$condition->wait()` suspends until `wake()` resumes the task that has waited longest, or `wakeAll()` every waiter; a wake with no one waiting is not remembered. `$condition->wait(timeout: 0.5)` returns `false` when half a second passes with no wake, and `true` when woken. The timeout is real time whatever the runtime's clock; it throws nothing and cancels nothing. `new Semaphore(3)` lets at most three tasks into `hold($body)` at once, in arrival order, and `hold()` always gives its permit back.
- **Streams.** `Io::readable($stream)` and `Io::writable($stream)` suspend the task until a read or a write would not block, counting bytes PHP or OpenSSL has already buffered. Readiness is level-triggered: a second wait without a read returns at once. Make the stream non-blocking, and bound the wait with its own `timeout`, which returns `false` when it passes, or with a scope's, which cancels. `Io::readable($stream, timeout: 0)` checks without waiting. `or: $condition` ends the wait with `false` when the condition is woken, which is how another task interrupts a wait. A stream that other code closes while a task waits on it does not wake the task, so cancel the task first. A socket the runtime opens, with `Tcp`, `Unix` or `Udp`, needs no `Io` wait: its own operations wait. [Backends and limits](docs/drivers.md) says which streams can be watched.
- **With no runtime.** A call that can wait, made outside any task (in a script, a php-fpm request or another library's Fiber), runs on a default runtime with the system clock and no logger, and returns once it has finished; `Task::sleep()` there just sleeps. Create a `Runtime` to choose the clock and the logger. Inside a task, `run()` of the same runtime runs `$main` in place, and `run()` of another drives it to the end while the outer runtime waits. `Runtime::running()` says whether the caller is a task of any runtime, nested runs among them. A library uses it to run in place inside a task and to start a run of its own outside one. Code that suspends a task's Fiber itself, such as a Revolt or AMPHP library, fails the task with `ForeignSuspension`.
- **Backends.** The runtime uses `Io\Poll` (`Backend::Poll`) on PHP 8.6 or later except on Windows, and `stream_select()` (`Backend::Select`) everywhere else, and `$runtime->backend` says which. `stream_select()` cannot watch a descriptor numbered 1,024 or higher; `Io\Poll` has no such limit, but under it a forked child must not close a stream its parent is watching, the listening socket of a server that forks for each connection included ([forking](docs/drivers.md#forking)).
- **Blocking calls.** One task runs at a time, and the runtime switches only where a task waits through this package. PDO, curl, `file_get_contents()`, `sleep()` and long computations block every task. Call `Task::pass()` in a long loop to let the others run; it is also where a cancellation reaches the loop.

### Sockets

```php
use PsrComponents\Async\Net\{Certificate, Tcp, TlsClient, TlsServer};
use PsrComponents\Async\Scope;

$tls = new TlsServer(new Certificate('/etc/tls/chain.pem', '/etc/tls/key.pem'));
$listener = Tcp::listen('0.0.0.0', 7443);

Scope::open(function (Scope $scope) use ($listener, $tls, $logger): void {
    for (;;) {
        $connection = $listener->accept();
        $scope->spawn(static function () use ($connection, $tls, $logger): void {
            try {
                $connection->secure($tls, timeout: 10);

                while (($bytes = $connection->read(timeout: 60)) !== null && $bytes !== '') {
                    $connection->write($bytes, timeout: 10);
                }
            } catch (Exception $exception) {
                $logger->error('A connection failed.', ['exception' => $exception]);
            } finally {
                $connection->close();
            }
        });
    }
});

$connection = Tcp::connect(['2001:db8::10', '192.0.2.10'], 7443, new TlsClient('echo.example.com'), timeout: 10);
$connection->write("hello\n");
$reply = $connection->read(timeout: 10);
$connection->close();
```

The server is an echo over TLS: it secures each connection in that connection's own task, so a slow handshake never holds up `accept()`, ends a connection that sends nothing for 60 seconds, since a read whose timeout passes returns `null`, and gives each write 10 seconds, since a peer that stops reading would otherwise hold the task forever. Like the Quickstart's, it serves every connection that arrives: a real server bounds its connections with a `Semaphore`, catches `FiberLimit` from `spawn()` to drop that one connection, and treats `ListenFailed` from `accept()` as the process being out of descriptors or memory, pausing before it accepts again, as [a server's accept loop](docs/scopes.md#a-servers-accept-loop) does. A read returns `''` at the end of the stream and throws `ConnectionLost` when the peer resets the connection, and `close()` from any task ends every operation waiting on the connection with `SocketClosed`. The client tries both addresses as RFC 8305 says, verifies that the certificate is for `echo.example.com`, and bounds the connect and the handshake by one timeout. Addresses are IP addresses: resolve a host name with `psr-components/dns` first. One task may read while another writes, and a second read or write waits its turn, so whole writes never interleave. `writeSome()` writes what the connection takes now and returns how many bytes it took, for a protocol that keeps its own queue; when it takes less than it was handed, the next write must begin with the bytes it did not take, and nothing after them is sent until they are. Over TLS an empty read is not proof that the peer finished, so a protocol carries its own length or terminator. `Unix::connect()` and `Unix::listen()` take a path, `Udp` sends and receives datagrams, and `Signals` waits for a signal such as `SIGTERM`. [Sockets](docs/sockets.md) covers timeouts, cancellation, several addresses, TLS as client and server, UDP, signals, and the limits.

### Logging

Pass a PSR-3 logger to `Runtime`. The context keys are public API:

| Level     | Message                                                                                         | Context                           |
| --------- | ----------------------------------------------------------------------------------------------- | --------------------------------- |
| `debug`   | `The async runtime uses the {backend} backend.`                                                 | `backend`: `poll` or `select`     |
| `warning` | `A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.` | `seconds` (float), `file`, `line` |
| `warning` | `A scope dropped {class} while it unwound: {message}`                                           | `class`, `message`, `exception`   |

The first record is written once per `Runtime`, at its first `run()`: before the closure runs, or, when that run starts inside a task, by the outermost loop once the outermost task around that run has switched out. A task is timed in real time each time it is resumed, against `stall` (0.1 seconds by default), only when a logger is set; a run started inside a task times nothing, since the outer task's time counts it. A task spawned with `eager: true` runs until its first wait inside its spawner's run, so that time counts toward the spawner's; when that first stretch alone passes `stall`, a second record, written after the spawner's, names the eager task. Eager tasks started inside that first stretch are timed the same way, each over its own first stretch and the ones nested in it, and their records follow the spawner's innermost first. The two warnings are written by the loop once the task has switched out, never from inside a task; a run started inside a task hands its warnings to the outermost loop to write. Whatever the logger throws is ignored.

## Testing

```php
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\{Runtime, Scope, Task};
use PsrComponents\Clock\Testing\FakeClock;

$clock = new FakeClock('2026-01-01 09:00:00');

new Runtime($clock)->run(function (): void {
    Scope::open(function (Scope $scope): void {
        $scope->spawn(fn() => Task::sleep(3));
        Task::sleep(1);
    });

    expect(fn() => Scope::open(fn() => Task::sleep(60), timeout: 5))->toThrow(TimedOut::class);
});

expect($clock->now()->format('H:i:s'))->toBe('09:00:08');
$clock->assertSlept(60, times: 1);
```

With a `FakeClock`, or any PSR-20 clock that implements `VirtualClock`, time is virtual: when no task can run, the runtime moves the clock to the next timer instead of sleeping, so sleeps overlap as they would on a real clock and no real time passes. Every `Task::sleep()` is recorded for `assertSlept()`, including one a timeout cut short. Virtual time stands still while a task waits on a stream, so test timing against channels, `Loopback` connections and other in-memory collaborators, not sockets. A `Condition::wait()` with a timeout does not hold virtual time still: while every task is blocked the clock jumps to the next sleep or scope deadline, and the wait's own timeout passes in real time once none is left.

`Loopback::pair()` gives two `Connection`s joined in memory, with no descriptor, for testing a protocol end to end. Their timeouts run on the runtime's clock, so under a `FakeClock` they pass without real time. A write waits while the other end holds `$buffer` unread bytes (64 KiB by default), and closing an end with bytes still unread resets the other, as TCP does.

```php
use PsrComponents\Async\Testing\Loopback;

new Runtime(new FakeClock())->run(function (): void {
    [$client, $server] = Loopback::pair();

    expect($server->read(timeout: 30))->toBeNull();
});
```

## Errors

| Exception           | Thrown when                                                                                                                                                                                                                                                                                                    |
| ------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Cancelled`         | a task waits inside a canceled scope, or awaits a task that was canceled                                                                                                                                                                                                                                       |
| `TimedOut`          | a scope's `timeout` interrupted its work, or a connection's `write`, a connect or a TLS handshake ran past its own timeout; carries `seconds`, `operation`, which is `scope`, `write`, `connect` or `handshake`, and for a connect `answers`, each address tried with its answer or `null` for none yet        |
| `ChannelClosed`     | a send meets a closed channel, or a receive a closed and empty one; `sending` says which                                                                                                                                                                                                                       |
| `ScopeClosed`       | `spawn()` on a scope that has returned                                                                                                                                                                                                                                                                         |
| `Deadlock`          | every task waits and nothing can wake any of them; `waiting` names where                                                                                                                                                                                                                                       |
| `ForeignSuspension` | code in a task suspended its Fiber itself; `taskFile` and `taskLine` name the task's closure                                                                                                                                                                                                                   |
| `DescriptorLimit`   | `stream_select()` is given a descriptor numbered 1,024 or higher, by `Io` or by the first operation on a socket that has to wait; `limit` holds that bound                                                                                                                                                     |
| `FiberLimit`        | `spawn()`, `Scope::all()`, `Scope::race()` or `run()` would start a task and the process cannot hold another Fiber; `fibers` counts the Fibers in use and the tasks waiting to start                                                                                                                           |
| `InvalidOption`     | an argument is out of range or unusable; `option` names it                                                                                                                                                                                                                                                     |
| `SocketClosed`      | an operation meets a closed socket, or the socket is closed while the operation waits on it                                                                                                                                                                                                                    |
| `ConnectionLost`    | the peer reset the connection or went away, or a write was cut short by a timeout or a cancellation; `remote` names the peer and `cut` says which                                                                                                                                                              |
| `ConnectFailed`     | no address given accepted a connection, or the system refused a UDP connect; carries `port` (`null` for a Unix path) and `answers`, what each address tried answered                                                                                                                             |
| `PeerUnreachable`   | the system or the network reports that the peer of a UDP socket cannot be reached, from `send()`, `receive()` or `receiveFrom()`; carries `address`, `port` and `reason`, the system's words, or from a first receive or one without ext-sockets a sentence saying which error is not known; the socket stays usable |
| `ListenFailed`      | an address cannot be bound, or `accept()` failed because the process is out of descriptors or memory, which a later `accept()` can recover from; carries `address`                                                                                                                                             |
| `TlsFailed`         | a TLS handshake failed, and the connection is closed: the certificate, the name, no version or suite in common, the peer's alert, or a peer that ended or reset the connection during it; carries `peer`, `reason`, the words its message quotes, and `legacy`, true when older TLS 1.2 suites may get through |
| `MissingExtension`  | a `Certificate` is made or a connection secured without ext-openssl, or `Signals` is made without ext-pcntl; carries `extension` (`openssl` or `pcntl`)                                                                                                                                                        |

`Cancelled` extends `Error`, so `catch (Exception)` lets it through. `InvalidOption` extends `InvalidArgumentException`, `ScopeClosed` and `ForeignSuspension` extend `LogicException`, and the rest extend `RuntimeException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/async/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
