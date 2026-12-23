--TEST--
A connection to a closed loopback UDP port fails as REFUSED once the ICMP port unreachable arrives, with no answer and closed
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

$probe = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
$name = (string) stream_socket_get_name($probe, false);
$port = (int) substr($name, (int) strrpos($name, ':') + 1);
fclose($probe);

$connection = Connection::connect('127.0.0.1', $port, '127.0.0.1', ['h3'], [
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
$deadline = microtime(true) + 2;
$failure = null;

while ($failure === null && microtime(true) < $deadline) {
    $read = [$connection->socket()];
    $write = null;
    $except = null;
    stream_select($read, $write, $except, 0, 50_000);

    try {
        $connection->process();
    } catch (Exception $caught) {
        $failure = $caught;
    }
}

var_dump($failure?->event === Exception::REFUSED, $connection->answered(), $connection->closed());

try {
    $connection->read(3);
} catch (Exception $again) {
    var_dump($again->event === Exception::REFUSED);
}
?>
--EXPECT--
bool(true)
bool(false)
bool(true)
bool(true)
