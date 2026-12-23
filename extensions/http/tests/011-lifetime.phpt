--TEST--
A Connection is freed safely in every state, its socket outlives it, and after close() it stays closed
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

$parameters = [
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
];
$silent = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
$name = stream_socket_get_name($silent, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
$open = static fn(): Connection => Connection::connect('127.0.0.1', $port, '127.0.0.1', ['h3'], $parameters);

$connection = $open();
unset($connection);
gc_collect_cycles();
echo "ok unset at once\n";

$connection = $open();
$socket = $connection->socket();
$same = $socket === $connection->socket();
unset($connection);
gc_collect_cycles();
$read = [$socket];
$write = null;
$except = null;
$selected = stream_select($read, $write, $except, 0, 100_000);
echo $same && is_int($selected) && fclose($socket) ? "ok socket outlives its connection\n" : "socket broken\n";

$connection = $open();
$connection->close(0x100, 'bye');
$connection->close(0x100, 'again');
echo $connection->closed() ? "ok close twice\n" : "not closed\n";

$events = [];

foreach (['process', 'established', 'alpn'] as $method) {
    try {
        $connection->{$method}();
        $events[] = 'none';
    } catch (Exception $e) {
        $events[] = $e->event === Exception::CLOSED && $e->error === 0x100 && $e->reason === 'bye' ? 'closed' : 'other';
    }
}

echo $events === ['closed', 'closed', 'closed'] && $connection->closed() && !$connection->answered() && !is_resource($connection->socket()) ? "ok closed for good\n" : "still usable\n";
unset($connection);

$connection = $open();

try {
    $connection->verdict(null);
    echo "no exception\n";
} catch (LogicException $e) {
    echo $e->getMessage() === 'There is no certificate chain waiting for a verdict; call verdict() only after pendingCertificates() returned one.' && $connection->pendingCertificates() === null ? "ok verdict without a chain\n" : "wrong message\n";
}

try {
    $copy = clone $connection;
    echo "cloned\n";
} catch (Error $e) {
    echo $e->getMessage() === 'Trying to clone an uncloneable object of class PsrComponents\\Http\\Ext\\Quic\\Connection' ? "ok clone refused\n" : $e->getMessage() . "\n";
}

try {
    serialize($connection);
    echo "serialized\n";
} catch (Exception|\Exception $e) {
    echo $e->getMessage() === "Serialization of 'PsrComponents\\Http\\Ext\\Quic\\Connection' is not allowed" ? "ok serialize refused\n" : $e->getMessage() . "\n";
}

fclose($silent);
?>
--EXPECT--
ok unset at once
ok socket outlives its connection
ok close twice
ok closed for good
ok verdict without a chain
ok clone refused
ok serialize refused
