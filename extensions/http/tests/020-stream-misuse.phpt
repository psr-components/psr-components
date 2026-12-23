--TEST--
Stream calls that name a stream the client cannot use throw LogicException with the PHP path's texts before the handshake completes
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;

$silent = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
$name = stream_socket_get_name($silent, false);
$connection = Connection::connect('127.0.0.1', (int) substr($name, strrpos($name, ':') + 1), '127.0.0.1', ['h3'], [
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

$calls = [
    'write(0)' => static fn() => $connection->write(0, 'x'),
    'write(0) with FIN' => static fn() => $connection->write(0, '', true),
    'write(3)' => static fn() => $connection->write(3, 'x'),
    'writable(0)' => static fn() => $connection->writable(0),
    'reset(0)' => static fn() => $connection->reset(0, 1),
    'read(2)' => static fn() => $connection->read(2),
    'read(0)' => static fn() => $connection->read(0),
    'finished(2)' => static fn() => $connection->finished(2),
    'resetReceived(2)' => static fn() => $connection->resetReceived(2),
    'stop(2)' => static fn() => $connection->stop(2, 1),
    'read(3)' => static fn() => $connection->read(3),
    'finished(3)' => static fn() => $connection->finished(3),
    'resetReceived(3)' => static fn() => $connection->resetReceived(3),
    'stopReceived(0)' => static fn() => $connection->stopReceived(0),
    'openBidirectional()' => static fn() => $connection->openBidirectional(),
    'openUnidirectional()' => static fn() => $connection->openUnidirectional(),
    'availableBidirectional()' => static fn() => $connection->availableBidirectional(),
    'incoming()' => static fn() => $connection->incoming(),
];

foreach ($calls as $call => $run) {
    try {
        $result = json_encode($run());
        echo $call, ' = ', $result, "\n";
    } catch (LogicException $e) {
        echo $call, ' threw ', $e::class, ': ', $e->getMessage(), "\n";
    }
}

fclose($silent);
?>
--EXPECT--
write(0) threw LogicException: Stream 0 is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.
write(0) with FIN threw LogicException: Stream 0 is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.
write(3) threw LogicException: Stream 3 is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.
writable(0) threw LogicException: Stream 0 is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.
reset(0) threw LogicException: Stream 0 is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.
read(2) threw LogicException: Stream 2 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.
read(0) threw LogicException: Stream 0 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.
finished(2) threw LogicException: Stream 2 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.
resetReceived(2) threw LogicException: Stream 2 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.
stop(2) threw LogicException: Stream 2 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.
read(3) = ""
finished(3) = false
resetReceived(3) = null
stopReceived(0) = null
openBidirectional() = null
openUnidirectional() = null
availableBidirectional() = 0
incoming() = []
