@verbatim
## psr-components/async

**Structured concurrency for PHP 8.5, on Fibers, with no extension to install.** Tasks run in scopes: a scope returns only when every task in it has finished, and a failure, a cancellation, or a timeout unwinds them all. The package also has channels, TCP, Unix and UDP sockets, TLS as client and server, and signals.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Async\{Scope, Task};

[$one, $two] = Scope::all([
    function (): string {
        Task::sleep(1);

        return 'one';
    },
    function (): string {
        Task::sleep(1);

        return 'two';
    },
]);
</code-snippet>

Both closures sleep at the same time, so `Scope::all()` returns both values after one second. It needs no runtime.

Real work waits on the network instead. A socket of this package, a request of [psr-components/http-client](https://github.com/psr-components/http-client), and a lookup of [psr-components/dns](https://github.com/psr-components/dns) each suspend only their own task.

### Usage

#### Serve connections

<code-snippet name="Serve connections" lang="php">
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;

$listener = Tcp::listen('127.0.0.1', 8080);

Scope::open(function (Scope $scope) use ($listener): void {
    for (;;) {
        $connection = $listener->accept();

        $scope->spawn(static function () use ($connection): void {
            try {
                while (($bytes = $connection->read()) !== null && $bytes !== '') {
                    $connection->write($bytes);
                }
            } catch (Exception $exception) {
                error_log($exception->getMessage());
            } finally {
                $connection->close();
            }
        });
    }
});
</code-snippet>

This echo server serves each connection in its own task. The task catches its own failures and closes its connection, so one client cannot stop the server. A real server also bounds its connections and handles `FiberLimit` and `ListenFailed`, as [a server's accept loop](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#a-servers-accept-loop) does.

#### Give work a deadline

<code-snippet name="Give work a deadline" lang="php">
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;

try {
    $reply = Scope::open(static function (): ?string {
        $connection = Tcp::connect('127.0.0.1', 8080);
        $connection->write("PING\n");

        return $connection->read();
    }, timeout: 2.5);
} catch (TimedOut) {
    $reply = null;
}
</code-snippet>

The deadline covers the connect, the write, and the read together. When it passes, the scope cancels its work and `open()` throws `TimedOut`. See [timeouts](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#timeouts) and [cancellation](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#cancellation).

#### Pass values between tasks

<code-snippet name="Pass values between tasks" lang="php">
use PsrComponents\Async\{Channel, Scope};

$jobs = new Channel(capacity: 2);

Scope::open(function (Scope $scope) use ($jobs): void {
    foreach ([1, 2, 3] as $worker) {
        $scope->spawn(function () use ($jobs, $worker): void {
            foreach ($jobs as $job) {
                echo "worker {$worker}: {$job}\n";
            }
        });
    }

    foreach (['a', 'b', 'c', 'd', 'e'] as $job) {
        $jobs->send($job);
    }

    $jobs->close();
});
</code-snippet>

Three workers read from one channel. `send()` waits while the channel is full, and each `foreach` stops when the channel is closed and empty. See [channels](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/coordination.md#channels).

#### Secure a connection

<code-snippet name="Secure a connection" lang="php">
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
</code-snippet>

- The server secures each connection in that connection's own task, so a slow handshake never holds up `accept()`. Like the Quickstart's server, it needs [a server's accept loop](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#a-servers-accept-loop) to be a real server.
- A read returns `null` when its timeout passes and `''` at the end of the stream. Over TLS an empty read is not proof that the peer finished, so a protocol carries its own length or terminator.
- Give each write a timeout: a peer that stops reading otherwise holds the task forever.
- The client tries both addresses as RFC 8305 says, verifies that the certificate is for `echo.example.com`, and bounds the connect and the handshake by one timeout. Addresses are IP addresses: resolve a host name with `psr-components/dns` first.

[Sockets](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/sockets.md) covers closing, use from several tasks, `writeSome()` for a protocol that keeps its own queue, TLS, UDP, signals, and the limits.

#### The API at a glance

| To                                          | Use                                                                   | More                                              |
| ------------------------------------------- | --------------------------------------------------------------------- | ------------------------------------------------- |
| run closures at once and get every value    | `Scope::all($work, limit: 10)`                                        | [Groups](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/coordination.md#groups)             |
| take the first result and cancel the rest   | `Scope::race($work)`                                                  | [Groups](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/coordination.md#groups)             |
| start a task and keep its handle            | `$scope->spawn($work)`, then `$task->await()` or `$task->cancel()`    | [Structure](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#structure)             |
| give work a deadline                        | `Scope::open($body, timeout: 2.5)`                                    | [Timeouts](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#timeouts)               |
| finish clean-up in a canceled task          | `Scope::shield($body, timeout: 5)`                                    | [Cancellation](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/scopes.md#cancellation)       |
| pass values between tasks                   | `Channel`, with `send()`, `receive()`, and `Channel::select()`        | [Channels](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/coordination.md#channels)         |
| let at most three tasks in at once          | `new Semaphore(3)->hold($body)`                                       | [Semaphores](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/coordination.md#semaphores)     |
| wait until another task says so             | `Condition`, with `wait()`, `wake()`, and `wakeAll()`                 | [Conditions](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/coordination.md#conditions)     |
| sleep, or let the other tasks run           | `Task::sleep($seconds)` and `Task::pass()`                            | [Blocking calls](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/runtime.md#blocking-calls)  |
| wait on a non-blocking stream of your own   | `Io::readable($stream)` and `Io::writable($stream)`                   | [Readiness](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/backends.md#readiness)           |
| connect, listen, and send datagrams         | `Tcp`, `Unix`, and `Udp`, with `TlsClient` and `TlsServer`            | [Sockets](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/sockets.md)                        |
| wait for a signal such as `SIGTERM`         | `Signals`                                                             | [Signals](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/sockets.md#signals)                |
| choose the clock and the logger             | `new Runtime($clock, logger: $logger)->run($main)`                    | [Runtimes](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/runtime.md)                       |

#### Before you build on it

- **One task runs at a time.** The runtime switches tasks only where a task waits through this package. PDO, curl, `file_get_contents()`, `sleep()`, and long computations block every task. See [blocking calls](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/runtime.md#blocking-calls).
- **Other schedulers do not mix in.** Code that suspends a task's Fiber itself, such as a Revolt or AMPHP library, fails the task with `ForeignSuspension`.
- **`stream_select()` has a limit.** On PHP 8.5, and on Windows, the runtime cannot watch a descriptor numbered 1,024 or higher. PHP 8.6 uses `Io\Poll`, which has no such limit. See [backends and limits](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/backends.md).
- **A cancellation is an `Error`.** `Cancelled` extends `Error`, so `catch (Exception)` lets it through.

### Testing

<code-snippet name="Testing with FakeClock" lang="php">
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
</code-snippet>

With a `FakeClock`, or any PSR-20 clock that implements `VirtualClock`, time is virtual. When no task can run, the runtime moves the clock to the next timer instead of sleeping, so sleeps overlap and no real time passes.

- Every `Task::sleep()` is recorded for `assertSlept()`, including one a timeout cut short.
- Virtual time stands still while a task waits on a stream. Test timing against channels, `Loopback` connections and other in-memory collaborators, not sockets.
- A `Condition::wait()` with a timeout does not hold virtual time still. While every task is blocked, the clock jumps to the next sleep or scope deadline, and the wait's own timeout passes in real time when none is left.

`Loopback::pair()` returns two `Connection`s joined in memory, with no descriptor, to test a protocol end to end. Their timeouts run on the runtime's clock, so under a `FakeClock` they pass without real time. A write waits while the other end holds `$buffer` unread bytes (64 KiB by default). Closing an end with bytes still unread resets the other end, as TCP does.

<code-snippet name="Testing with FakeClock" lang="php">
use PsrComponents\Async\Testing\Loopback;

new Runtime(new FakeClock())->run(function (): void {
    [$client, $server] = Loopback::pair();

    expect($server->read(timeout: 30))->toBeNull();
});
</code-snippet>

### Best practices

- Catch the specific exceptions in `PsrComponents\Async\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
