--TEST--
Connections against a real server, in a process where no Fiber runs, are freed in every lifetime and failure state without a leak
--SKIPIF--
<?php
$root = dirname(__DIR__, 3);
if (!is_file($root . '/vendor/autoload.php') || !is_file($root . '/packages/http-client/tests/Support/Quic/ext-lifetime-server.php')) {
    echo 'skip needs the monorepo\'s QUIC test server and Composer\'s vendor directory, which the export build does not have; run composer update at the repository root';
}
?>
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

$environment = getenv();

foreach (['LD_PRELOAD', 'ASAN_OPTIONS', 'UBSAN_OPTIONS', 'LSAN_OPTIONS', 'USE_ZEND_ALLOC', 'ZEND_DONT_UNLOAD_MODULES'] as $name) {
    unset($environment[$name]);
}

$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/packages/http-client/tests/Support/Quic/ext-lifetime-server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, $environment);
$ports = json_decode((string) fgets($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
$taken = array_merge(...array_map(static fn(int|array $port): array => (array) $port, array_values($ports)));

do {
    $closed = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $name = (string) stream_socket_get_name($closed, false);
    $ports['closed'] = (int) substr($name, (int) strrpos($name, ':') + 1);
    fclose($closed);
} while (in_array($ports['closed'], $taken, true));

function lifetimeConnect(int $port): Connection
{
    return Connection::connect('127.0.0.1', $port, '127.0.0.1', ['h3'], [
        'maxIdleTimeout' => 30_000,
        'initialMaxData' => 16_777_216,
        'initialMaxStreamDataBidiLocal' => 4_194_304,
        'initialMaxStreamDataBidiRemote' => 0,
        'initialMaxStreamDataUni' => 1_048_576,
        'initialMaxStreamsBidi' => 0,
        'initialMaxStreamsUni' => 16,
        'ackDelayExponent' => 3,
        'maxAckDelay' => 25,
        'activeConnectionIdLimit' => 4,
    ]);
}

function lifetimeDrive(Connection $connection, Closure $done, float $seconds = 5): void
{
    $deadline = microtime(true) + $seconds;

    while (true) {
        try {
            $connection->process();
        } catch (Exception) {
            return;
        }

        if ($done($connection) || microtime(true) > $deadline) {
            return;
        }

        $socket = $connection->socket();

        if (!is_resource($socket)) {
            return;
        }

        $read = [$socket];
        $write = null;
        $except = null;
        @stream_select($read, $write, $except, 0, 20_000);
    }
}

function lifetimeFailure(Connection $connection, float $seconds = 5): ?Exception
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) <= $deadline) {
        try {
            $connection->process();
        } catch (Exception $failure) {
            return $failure;
        }

        $read = [$connection->socket()];
        $write = null;
        $except = null;
        @stream_select($read, $write, $except, 0, 20_000);
    }

    return null;
}

function lifetimeEvent(?Exception $failure): string
{
    $names = [Exception::REFUSED => 'REFUSED', Exception::UNREACHABLE => 'UNREACHABLE', Exception::VERSION_NEGOTIATION => 'VERSION_NEGOTIATION', Exception::HANDSHAKE => 'HANDSHAKE', Exception::PROTOCOL => 'PROTOCOL', Exception::PEER_CLOSED => 'PEER_CLOSED', Exception::CLOSED => 'CLOSED', Exception::IDLE => 'IDLE', Exception::STATELESS_RESET => 'STATELESS_RESET'];

    if ($failure === null) {
        return 'no failure';
    }

    return ($names[$failure->event] ?? 'event ' . $failure->event) . match ($failure->event) {
        Exception::PROTOCOL => ' 0x' . dechex((int) $failure->error),
        Exception::HANDSHAKE => ' with alert ' . $failure->alert,
        default => '',
    };
}

function lifetimeUnreachable(Connection $connection): ?Exception
{
    lifetimeDrive(lifetimeEstablished($connection), static fn(Connection $connection): bool => in_array(3, $connection->incoming(), true));
    usleep(50_000);
    $connection->write((int) $connection->openBidirectional(), 'anyone there?');

    return lifetimeFailure($connection);
}

function lifetimePending(Connection $connection): Connection
{
    lifetimeDrive($connection, static fn(Connection $connection): bool => $connection->pendingCertificates() !== null);

    return $connection;
}

function lifetimeEstablished(Connection $connection): Connection
{
    lifetimePending($connection)->verdict(null);
    lifetimeDrive($connection, static fn(Connection $connection): bool => $connection->established());

    return $connection;
}

function lifetimeEcho(Connection $connection, array $payloads): array
{
    $received = [];

    foreach ($payloads as $payload) {
        $id = (int) $connection->openBidirectional();
        $connection->write($id, $payload, true);
        $received[$id] = '';
    }

    lifetimeDrive($connection, static function (Connection $connection) use (&$received): bool {
        $finished = true;

        foreach ($received as $id => $bytes) {
            $received[$id] .= $connection->read($id);
            $finished = $connection->finished($id) && $finished;
        }

        return $finished;
    });

    return array_values($received);
}

$scenarios = [
    'dropped before any answer' => ['trusted', static function (Closure $connect): string {
        $connection = $connect();

        return $connection->answered() ? 'answered' : 'unanswered';
    }],
    'dropped while a chain is pending' => ['trusted', static function (Closure $connect): string {
        return lifetimePending($connect())->pendingCertificates() !== null ? 'pending' : 'not pending';
    }],
    'accepted, dropped before the next process()' => ['trusted', static function (Closure $connect): string {
        lifetimePending($connect())->verdict(null);

        return 'accepted';
    }],
    'established, dropped' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());

        return $connection->established() ? 'established with ' . $connection->alpn() : 'not established';
    }],
    'established, then close()' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $connection->close(0x100, 'done');

        return $connection->closed() ? 'closed' : 'open';
    }],
    'close() twice' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $connection->close(0x100, 'once');
        $connection->close(0x101, 'twice');

        try {
            $connection->process();
        } catch (Exception $e) {
            return 'closed with 0x' . dechex((int) $e->error) . ' ' . $e->reason;
        }

        return 'open';
    }],
    'rejected verdict' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimePending($connect());
        $connection->verdict(48, 'rejected');

        try {
            $connection->process();
        } catch (Exception $e) {
            return 'failed with alert ' . $e->alert;
        }

        return 'not failed';
    }],
    'no application protocol' => ['no-alpn', static function (Closure $connect): string {
        $connection = $connect();
        lifetimeDrive($connection, static fn(Connection $connection): bool => $connection->closed());

        try {
            $connection->established();
        } catch (Exception $e) {
            return 'refused with alert ' . $e->alert;
        }

        return 'not refused';
    }],
    'socket() outlives its connection' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $socket = $connection->socket();
        unset($connection);
        gc_collect_cycles();
        $read = [$socket];
        $write = null;
        $except = null;
        $selected = stream_select($read, $write, $except, 0);
        fclose($socket);

        return $selected === false ? 'socket unusable' : 'socket usable';
    }],
    'socket fclose()d while a chain is pending' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimePending($connect());
        fclose($connection->socket());

        try {
            $connection->process();
        } catch (Exception $failure) {
            $again = lifetimeEvent(lifetimeFailure($connection));

            return sprintf('%s with %s error code, %s, then %s again, closed %s', lifetimeEvent($failure), $failure->error === null ? 'no' : 'an', $failure->getMessage(), $again, var_export($connection->closed(), true));
        }

        return 'no failure';
    }],
    'dropped with unread data on a stream' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $unread = (int) $connection->openBidirectional();
        $connection->write($unread, str_repeat('u', 10_000), true);

        return 'echoed ' . implode(', ', lifetimeEcho($connection, ['ping']));
    }],
    'dropped with written data not yet sent' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());

        return 'accepted ' . $connection->write((int) $connection->openBidirectional(), str_repeat('s', 200_000), true);
    }],
    'dropped with sent data not yet acknowledged' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());

        return 'accepted ' . $connection->write((int) $connection->openBidirectional(), str_repeat('a', 1_000));
    }],
    'dropped with an incoming stream never listed' => ['pushing', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());

        return 'echoed ' . implode(', ', lifetimeEcho($connection, ['ping']));
    }],
    'dropped with an incoming stream listed and unread' => ['pushing', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $incoming = [];
        lifetimeDrive($connection, static function (Connection $connection) use (&$incoming): bool {
            array_push($incoming, ...$connection->incoming());

            return $incoming !== [];
        });

        return 'listed ' . implode(', ', $incoming);
    }],
    'dropped after reset()' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'abc');
        $connection->reset($id, 0x10);
        lifetimeDrive($connection, static fn(): bool => false, 0.2);

        return 'writable ' . $connection->writable($id) . ' after reset()';
    }],
    'dropped after stop()' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'abc');
        $echoed = '';
        lifetimeDrive($connection, static function (Connection $connection) use ($id, &$echoed): bool {
            $echoed .= $connection->read($id);

            return $echoed === 'abc';
        });
        $connection->stop($id, 0x11);
        lifetimeDrive($connection, static fn(Connection $connection): bool => $connection->resetReceived($id) !== null);

        return 'echoed ' . $echoed . ', then reset with 0x' . dechex((int) $connection->resetReceived($id));
    }],
    'a stream fully read and finished' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $echoed = lifetimeEcho($connection, ['ping']);
        lifetimeDrive($connection, static fn(): bool => false, 0.2);

        return 'echoed ' . implode(', ', $echoed) . ', finished ' . json_encode($connection->finished(0));
    }],
    'a peer close with data still buffered, read, then dropped' => ['closing', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $failure = lifetimeFailure($connection);

        return lifetimeEvent($failure) . ', read ' . $connection->read(3);
    }],
    'a peer close with data still buffered, dropped unread' => ['closing', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure(lifetimeEstablished($connect())));
    }],
    'a stateless reset with data still buffered, read, then dropped' => ['resetting', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $failure = lifetimeFailure($connection);

        return lifetimeEvent($failure) . ', read ' . $connection->read(3);
    }],
    'a stateless reset with data still buffered, dropped unread' => ['resetting', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure(lifetimeEstablished($connect())));
    }],
    'a refusal, dropped' => ['closed', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure($connect(), 2));
    }],
    'an idle timeout with data still buffered, dropped unread' => ['idle', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure(lifetimeEstablished($connect())));
    }],
    'data past the stream window with data still buffered, dropped unread' => ['window', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure(lifetimeEstablished($connect())));
    }],
    'a 17th unidirectional stream with data still buffered, dropped unread' => ['limit', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure(lifetimeEstablished($connect())));
    }],
    'unreachable after the handshake with data still buffered, read, then dropped' => ['unreachable', static function (Closure $connect): string {
        $connection = $connect();
        $failure = lifetimeUnreachable($connection);

        return lifetimeEvent($failure) . ', read ' . $connection->read(3);
    }],
    'unreachable after the handshake with data still buffered, dropped unread' => ['unreachable', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeUnreachable($connect()));
    }],
    'a Version Negotiation without version 1, dropped' => ['versions', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure($connect(), 2));
    }],
    'an application protocol the client did not offer, dropped' => ['h2', static function (Closure $connect): string {
        return lifetimeEvent(lifetimeFailure($connect(), 2));
    }],
    'many streams opened and finished on one connection' => ['trusted', static function (Closure $connect): string {
        $connection = lifetimeEstablished($connect());
        $echoed = 0;

        for ($batch = 0; $batch < 15; ++$batch) {
            $payloads = array_map(static fn(int $stream): string => 'stream ' . $stream, range($batch * 20, $batch * 20 + 19));
            $echoed += count(array_intersect_assoc(lifetimeEcho($connection, $payloads), $payloads));
        }

        return $echoed . ' echoed';
    }],
];

foreach ($scenarios as $name => [$server, $scenario]) {
    $results = [];

    for ($round = 0; $round < 2; ++$round) {
        $results[] = $scenario(static function () use (&$ports, $server): Connection {
            return lifetimeConnect(is_array($ports[$server]) ? (int) array_shift($ports[$server]) : $ports[$server]);
        });
        gc_collect_cycles();
    }

    echo $name, ': ', implode(', ', array_unique($results)), "\n";
}

fclose($pipes[0]);
fclose($pipes[1]);
echo 'server exited with ', proc_close($process), "\n";
?>
--EXPECT--
dropped before any answer: unanswered
dropped while a chain is pending: pending
accepted, dropped before the next process(): accepted
established, dropped: established with h3
established, then close(): closed
close() twice: closed with 0x100 once
rejected verdict: failed with alert 48
no application protocol: refused with alert 120
socket() outlives its connection: socket usable
socket fclose()d while a chain is pending: CLOSED with no error code, the UDP socket was closed outside the connection, then CLOSED again, closed true
dropped with unread data on a stream: echoed ping
dropped with written data not yet sent: accepted 200000
dropped with sent data not yet acknowledged: accepted 1000
dropped with an incoming stream never listed: echoed ping
dropped with an incoming stream listed and unread: listed 3
dropped after reset(): writable 0 after reset()
dropped after stop(): echoed abc, then reset with 0x11
a stream fully read and finished: echoed ping, finished true
a peer close with data still buffered, read, then dropped: PEER_CLOSED, read buffered before the failure
a peer close with data still buffered, dropped unread: PEER_CLOSED
a stateless reset with data still buffered, read, then dropped: STATELESS_RESET, read buffered before the failure
a stateless reset with data still buffered, dropped unread: STATELESS_RESET
a refusal, dropped: REFUSED
an idle timeout with data still buffered, dropped unread: IDLE
data past the stream window with data still buffered, dropped unread: PROTOCOL 0x3
a 17th unidirectional stream with data still buffered, dropped unread: PROTOCOL 0x4
unreachable after the handshake with data still buffered, read, then dropped: UNREACHABLE, read buffered before the failure
unreachable after the handshake with data still buffered, dropped unread: UNREACHABLE
a Version Negotiation without version 1, dropped: VERSION_NEGOTIATION
an application protocol the client did not offer, dropped: HANDSHAKE with alert 50
many streams opened and finished on one connection: 300 echoed
server exited with 0
