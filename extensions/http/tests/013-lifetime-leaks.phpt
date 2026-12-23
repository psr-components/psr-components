--TEST--
Connections against a real server, in a process where no Fiber runs, are freed in every lifetime state without a leak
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

function lifetimeDrive(Connection $connection, Closure $done): void
{
    $deadline = microtime(true) + 5;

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
        $connection->process();

        return $connection->pendingCertificates() !== null ? 'still pending' : 'not pending';
    }],
];

foreach ($scenarios as $name => [$server, $scenario]) {
    $results = [];

    for ($round = 0; $round < 2; ++$round) {
        $results[] = $scenario(static fn(): Connection => lifetimeConnect($ports[$server]));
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
socket fclose()d while a chain is pending: still pending
server exited with 0
