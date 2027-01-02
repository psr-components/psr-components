# Sockets

The runtime has TCP and Unix connections and listeners, TLS as a client and as a server, UDP sockets, and signals. Each wait suspends only the calling task. A failure of the system throws one of the package's exceptions, never a PHP warning. Every call also works outside a runtime.

## Connections

`Net\Connection` is a stream of bytes over TCP, Unix or TLS, or one end of the in-memory [`Loopback`](../README.md#testing) pair.

- `read(int $limit = 65_536, float|int|null $timeout = null): ?string` waits for at least one byte and returns at most `$limit` bytes. Over TLS it returns at most one TLS record, 16 KiB.
- `write(string $bytes, float|int|null $timeout = null): void` returns once the system has taken every byte.
- `writeSome(string $bytes, float|int|null $timeout = null): int` writes as many leading bytes as the connection takes now and returns how many.
- `close(): void` may be called from any task, any number of times.
- `$local` and `$remote` [name](#names) the two ends. `$tls` is `null` until the connection is [secured](#securing-a-connection).

A read tells three endings apart, and every later read gives the same one:

- `''` is the end of the stream: the peer finished. Over TLS this is [not proof](#reading-and-writing-over-tls).
- `ConnectionLost` means that the peer reset the connection or went away.
- `SocketClosed` means that this program closed the connection.

A write that finds the peer gone throws `ConnectionLost`, and so does every later write. Reads still return what the peer sent before it left, except over TLS on [OpenSSL 4](#reading-and-writing-over-tls).

A timeout is in seconds. On a real socket it is real time, also under a virtual clock ([limits](#limits)). A negative timeout throws `InvalidOption`. With `timeout: 0` an operation never suspends, so `Cancelled` does not reach the task there.

| Method | The timeout passes | `timeout: 0` |
| --- | --- | --- |
| `read()` | returns `null`, and bytes that arrive later go to the next read | returns `null` when nothing has arrived |
| `write()` | throws `TimedOut` with `$operation` set to `write` | throws `TimedOut` when the system takes nothing |
| `writeSome()` | returns `0` | returns `0` when the connection takes nothing at once |

With any other timeout, an operation that never has to wait still lets other tasks run now and then.

`writeSome()` is for a protocol that keeps its own queue of bytes to send, such as HTTP/2:

```php
while ($queue !== '') {
    $taken = $connection->writeSome($queue, timeout: 5);

    if ($taken === 0) {
        break;
    }

    $queue = substr($queue, $taken);
}
```

- It waits only while the connection takes nothing, and returns once the connection has taken a byte.
- It returns `0` for an empty string.
- One call hands the connection the owed bytes, if any, and at most the next 256 KiB.
- A call that wrote the owed bytes and then found the connection lost returns its count, and the next call throws `ConnectionLost`.

When a call counts less than it handed the connection, `0` included, the first 16 KiB it did not count are owed:

- The next `write()` or `writeSome()` on that connection, from any task, must begin with the owed bytes. Otherwise it throws `InvalidOption` with `$option` set to `bytes` and changes nothing.
- Nothing after the owed bytes is sent until a call counts them.
- A call that tried no write owes nothing: an empty string, a write turn that another task holds at `timeout: 0`, or a timeout during the wait for the turn. An empty write is never refused.
- A call that throws after it tried a write owes what it did not count.
- The rule holds on every connection, `Loopback` included, so a test in memory catches a caller that breaks it.

### One operation in each direction

One task may read while another writes. A second read waits its turn, in the order of asking, and so does a second write. Whole writes from different tasks therefore never interleave, and tasks need no lock of their own.

The wait for a turn counts toward the timeout. A timeout that passes there ends the operation as [any timeout](#connections) does, and the next in line is served. With `timeout: 0`, an operation ends that way at once while another task holds the turn or waits for it.

### Cancellation and a write cut short

Every operation that waits is a point where `Cancelled` reaches its task. A canceled read loses nothing: the bytes go to the next read.

A `write()` that is canceled or times out after part of its bytes went out, also with `timeout: 0`, is cut short. Every later write, `writeSome()` included, then throws `ConnectionLost` with `$cut` set to `true`. Reads still work.

- A write that stops before its first byte, also during the wait for its turn, leaves the connection as it was.
- A write over TLS is [cut sooner](#reading-and-writing-over-tls).
- `writeSome()` is never cut short: a timeout or a cancellation leaves the connection working.

### Closing

`close()` ends every operation that waits on the connection, also one that waits for its turn, with `SocketClosed`. Every later operation throws it too. A garbage-collected connection closes.

A socket belongs to no runtime: a connection opened in one run works in the next or in a nested one. A close from any runtime ends a read parked in another.

### A peer that vanishes

A peer can vanish with no reset: its machine loses power or network, or, on macOS, it aborts while this end's receive window is closed. A read with no timeout then waits until the connection is closed or the task is canceled.

Give the read a timeout, or the protocol a heartbeat, as this reader does:

```php
use PsrComponents\Async\Exceptions\ConnectionLost;

$missed = 0;

try {
    while (($bytes = $connection->read(timeout: 30)) !== '') {
        if ($bytes === null) {
            if (++$missed === 3) {
                break;
            }

            $connection->write("PING\n", timeout: 5);

            continue;
        }

        $missed = 0;
        $handle($bytes);
    }
} catch (ConnectionLost $lost) {
    $logger->info('The peer went away.', ['remote' => $lost->remote]);
} finally {
    $connection->close();
}
```

## Connecting

`Tcp::connect(string|array $address, int $port, ?TlsClient $tls = null, float|int|null $timeout = null)` and `Unix::connect(string $path, float|int|null $timeout = null)` return a `Connection`.

- An address is an IP address. An IPv6 address may carry a zone, which a link-local address needs: `fe80::1%en0`.
- A host name throws `InvalidOption`. Resolve it with `psr-components/dns` first.
- A port is from 1 to 65,535.
- A Unix path is 1 to 103 bytes with no NUL byte.

| Outcome | Exception | `$answers` maps |
| --- | --- | --- |
| No address answers: it refuses or cannot be reached | `ConnectFailed`, whose `$port` is `null` for a Unix path | each address tried to what the system answered |
| The timeout passes | `TimedOut` with `$operation` set to `connect` | each address whose attempt started, or the Unix path, in order, to the answer, or to `null` for none yet |

The keys of `$answers` are the addresses as the caller gave them.

With `timeout: 0`, a connect that needs no wait returns its connection, as a Unix connect always does. Any other throws `TimedOut` at once. A canceled connect closes what it opened.

### Several addresses

Given a list, `Tcp::connect()` makes the connection attempts of RFC 8305:

- It tries the addresses in the order given, each 250 ms after the one before, or at once when that one fails.
- The first to connect wins, and every other attempt is closed.
- The caller sorts the addresses and interleaves the two families. `psr-components/dns` returns them in that order.
- The list may have keys or gaps, as `array_unique()` leaves it. An empty list, or a member that is not a string, throws `InvalidOption`.
- An address listed twice has one entry in `$answers`, in the place of its first attempt, with the answer of its later one.
- With `timeout: 0`, each address is tried once, at once and in order, so `TimedOut::$answers` names every address.

One timeout bounds every attempt and, with `$tls`, the handshake, which runs on the winning connection only:

```php
use PsrComponents\Async\Net\{Tcp, TlsClient};

$addresses = ['2001:db8::10', '192.0.2.10'];
$connection = Tcp::connect($addresses, 443, new TlsClient('example.com', alpn: ['h2', 'http/1.1']), timeout: 10);
```

### Names

`$local` and `$remote` are what the system reports: `127.0.0.1:8443`, `[::1]:8443` or a path.

- They carry no IPv6 zone: a connection to `fe80::1%en0` reports `[fe80::1]:8443`. Keep the zone to dial that address again.
- An end of a Unix connection that has no name reads `''`: a client's `$local`, and an accepted connection's `$remote` unless its client bound a path, which most do not.

## Listening

`Tcp::listen(string $host, int $port, int $backlog = 4_096, bool $reusePort = false)` and `Unix::listen(string $path, int $backlog = 4_096)` return a `Listener`.

- `$host` is an IP address. `0.0.0.0` or `::` means every address of a family.
- Port 0 lets the system choose. `$listener->port` is the port, `null` on a Unix listener, and `$listener->local` is the address.
- An IPv6 listener accepts IPv6 only, on every system. Listen twice to serve both families.
- `$backlog` is at least 1.
- A port that another socket holds throws `ListenFailed`, which names the address. Listeners that all set `$reusePort` share a port.

`accept(float|int|null $timeout = null): ?Connection` returns the next connection.

- It returns `null` when the timeout passes. With `timeout: 0` it takes a connection only if one is waiting.
- Accepts are served in the order they asked. An accept that is canceled or times out loses no connection.
- It skips a connection that is gone before it is taken, and waits again.
- `ListenFailed` means that the process is out of file descriptors or memory. The listener still works: close connections that are no longer needed, or wait a moment, then accept again.
- `close()` ends a waiting accept with `SocketClosed`, which is how another task stops an accept loop.

[A server's accept loop](scopes.md#a-servers-accept-loop) is the full loop. Secure each accepted connection in that connection's own task, so that a slow handshake never holds up `accept()`.

### Unix listeners

A Unix listener makes the file at its path.

- A file already there throws `ListenFailed` and is never replaced, also the socket of a server that did not clean up. Remove it if no server uses it, or choose another path.
- `close()` removes the file only in the process that made the listener, and only while the file is still that socket.
- A relative path means the working directory at `listen()`, also when the directory has changed by `close()`. A path is always a path, whatever it looks like.
- On a thread-safe build of PHP, give an absolute path if the program calls `chdir()`. The system binds a relative path in the directory the process started in, and `close()` then removes nothing.

The client chose an accepted connection's [`$remote`](#names), so it identifies nobody and may hold any byte but NUL. Escape it before you log it, as the message of a `ConnectionLost` does: each byte outside printable ASCII becomes `\xNN`.

### Forking

A forked child inherits its parent's sockets.

- Both processes may accept on one listener. A child that closes or exits leaves a Unix listener's file for the parent.
- Using one connection from both processes is undefined.
- A child that exits with an inherited TLS connection sends `close_notify`: the peer reads `''` at once, and the parent's writes return but never reach the peer.

Fork before opening connections. On `Io\Poll` the [forking rules](backends.md#forking) apply as well.

## TLS

TLS runs over TCP only and needs ext-openssl: without it, `secure()` and a `Certificate` throw `MissingExtension`.

- It offers TLS 1.2 and 1.3, with compression off.
- On TLS 1.2 it offers only ECDHE with AES-GCM or ChaCha20-Poly1305.
- A `TlsClient` made with `legacy: true` also offers the older TLS 1.2 suites that some servers, such as Windows Server 2012, still offer alone. They are ECDHE with AES-CBC, DHE with AES-GCM or ChaCha20-Poly1305, and RSA key exchange with AES-GCM or AES-CBC. TLS 1.3 and every `TlsServer` stay as they are.
- No other option changes the versions or the suites.
- OpenSSL's security level on the system decides the smallest key a handshake accepts. The runtime sets none.

### Clients

`new TlsClient(?string $name = null, array $alpn = [], ?string $caFile = null, ?string $caPath = null, bool $legacy = false)` verifies the certificate chain and the name:

- With `$name`, the certificate must be valid for that host name, and the name is sent as SNI. An IP address here throws `InvalidOption`: leave the name out instead.
- With no name, the certificate must name the IP address connected to, and no SNI is sent. A client that forgets the name therefore fails, and its `TlsFailed` says to pass the host name.
- `TlsClient::insecure(?string $name = null, array $alpn = [], bool $legacy = false)` verifies nothing, and is the only way to get that. It still sends `$name` as SNI.
- `$legacy` adds the [older TLS 1.2 suites](#tls) to either. Pass it only for a server that cannot be upgraded.

When a server's handshake_failure alert ends the handshake of a client without `legacy`, `TlsFailed::$legacy` is `true` and the message names `legacy: true`. With a TLS library other than OpenSSL, such as LibreSSL, `$legacy` stays `false`.

Trust comes from `$caFile` (PEM) or `$caPath` (a directory of hashed certificates). Otherwise it comes from `openssl.cafile` and `openssl.capath` in php.ini, or the defaults OpenSSL was built with. It is not the macOS keychain or the Windows certificate store. Pass `$caFile` for a private CA.

### Servers

`new Certificate(string $chainFile, string $keyFile, ?string $passphrase = null)` reads PEM files. `$chainFile` holds the server's own certificate first, then its intermediates. `$keyFile` holds its private key, encrypted with `$passphrase` or not. One file may hold both.

The constructor throws `InvalidOption`, which names the argument, when a file cannot be read, the key does not open, or the key belongs to another certificate. A `Certificate` hides its passphrase from dumps and traces, and cannot be serialized.

`new TlsServer(Certificate $certificate, array $names = [], array $alpn = [])` serves `$certificate` by default. `$names` maps a host name, or `*.` and a host name, in any letter case, to the `Certificate` for it. For the server name in the client's hello, the server picks the exact name first, then the wildcard, then the default. A wildcard covers one label: `*.example.com` serves `www.example.com` but neither `example.com` nor `a.b.example.com`.

```php
use PsrComponents\Async\Net\{Certificate, TlsServer};

$tls = new TlsServer(new Certificate('/etc/tls/default.pem', '/etc/tls/default.key'), names: [
    'api.example.com' => new Certificate('/etc/tls/api.pem', '/etc/tls/api.key'),
    '*.example.com' => new Certificate('/etc/tls/wildcard.pem', '/etc/tls/wildcard.key'),
], alpn: ['h2', 'http/1.1']);
```

### Securing a connection

`$connection->secure(TlsClient|TlsServer $tls, float|int|null $timeout = null)` runs the handshake as a client or as a server, also in the middle of a protocol. `Tcp::connect()` with a `TlsClient` connects and then calls `secure()`. Afterward `$connection->tls` is a `TlsInfo`: `$version` (`TLSv1.3`), `$cipher` (`TLS_AES_256_GCM_SHA384`) and `$alpn`, the protocol agreed or `null`.

`InvalidOption` and `MissingExtension` leave the connection open and as it was. Any other failure closes it.

| `secure()` throws | When |
| --- | --- |
| `InvalidOption` | the connection is a Unix connection or a `Loopback` end, is already secured, still has bytes [owed](#connections) after a `writeSome()`, or would inherit a setting of [a sibling](#connections-accepted-from-one-listener) |
| `MissingExtension` | ext-openssl is not loaded |
| `TlsFailed` | the handshake fails |
| `TimedOut` with `$operation` set to `handshake` | the timeout passes |
| `Cancelled` | the task is canceled, also during the wait for a turn on the connection |

`TlsFailed` carries `$peer`, [`$legacy`](#clients) and `$reason`, which says what failed: the certificate, the name, no version or suite in common, the peer's alert, or a peer that ended or reset the connection, also before its hello.

On a server, pass a timeout to `secure()`: nothing else bounds the wait for a client that sends nothing or stops part-way through its hello.

### Protocols

A client offers `$alpn` in its order. A server picks the first of its own `$alpn` that the client offered. When the server can read the client's hello:

- If both name protocols and share none, `secure()` throws `TlsFailed` and closes the connection before the handshake. The client sees the connection end, with no alert.
- If the client offers none, the handshake completes with `$tls->alpn` set to `null`, and the server decides what that means.

The server cannot read a hello that is split across records, malformed, or stalled for more than a second after its first byte. That hello gets the default certificate, and OpenSSL judges the handshake. If the server names protocols and the handshake agreed none, `secure()` closes the connection and throws `TlsFailed`.

A client whose server names no protocol sees `null` and decides.

### Reading and writing over TLS

**An empty read over TLS is not proof that the peer finished.** A TLS stream cut short without `close_notify` reads as `''`, the same as a clean close. Anyone who can end the TCP connection can therefore end the stream where they choose. A protocol over TLS carries its own length or terminator, as HTTP's `Content-Length` and chunked encoding do, and treats an earlier end as a failure. A reset is still `ConnectionLost`.

A `write()` over TLS that times out or is canceled after OpenSSL took its record is [cut short](#cancellation-and-a-write-cut-short), even if none of it reached the network.

`writeSome()` counts only whole records that OpenSSL finished writing. OpenSSL must get the bytes of an unfinished record again, so they are [owed](#connections). A close after a short `writeSome()` delivers the bytes counted and, depending on the OpenSSL version, at most the owed bytes after them.

After a write over TLS finds the peer gone, OpenSSL 3 still reads what the peer sent, as a plain connection does. OpenSSL 4 reads nothing more: every read throws `ConnectionLost`, and what had arrived is not delivered. A protocol that must have a peer's last words on OpenSSL 4 reads them before it writes again.

### Closing a secured connection

Closing a secured connection sends `close_notify` and does not wait for the peer's. It first reads off what has arrived, up to 64 KiB and without waiting, so that the peer sees a clean end and not a reset. On macOS about one such close in a hundred still aborts, and its peer sees a reset.

### Connections accepted from one listener

Connections accepted from one listener share TLS settings that PHP cannot clear. No connection gets another's settings: `secure()` as a client on an accepted connection throws `InvalidOption` when it would inherit a CA file, a CA path, protocols or a server certificate that a sibling set. The exception names the setting, and the connection stays open. Do one of these:

- State the CA file, the CA path or the protocols on this `TlsClient`.
- Secure the connection before a sibling is secured as a server.
- Accept on a listener of its own.

### Messages

A message that quotes what a peer sent, the protocols it offered or the names in its certificate, escapes every byte outside printable ASCII as `\xNN`. It shows at most eight protocol names of 32 bytes each. It cuts what OpenSSL or PHP said about a failure at 512 bytes, with `…` at the cut. `TlsFailed::$reason` holds the same words as its message.

### Not offered

- 3DES, RC4, anonymous, export and NULL suites, and versions below TLS 1.2, with `legacy` or without.
- Client certificates, session resumption, early data, half-close, and TLS over a Unix socket.
- An option for Nagle's algorithm, which is off on every TCP connection.
- An option for IPv6-only sockets, which every IPv6 socket is.

## UDP

- `Udp::bind(string $host, int $port, bool $reusePort = false)` makes a socket that sends to any peer and receives from any.
- `Udp::connect(string $address, int $port)` makes a socket that talks to a single peer. It sends nothing and does not wait.

Both take IP addresses as [TCP](#connecting) does, and an IPv6 socket is IPv6 only.

`connect()` throws `ConnectFailed`, with one entry in `$answers`, when the system refuses at once. The system does so for a destination it has no route to, or a zone the machine does not have.

Without `$reusePort`, a bind is exclusive on PHP 8.6, and on PHP 8.5 with ext-sockets. **On PHP 8.5 without ext-sockets it is not.** On Linux another local process can then bind the same address and port and take the datagrams. On macOS a wildcard bind succeeds beside a socket that holds the specific address. Where a port must not be shared, load ext-sockets or run PHP 8.6. Sockets that all set `$reusePort` share a port.

`send(string $datagram, ?string $to = null, float|int|null $timeout = null): bool` returns `true` once the system has taken the datagram. It returns `false`, with nothing sent, when the system's buffer stays full for the whole timeout, or with `timeout: 0` when another send holds the turn. Call it again.

- `$to` is required on a bound socket and refused on a connected one. Write it as `receiveFrom()` reports a sender: `127.0.0.1:53` or `[::1]:53`.
- `receiveFrom()` never reports a zone. Add it back to answer a link-local sender: `[fe80::1%en0]:53`.
- A datagram too long to send throws `InvalidOption`. A shorter one does not, even after an earlier datagram was too long for the path.
- `PeerUnreachable` means that the system refused the datagram. The socket stays usable. `$address` is the address as the caller gave it to `send()` or `connect()`, `::1` for `[::1]:53`, and `$reason` is the system's answer.
  - On a bound socket, the socket cannot send to that destination, such as one of the other family.
  - On a connected socket, on Linux and macOS, it also reports that an earlier datagram found nothing bound to the peer's port. The send that throws is a later one, its own datagram is not sent, and later sends go out again.

`receive(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?string` returns one datagram. `receiveFrom()` takes the same arguments and returns `[$datagram, $from]`.

- A datagram longer than `$limit` is cut to it with no sign. The default takes any datagram.
- A zero-length datagram is `''`, which on UDP is a datagram and not an end.
- Either returns `null` when the timeout passes, or when `$or` is woken first, also during the wait for its turn. That is how another task interrupts a receive.
- `$from` is the address the datagram carries, which its sender wrote and nothing checked. It proves nothing about who sent the datagram, and a server that answers to it can be made to send to a third party.
- A receive with a timeout other than 0 gives other tasks a turn for each datagram.
- `receive(timeout: 0)` reads at once. To drain a burst, call it until it returns `null`:

```php
$datagrams = [$udp->receive()];

while (($datagram = $udp->receive(timeout: 0)) !== null) {
    $datagrams[] = $datagram;
}
```

On a connected socket, a receive throws `PeerUnreachable` when the system reports an error on the socket. The system does so once an earlier datagram found nothing bound to the peer's port. A bound socket is never told.

- A receive that waits throws then, and not at its timeout. `receive(timeout: 0)` throws it as well.
- `$address` and `$port` name the peer as the system does, without a zone: `fe80::1` where a send reports `fe80::1%lo0`.
- The report is an ICMP message, which a sender off the path can forge once it guesses the socket's port. Take it as a hint that the peer is gone, never as proof.
- One report is one exception. When another task's send throws it first, a waiting receive waits on. The receive after a report works as before.
- With ext-sockets, from a socket's second receive on, `$reason` is the system's words for the error, such as `Connection refused`.
- At a socket's first receive, and at every receive without ext-sockets, `$reason` is a fixed sentence, and a report can be [false or missed](#limits).

## Signals

`new Signals(int ...$signals)` holds those signals for this process. It needs ext-pcntl: without it the constructor throws `MissingExtension`.

- `wait(float|int|null $timeout = null): ?int` returns the next signal that arrived, at once if one already has, and `null` when the timeout passes.
- `close()` puts back the handlers that were there before, once no other `Signals` holds the number. So does collection.

```php
use PsrComponents\Async\{Scope, Signals};

Scope::open(function (Scope $scope) use ($listener): void {
    $signals = new Signals(SIGTERM, SIGINT);
    $scope->spawn(static function () use ($signals, $listener): void {
        $signals->wait();
        $listener->close();
    });

    serve($listener);
});
```

Make the `Signals` in the scope's body, before it serves. A spawned task first runs when the body first waits, and a signal that arrives before a `Signals` holds it ends the process.

- A signal that arrives while no task is in `wait()` is kept for the next `wait()`, once per number. Two `Signals` that hold one number both receive it.
- A signal is normally seen at once, and otherwise within 100 ms.
- A run whose only waiting task waits for a signal is not a `Deadlock`. Virtual time stands still meanwhile, and the timeout is real time.
- `wait(timeout: 0)` never yields, so a loop that polls it must wait some other way between polls.
- `pcntl_async_signals()` is left as it is, and no code of the program runs inside a signal handler.
- `wait()` returns `null` once the object is closed, also to a task that already waits.
- The constructor throws `InvalidOption` for no signal, a signal named twice, `SIGKILL`, `SIGSTOP`, a number the C library reserves for itself, or one that is not a signal of the system.

## Limits

- On `stream_select()`, a socket whose descriptor is numbered 1,024 or higher throws `DescriptorLimit` from its first operation that has to wait ([the descriptor limit](backends.md#the-1024-descriptor-limit-of-stream_select)). A server that keeps more than about a thousand sockets open belongs on PHP 8.6.
- On macOS, a Unix connection whose peer closed with input still unread reads `''`, where TCP throws `ConnectionLost`.
- Virtual time stands still while a task waits on a real socket. A `Loopback` pair's timeouts run on the runtime's clock, so test timing against `Loopback`.
- A read with no timeout waits without end for [a peer that vanishes](#a-peer-that-vanishes).
- On OpenSSL 4, a TLS connection [reads nothing more](#reading-and-writing-over-tls) after a write found the peer gone.
- At its first receive, and at every receive without ext-sockets, a connected UDP socket can report falsely or miss a report:
  - A socket that the system reports readable with nothing to read throws `PeerUnreachable`. Linux reports that for a datagram that fails its checksum.
  - A second report can be dropped when it arrives while a receive passes over one that a send already threw.
  - On `stream_select()`, with a descriptor numbered 1,024 or higher, `receive(timeout: 0)` returns `null` for an error the system reports, and a receive that waits throws `DescriptorLimit`.
- Three outcomes are recognized by the English text of the system's message. On glibc with a translated `LC_MESSAGES`:
  - `accept()` tries again, with pauses, until its timeout, where it would throw `ListenFailed` for a process out of file descriptors or memory.
  - `send()` throws `PeerUnreachable` where it would wait for a full buffer, and where it would throw `InvalidOption` for a datagram too long to send. This does not apply with ext-sockets from a connected socket's second receive on.
