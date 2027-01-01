# Sockets

The runtime has its own TCP and Unix connections and listeners, TLS as a client and as a server, UDP sockets, and signals. A task connects, accepts, reads, writes and handshakes through them with no stream function and no readiness wait, and each wait suspends only that task. This page covers connections, connecting, listening, TLS, UDP, signals, and the limits that remain.

## Connections

`Net\Connection` is the one type for a stream of bytes over TCP, Unix or TLS, and for the in-memory `Loopback` pair of [the README's Testing section](../README.md#testing).

- `read(int $limit = 65_536, float|int|null $timeout = null): ?string` returns the bytes that have arrived, at least one and at most `$limit`, waiting until there is one. Over TLS a read returns at most one TLS record, 16 KiB.
- `write(string $bytes, float|int|null $timeout = null): void` returns once the system has taken every byte.
- `writeSome(string $bytes, float|int|null $timeout = null): int` writes as many leading bytes as the connection takes now and returns how many.
- `close(): void` may be called from any task, any number of times.
- `$local` and `$remote` name the two ends as the system reports them, and `$tls` is `null` until the connection is [secured](#tls).

A read tells three endings apart. `''` is the end of the stream: the peer finished, and every later read returns `''` again. `ConnectionLost` is a peer that reset the connection or went away, and every later read throws it too. `SocketClosed` is this program closing the connection. Over TLS an empty read is weaker than it looks: see [reading over TLS](#reading-and-writing-over-tls).

`writeSome()` is for a protocol that keeps its own queue of bytes to send, such as HTTP/2. It returns how many leading bytes the connection finished taking, and the runtime holds none of the rest back. It waits only while the connection takes nothing, returns once it has taken at least one byte, and returns `0` when its timeout passes first; with `timeout: 0` it never waits, and returns `0` when nothing can be taken at once. An empty string returns `0` at once. It waits for its turn on the write side as `write()` does, and with `timeout: 0` it returns `0` while another task holds that turn or waits for it. A timeout or a cancellation changes nothing: the connection keeps working, and the bytes not counted are the caller's to offer again.

One call hands the connection the owed bytes, if any, and at most the next 256 KiB of what it is offered. When the connection counts less than it was handed, `0` included, the first 16 KiB it was handed and did not count are owed: the next `writeSome()` or `write()` on that connection, from any task, must begin with them, and one that does not throws `InvalidOption` with `$option` set to `bytes` and changes nothing, so the owed bytes can still be offered. A call that counted all it handed owes nothing, however long the offer. While bytes are owed, the next thing the connection is handed, by a retry inside one call or by the next call, `write()` included, is the owed bytes alone; only once they are counted is anything after them handed, so no byte past the owed ones leaves before a count names it. A call that tried no write owes nothing: an empty string, a write side another task holds at `timeout: 0`, or a timeout that passes while it waits for its turn. Any other end of a call that tried, an exception included, owes what it did not count. An empty `write()` or `writeSome()` moves nothing, so it is never refused and the bytes stay owed. A task that was canceled before the call still writes at `timeout: 0` and returns its count. The rule is the same on every connection, `Loopback` included, so a test in memory catches a caller that would fail over TLS, where it is what lets OpenSSL finish its record ([writing over TLS](#reading-and-writing-over-tls)). `writeSome()` throws `ConnectionLost`, `SocketClosed` and `Cancelled` as `write()` does, and `ConnectionLost` with `$cut` set once a `write()` was [cut short](#cancellation-and-a-write-cut-short). A call that wrote the owed bytes and then found the connection lost on the bytes after them returns the count of what it wrote and owes nothing, and the next call throws `ConnectionLost`, so a count is never lost with an exception.

```php
while ($queue !== '') {
    $taken = $connection->writeSome($queue, timeout: 5);

    if ($taken === 0) {
        break;
    }

    $queue = substr($queue, $taken);
}
```

A write that finds the peer gone throws `ConnectionLost`, and so does every later write. It does not end reading: a read still returns what the peer had sent before it left, and after that the end or the loss, as the system reports it. A server that answers and closes while its client is still sending is the usual case, and the client reads that answer after its write has failed. Over TLS that depends on OpenSSL, as [writing over TLS](#reading-and-writing-over-tls) says.

A timeout is in seconds and is real time while the operation waits on a descriptor, also under a virtual clock, which stands still meanwhile. A read whose timeout passes with nothing to read returns `null` and loses nothing: bytes that arrive later go to the next read. A write whose timeout passes throws `TimedOut`, whose `$operation` is `write`, because part of the bytes may have gone. A negative timeout is `InvalidOption`.

`timeout: 0` means do not wait. The operation takes or sends what it can at once and never suspends, so it is not a point where `Cancelled` reaches the task. A read answers `null` when nothing has arrived, and a write throws `TimedOut` when the system takes nothing; a write it takes only part of is [cut short](#cancellation-and-a-write-cut-short). With any other timeout, an operation that finds its peer ready and does not have to wait still lets the other tasks run now and then, so a task whose peer is always ready does not starve them.

### One operation in each direction

One task may read while another writes; that is the way to use a connection from two tasks. A second read while one is in flight waits its turn, in the order of asking, and so does a second write. Whole writes from different tasks therefore never interleave, and several tasks may send messages on one connection without a lock of their own. A timeout counts while an operation waits for its turn: a read whose timeout passes there answers `null` and a write throws `TimedOut`, and the next in line is served. With `timeout: 0` an operation that would have to wait for its turn answers at once in the same way.

### Cancellation and a write cut short

Every operation that waits is a point where `Cancelled` reaches its task. A canceled read loses nothing: the bytes go to the next read.

A write that is canceled, or whose timeout passes, after part of its bytes went out is cut short. The peer may hold half a message, so the connection can no longer write: every later write throws `ConnectionLost` with `$cut` set to `true`, and reads still work, so a program can read what is left before it closes. A write stopped before its first byte, while it waited for its turn included, leaves the connection as it was. A write over TLS is cut sooner, as [writing over TLS](#reading-and-writing-over-tls) says. `writeSome()` is never cut short: it counts what it wrote, so a timeout or a cancellation leaves the connection writing.

### Closing

`close()` ends every operation waiting on the connection, those waiting for their turn included, with `SocketClosed` in the task that was waiting, and every later operation throws it. Any task may close a connection, in any runtime: a socket belongs to no runtime, so a connection opened in one run can be used in the next or in a nested one, and a close from a nested runtime ends a read parked in the outer one. A connection that is garbage-collected closes.

### A peer that vanishes

A peer can vanish without a word. On macOS a peer that aborts while this end's receive window is closed leaves this end connected, with nothing to read and no reset; anywhere, a peer whose machine loses power or network does the same. Nothing local can tell such a connection from one whose peer is slow, so a read with no timeout waits for it until the connection is closed or the task is canceled. A read that must notice a vanished peer takes a timeout, or the protocol carries a heartbeat, as this reader does: it asks after 30 quiet seconds and gives up when three questions go unanswered.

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

A failure of the system reaches the task that asked as one of the package's exceptions. No PHP warning escapes a socket call, and no error handler the program installs ever sees one. Every call also works outside a runtime and returns once it has finished, as the rest of the package does.

## Connecting

`Tcp::connect(string|array $address, int $port, ?TlsClient $tls = null, float|int|null $timeout = null)` and `Unix::connect(string $path, float|int|null $timeout = null)` return a `Connection`.

An address is an IP address, and an IPv6 one may carry a zone, which a link-local address needs: `fe80::1%en0`. A host name is refused with `InvalidOption` before any system call, because no name ever reaches a stream call here: resolve it to its addresses with `psr-components/dns` first. A port is from 1 to 65,535. A Unix path is 1 to 103 bytes with no NUL byte, so that it means the same on every system.

A connect that nothing answers throws `ConnectFailed`. Its `$port` is the port, or `null` for a Unix path, and `$answers` maps each address tried, as the caller gave it, to what the system answered; the message carries the system's wording where PHP reports it. Refused and unreachable are the same exception. A connect whose timeout passes throws `TimedOut` with `$operation` set to `connect`. Its `$answers` maps each address whose attempt had started, or the path of a Unix connect, as the caller gave it and in that order, to what the system answered, or to `null` when it had not answered yet; an address whose attempt never started is left out. With `timeout: 0` a connect that needs no wait returns its connection, as a Unix connect always does, and any other throws `TimedOut` at once. A canceled connect closes whatever it had opened.

### Several addresses

Given a list, `Tcp::connect()` makes the connection attempts of RFC 8305. It tries the addresses in the order given and starts each attempt 250 ms after the one before, or at once when the one before fails. The first to connect wins, and every other is closed, one that connects later included. Sorting the addresses and interleaving the two families is the caller's; `psr-components/dns` returns them in that order. The list may be keyed or have gaps, as `array_unique()` leaves it, and is read in order; an empty list, or a member that is not a string, is `InvalidOption`. When every address fails, `ConnectFailed::$answers` holds what each one answered. When the timeout passes first, `TimedOut::$answers` holds what each attempt started so far answered, `null` for one still connecting, and leaves out an address the 250 ms stagger had not reached. An address listed twice keeps one entry in either `$answers`, in the place of its first attempt, with the answer of its later one. With `timeout: 0` each address is tried once, at once and in order, with no 250 ms between them, so `TimedOut::$answers` names every address.

One timeout bounds every attempt and, with `$tls`, the handshake as well, which runs on the winning connection only:

```php
use PsrComponents\Async\Net\{Tcp, TlsClient};

$addresses = ['2001:db8::10', '192.0.2.10'];
$connection = Tcp::connect($addresses, 443, new TlsClient('example.com', alpn: ['h2', 'http/1.1']), timeout: 10);
```

### Names

`$local` and `$remote` are what the system reports, `127.0.0.1:8443`, `[::1]:8443` or a path, without an IPv6 zone: a connection to `fe80::1%en0` reports `[fe80::1]:8443`, which cannot be dialled as it stands, so keep the zone that was connected to. The end of a Unix connection that has no name of its own reads `''`: a client's `$local` and an accepted connection's `$remote`.

## Listening

`Tcp::listen(string $host, int $port, int $backlog = 4_096, bool $reusePort = false)` and `Unix::listen(string $path, int $backlog = 4_096)` return a `Listener`.

`$host` is an IP address, `0.0.0.0` or `::` for every address of a family. Port 0 lets the system choose, and `$listener->port` says which it chose (`null` on a Unix listener); `$listener->local` names the address. An IPv6 listener accepts IPv6 only, on every system, so listen twice to serve both families. `$backlog` is at least 1. Without `$reusePort` a port another socket holds throws `ListenFailed` naming the address; with it, listeners share a port when every one of them asks to.

`accept(float|int|null $timeout = null): ?Connection` returns the next connection, or `null` when the timeout passes, and the connection that arrives later goes to the next accept; with `timeout: 0` it takes one only if one is waiting. Accepts are served in the order they asked, and a canceled accept loses no connection. A connection the system told of and that is gone by the time it is taken, because its client left or another process took it, is skipped: the accept looks at the listener once more, which costs one turn of the loop, and waits again when nothing is there. It pauses only after 128 tries in a row took nothing from a listener that stayed readable, 1 ms and then twice as long before each try, up to 50 ms, until a try takes a connection, the listener is no longer readable, or the timeout passes. `ListenFailed` from `accept()` means the process is out of file descriptors or memory: close connections that are no longer needed, or wait a moment, then accept again, since the listener still works. `close()` ends a waiting accept with `SocketClosed`, which is how another task stops an accept loop. The full loop, which bounds the connections it serves with a `Semaphore`, drops one connection when `spawn()` throws `FiberLimit` and pauses on `ListenFailed`, is [a server's accept loop](scopes.md#a-servers-accept-loop).

A server secures each connection it accepts in that connection's own task, with `secure()`, so that a slow handshake never holds up `accept()` ([TLS](#tls)).

### Unix listeners

A Unix listener makes the file at its path. A file already there, a socket of a server that did not clean up included, throws `ListenFailed` and is never replaced: remove it if no server uses it, or choose another path. Closing the listener removes the file it made, in the process that made it only, also after a fork, and only while the file at the path is still that socket: a file put there since is left. A relative path means the working directory the listener was made in, also when the directory has changed by the time it closes, and a path is always a path, whatever it looks like. On a thread-safe build of PHP, `chdir()` changes where PHP's own functions look and not where the process is, so the system binds a relative path in the directory the process started in. Once such a program has called `chdir()`, a listener on a relative path looks for its file in the wrong directory and removes nothing, so give an absolute path.

An accepted connection's `$remote` is the path its client bound, or `''` when it bound none, as most clients do. The client chose that name, so it identifies nobody and may hold any byte but NUL: the message of a `ConnectionLost` shows it with every byte outside printable ASCII escaped as `\xNN`, and a program that logs `$remote` itself must escape it too.

### Forking

A forked child inherits its parent's sockets. Both processes may accept on one listener, and a child that closes or exits leaves a Unix listener's file for the parent. Using one connection from both processes is undefined, and a child that exits holding an inherited TLS connection ends it for the peer, because the connection closes as the child exits and closing a TLS stream sends `close_notify`: the peer reads `''` at once, while the parent's writes still return and never reach the peer. Fork before opening connections. On `Io\Poll` the [forking rules](drivers.md#forking) apply as well.

## TLS

TLS runs over TCP only, through PHP's OpenSSL, and needs ext-openssl: without it `secure()`, and a `Certificate`, throw `MissingExtension`. It offers TLS 1.2 and 1.3, and on TLS 1.2 only ECDHE with AES-GCM or ChaCha20-Poly1305; TLS 1.3's suites are all AEAD. Compression is off. A `TlsClient` made with `legacy: true` also offers on TLS 1.2 the older suites that some servers, such as Windows Server 2012, still offer alone (ECDHE with AES-CBC, DHE with AES-GCM or ChaCha20-Poly1305, and RSA key exchange with AES-GCM or AES-CBC). Even then it never offers 3DES, RC4, anonymous, export or NULL suites, or a version below TLS 1.2, and TLS 1.3 and every `TlsServer` stay as they are. There is no other option to change the versions or the suites. The smallest key a handshake accepts is whatever OpenSSL's security level on that system allows: the runtime sets none, because it cannot read the system's level and a fixed one could lower it.

### Clients

`new TlsClient(?string $name = null, array $alpn = [], ?string $caFile = null, ?string $caPath = null, bool $legacy = false)` verifies the certificate chain and the name:

- With `$name`, the certificate must be valid for that host name, and the name is sent as SNI. An IP address is refused here with `InvalidOption`: leave the name out instead.
- With no name, the certificate must name the IP address connected to, and no SNI is sent. A client that forgets the name therefore fails closed, and its `TlsFailed` says to pass the host name.
- `TlsClient::insecure(?string $name = null, array $alpn = [], bool $legacy = false)` verifies nothing, and is the only way to get that. It still sends `$name` as SNI.
- With `$legacy`, either also offers the [older TLS 1.2 suites](#tls). A client without it whose handshake the server ends with a handshake_failure alert throws `TlsFailed` with `$legacy` set to `true`, and its message names `legacy: true`; that hint needs OpenSSL, and with another TLS library such as LibreSSL `$legacy` stays `false`. Pass it only for a server that cannot be upgraded:

```php
use PsrComponents\Async\Net\{Tcp, TlsClient};

$connection = Tcp::connect('192.0.2.10', 443, new TlsClient('intranet.example.com', legacy: true), timeout: 5);
```

Trust comes from `$caFile` (PEM) or `$caPath` (a directory of hashed certificates), and otherwise from the store PHP's OpenSSL is configured with: `openssl.cafile` and `openssl.capath` in php.ini, or the defaults OpenSSL was built with. It is not the macOS keychain or the Windows certificate store. Pass `$caFile` for a private CA.

### Servers

`new Certificate(string $chainFile, string $keyFile, ?string $passphrase = null)` reads PEM files: the server's own certificate first in `$chainFile`, then its intermediates, and its private key, encrypted with `$passphrase` or not; one file may hold both. It checks when constructed that the files can be read, that the key opens and that it belongs to the certificate, and throws `InvalidOption` naming the argument otherwise. A `Certificate` does not show its passphrase in a dump or in the arguments of a trace, and cannot be serialized.

`new TlsServer(Certificate $certificate, array $names = [], array $alpn = [])` serves `$certificate` by default. `$names` maps a host name, or `*.` and a host name, to the `Certificate` for it, in any letter case. Before the handshake the runtime reads the server name from the client's hello, which stays in the socket for OpenSSL, and picks the exact name first, then the wildcard, then the default; a wildcard covers one label, so `*.example.com` serves `www.example.com` but neither `example.com` nor `a.b.example.com`.

```php
use PsrComponents\Async\Net\{Certificate, TlsServer};

$tls = new TlsServer(new Certificate('/etc/tls/default.pem', '/etc/tls/default.key'), names: [
    'api.example.com' => new Certificate('/etc/tls/api.pem', '/etc/tls/api.key'),
    '*.example.com' => new Certificate('/etc/tls/wildcard.pem', '/etc/tls/wildcard.key'),
], alpn: ['h2', 'http/1.1']);
```

### Securing a connection

`$connection->secure(TlsClient|TlsServer $tls, float|int|null $timeout = null)` runs the handshake on a connection as a client or as a server. It is how a server secures each accepted connection, in that connection's own task, and how a client upgrades in the middle of a protocol. `Tcp::connect()` with a `TlsClient` is the same as connecting and then calling `secure()`, under one timeout. Afterward `$connection->tls` is a `TlsInfo`: `$version` (`TLSv1.3`), `$cipher` (`TLS_AES_256_GCM_SHA384`) and `$alpn`, the protocol agreed or `null`.

`secure()` on a connection that is not TCP, a Unix connection or a `Loopback` end, throws `InvalidOption`, and so do a second `secure()` and a `secure()` while bytes a `writeSome()` did not count are still [owed](#connections), which asks to finish that short write first; without ext-openssl it throws `MissingExtension`. These leave the connection open and as it was. Any other failure closes the connection: `TlsFailed`, which carries `$peer`, `$reason`, which says what failed (the certificate, the name, no version or suite in common, the peer's alert, a peer that ended or reset the connection, before its hello included), and `$legacy`, which is `true` when a client without `legacy` had its handshake ended by the server's handshake_failure alert; `TimedOut`, whose `$operation` is `handshake`; and a cancellation, also while `secure()` still waited for its turn on the connection.

A server passes a timeout to `secure()`. Until the first byte of the client's hello arrives, the handshake's timeout is the only bound on the wait; with no timeout a client that sends nothing is waited for forever. From that first byte the hello gets one second, and a client that sends half a hello and stops is then handed to OpenSSL, which waits for it by readiness until the handshake's timeout.

### Protocols

A client offers `$alpn` in its order. A server picks the first of its own `$alpn` that the client offered. When the server could read the client's hello:

- If both name protocols and share none, `secure()` throws `TlsFailed` and closes the connection before the handshake, where PHP alone would complete it. PHP cannot send the alert, so the client sees the connection end.
- If the client offers none, the handshake completes with `$tls->alpn` set to `null`, and the server decides what that means.

A hello the server could not read (split across records, malformed, or stalled for more than a second after its first byte) gets the default certificate, and OpenSSL judges the handshake. If the server names protocols and none was agreed, `secure()` then closes the connection and throws `TlsFailed`, because anyone on the path can split or stall a hello to slip past that check. A client whose server names no protocol sees `null` and decides.

### Reading and writing over TLS

**An empty read over TLS is not proof that the peer finished.** PHP reads a TLS stream cut short without `close_notify` as its end, the same `''` as a clean close, so anyone who can end the TCP connection can end the stream at a point of their choosing. A protocol over TLS carries its own length or terminator, as HTTP's `Content-Length` and chunked encoding do, and treats an end before it as a failure. A reset is still `ConnectionLost`.

A write over TLS that times out or is canceled after OpenSSL took its record ends the connection's writing, even if none of it reached the network, because OpenSSL only ever retries that same record: later writes throw `ConnectionLost` with `$cut` set to `true`, and reads still work. A write still waiting for its turn leaves the connection as it was.

`writeSome()` counts only what OpenSSL finished writing, whole records, so nothing it counted is ever left in the program. A record OpenSSL took but could not finish is held by OpenSSL, which must be given the same bytes again: that is why the bytes a `writeSome()` did not count are [owed](#connections). OpenSSL reports nothing for a write in which it finished the record it held and stalled on the next one, so the runtime hands it the owed bytes alone, which it either finishes and counts or leaves as they were; a count never hides bytes beyond the owed ones. When a peer has negotiated records smaller than 16 KiB, a count of `0` can still hide progress, but only inside the owed bytes, which are offered again unchanged. Closing the connection after a short `writeSome()` delivers the bytes counted and at most the owed bytes after them, never anything else: whether OpenSSL sends the record it holds as it closes depends on its version. The caller's only duty is the natural one, offering the unwritten remainder next, and a timeout or a cancellation then never ends the connection's writing.

After a write over TLS found the peer gone, OpenSSL 3 still reads what the peer had sent, as a plain connection does. OpenSSL 4 reads nothing more from a connection whose write failed: every read then throws `ConnectionLost`, and what had arrived is not delivered. A protocol that must have a peer's last words on OpenSSL 4 reads them before it writes again.

### Closing a secured connection

Closing a secured connection sends `close_notify` and does not wait for the peer's. It first reads off what has already arrived, up to 64 KiB and without waiting, so that what was written is delivered and the peer sees a clean end rather than a reset over data the program never read, such as a TLS 1.3 server's session tickets. On macOS about one such close in a hundred still aborts, so that its peer sees a reset, for a cause not found.

### Connections accepted from one listener

PHP keeps TLS settings in a context that the connections accepted from one listener share, and some settings cannot be cleared once set. Each handshake applies its own settings in full before each of its steps, so two connections from one listener never see each other's. A handshake that would inherit a setting it cannot clear, a CA file, a CA path, protocols or a server certificate that a sibling set, is refused with `InvalidOption` naming the setting, and the connection stays open. Its message says what to do: state the CA file, the CA path or the protocols on this `TlsClient`, secure the connection before a sibling is secured as a server, or accept on a listener of its own. This happens only when a connection accepted from a listener is secured as a client.

### Messages

A message that quotes what a peer sent, the protocols it offered or the names in its certificate, escapes every byte outside printable ASCII as `\xNN`, shows at most eight protocol names of 32 bytes each, and cuts what OpenSSL or PHP said about a failure at 512 bytes, with `…` where it was cut. `TlsFailed::$reason` holds those words exactly as its message quotes them.

### Not offered

No 3DES, RC4, anonymous, export or NULL suite, and no version below TLS 1.2, is ever offered, with `legacy` or without. Client certificates, session resumption, early data, half-close and TLS over a Unix socket are left out, and so are options for Nagle's algorithm, which is off on every TCP connection, and for IPv6-only sockets, which every IPv6 socket is.

## UDP

`Udp::bind(string $host, int $port, bool $reusePort = false)` makes a socket that sends to any peer and receives from any, and `Udp::connect(string $address, int $port)` one that talks to a single peer. Both take IP addresses as TCP does, and an IPv6 socket is IPv6 only. Connecting sends nothing and does not wait; it throws `ConnectFailed` when the system refuses at once, as it does for a destination it has no route to or a zone the machine does not have.

`send(string $datagram, ?string $to = null, float|int|null $timeout = null): bool` returns `true` once the system has taken the datagram, and `false` when its buffer stayed full for the whole timeout, or with `timeout: 0` when another send holds the turn; nothing was sent, and the call can simply be made again. `$to` is required on a bound socket and refused on a connected one, and is written as `receiveFrom()` reports a sender: `127.0.0.1:53` or `[::1]:53`. `receiveFrom()` never reports a zone, so an answer to a link-local sender needs the zone added back: `[fe80::1%en0]:53`. A datagram too long to send is `InvalidOption`.

`PeerUnreachable` from a send is not about a listener: the system refused the datagram. `$port` is the port, and `$reason` is the system's answer; the socket stays usable.

On a bound socket its `$address` is the address as the caller gave it, `::1` for a datagram sent to `[::1]:53`, and it means a destination the socket cannot send to, such as one of the other family.

On a connected socket its `$address` is the address as the caller gave it to `connect()`. On Linux and macOS alike it is also how the system reports that an earlier datagram found nothing bound to the peer's port: the send that reports it is a later one, its own datagram is not sent, and sends after it go out again.

The `$answers` of a `ConnectFailed` from `connect()` has one entry, keyed by the address as the caller gave it, and `$port` is the port.

`receive(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?string` returns one datagram, and `receiveFrom()` takes the same arguments and returns `[$datagram, $from]`. A datagram longer than `$limit` is cut to it with no sign, so the default of 65,535 takes any. A zero-length datagram is `''`, which on UDP is a datagram and not an end. `$from` is the address the datagram carries, which its sender wrote and nothing checked: anyone who can reach the socket can send a datagram that names another sender, so `$from` proves nothing about who sent it, and a server that answers to it can be made to send to a third party. Either returns `null` when the timeout passes, or when `$or` is woken first, also while it waits for its turn, which is how another task interrupts a receive.

On a connected socket `receive()` and `receiveFrom()` throw `PeerUnreachable` when the system reports an error on the socket, as it does once an earlier datagram found nothing bound to the peer's port: a receive that waits ends then, and not at its timeout, and `receive(timeout: 0)` throws it as well. Its `$address` and `$port` are the peer's as the system names it, and its `$reason` depends on the path described below; a send names the peer as the caller gave it, so a socket connected to `fe80::1%lo0` reports `fe80::1%lo0` from a send and `fe80::1`, without the zone, from a receive. The report is the network's word, an ICMP message, which a sender off the path can forge once it guesses the socket's port: take it as a hint that the peer is gone, never as proof. One report is one exception: when another task's send throws it first, a receive that was waiting does not throw it again and waits on, and the receive after a report waits and reads as before. A bound socket is never told: a datagram it sends to a port where nothing listens leaves its receives as they were.

A connected socket learns of the report by one of two paths. At its first receive, and at every receive without ext-sockets, a read that gives nothing after the system said the socket was readable is taken for the report, and `receive(timeout: 0)` first asks whether the socket is readable, without waiting, so that a report is not missed; `$reason` is then a fixed sentence that says the system reported an error and that which one is not known on the first receive of a socket or without ext-sockets, and a socket reported readable with nothing to read throws as well ([limits](#limits)). Where ext-sockets is loaded when its second receive begins, the socket is handed to ext-sockets once, so that a socket read only once pays nothing for it, and from then on it is read with `socket_recv()`, one system call a datagram, also with `timeout: 0`, and the report is the system's own error: `$reason` is the system's words for it, such as `Connection refused`. A socket whose second receive began without ext-sockets keeps the first path. Nothing else differs: datagrams, their senders, zero-length datagrams and datagrams cut to `$limit` come back the same on both paths.

A receive with a timeout other than 0 waits for the socket to be readable before it reads, so a socket that is never empty still gives other tasks a turn for each datagram. `receive(timeout: 0)` reads at once, and the way to drain a burst is to call it until it answers `null`:

```php
$datagrams = [$udp->receive()];

while (($datagram = $udp->receive(timeout: 0)) !== null) {
    $datagrams[] = $datagram;
}
```

Without `$reusePort` a bind is exclusive on PHP 8.6, and on PHP 8.5 when ext-sockets is loaded. **On PHP 8.5 without ext-sockets it is not**, because PHP sets `SO_REUSEADDR` on every UDP socket it binds: on Linux another local process can then bind the same address and port and take the datagrams, and on macOS a wildcard bind succeeds beside a socket that holds the specific address. Where a port must not be shared, load ext-sockets or run PHP 8.6. With `$reusePort`, sockets share a port when every one of them asks to.

## Signals

`new Signals(int ...$signals)` holds those signals for this process, and needs ext-pcntl: without it the constructor throws `MissingExtension`. `wait(float|int|null $timeout = null): ?int` returns the next signal that arrived, at once if one already has, and `null` when the timeout passes. `close()` puts back the handlers that were there before, once no other `Signals` holds the number, and so does collection.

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

The scope's body makes the `Signals` before it serves, because a spawned task first runs when the body first waits: a `Signals` made inside the task would not yet hold a signal that arrives before then, and the signal would end the process.

- The runtime's signal handler only records the number. A signal that arrives while no task is in `wait()` is kept for the next `wait()`, once per number, and two `Signals` holding one number both receive it.
- A signal is normally seen at once, and otherwise within 100 ms: while any `Signals` is open, the runtime waits at most 100 ms at a time, so that a signal that lands just before a wait is not held until the wait ends.
- A task in `wait()` can be woken, so a run whose only waiting task waits for a signal is not a `Deadlock`. Virtual time stands still meanwhile, and the timeout is real time.
- `wait(timeout: 0)` answers at once and never yields, so a loop that polls it must wait some other way between polls.
- `pcntl_async_signals()` is left as it is, and no code of the program runs inside a handler.
- `wait()` returns `null` once the object is closed, and a task waiting when another task closes it is woken with `null`.
- Naming no signal, a signal twice, `SIGKILL`, `SIGSTOP`, a number the C library reserves for itself, or one that is not a signal of the system is `InvalidOption`.

## Limits

- On the `stream_select()` driver a socket whose descriptor is numbered 1,024 or higher throws `DescriptorLimit` from its first operation that has to wait, and not from one that does not ([the descriptor limit](drivers.md#the-1024-descriptor-limit-of-stream_select)). A server that keeps more than about a thousand sockets open belongs on PHP 8.6.
- On macOS a Unix connection whose peer closed with input still unread reads an ordinary end, `''`, where TCP reads `ConnectionLost`.
- Virtual time stands still while a task waits on a real socket. A `Loopback` pair's timeouts run on the runtime's clock instead, so test timing against `Loopback`.
- A peer that vanishes without a word is waited for until a timeout ends the wait ([a peer that vanishes](#a-peer-that-vanishes)).
- With OpenSSL 4, a TLS connection whose write found the peer gone reads nothing more: every read then throws `ConnectionLost`, and what had arrived is not delivered ([reading and writing over TLS](#reading-and-writing-over-tls)).
- At its first receive, and at every receive without ext-sockets, a connected UDP socket that the system reports readable with nothing to read, as Linux does for a datagram that fails its checksum, throws `PeerUnreachable` from the receive that finds it so, and a second report that arrives while a receive passes over one that a send already threw can be dropped, where a receive through ext-sockets throws it.
- On the `stream_select()` driver, which PHP 8.5 always uses and PHP 8.6 uses on Windows and wherever it is chosen, a connected UDP socket whose descriptor is numbered 1,024 or higher cannot be asked whether it is readable: at its first receive, and at every receive without ext-sockets, `receive(timeout: 0)` there reads at once and answers `null` for an error the system reports, so the report is missed, and a receive that waits throws `DescriptorLimit`.
- Three outcomes are recognized by the English text of the system's message: `ListenFailed` from `accept()` when the process is out of file descriptors or memory, the wait of a `send()` while a UDP socket's buffer is full, and `InvalidOption` for a datagram too long to send. A process on glibc that sets a translated `LC_MESSAGES` gets in their place an `accept()` that tries again until its timeout, with a pause before each try once 128 in a row have failed, and `PeerUnreachable` from both sends.
