--TEST--
A Connection that connect() did not make, such as one PDOStatement::fetchObject() creates, behaves as a connection closed for good on every method
--EXTENSIONS--
pdo_sqlite
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

$pdo = new PDO('sqlite::memory:');
$connection = @$pdo->query('SELECT 1 AS x')->fetchObject(Connection::class);
echo get_debug_type($connection), "\n";

$calls = [
    'socket()' => static fn() => $connection->socket(),
    'nextTimer()' => static fn() => $connection->nextTimer(),
    'process()' => static fn() => $connection->process(),
    'established()' => static fn() => $connection->established(),
    'answered()' => static fn() => $connection->answered(),
    'alpn()' => static fn() => $connection->alpn(),
    'openBidirectional()' => static fn() => $connection->openBidirectional(),
    'availableBidirectional()' => static fn() => $connection->availableBidirectional(),
    'openUnidirectional()' => static fn() => $connection->openUnidirectional(),
    'write(0)' => static fn() => $connection->write(0, 'x', true),
    'writable(0)' => static fn() => $connection->writable(0),
    'read(0)' => static fn() => $connection->read(0),
    'finished(0)' => static fn() => $connection->finished(0),
    'incoming()' => static fn() => $connection->incoming(),
    'resetReceived(0)' => static fn() => $connection->resetReceived(0),
    'stopReceived(0)' => static fn() => $connection->stopReceived(0),
    'reset(0)' => static fn() => $connection->reset(0, 1),
    'stop(0)' => static fn() => $connection->stop(0, 1),
    'keepAlive(true)' => static fn() => $connection->keepAlive(true),
    'pendingCertificates()' => static fn() => $connection->pendingCertificates(),
    'verdict(null)' => static fn() => $connection->verdict(null),
    'close(-1)' => static fn() => $connection->close(-1),
    'close(0)' => static fn() => $connection->close(0, 'done'),
    'closed()' => static fn() => $connection->closed(),
    'process() after close()' => static fn() => $connection->process(),
];

foreach ($calls as $call => $run) {
    try {
        $result = json_encode($run());
        echo $call, ' = ', $result, "\n";
    } catch (Exception $e) {
        echo $call, ' threw ', $e::class, ' event ', $e->event, ' error ', json_encode($e->error), ' application ', json_encode($e->application), ' reason ', json_encode($e->reason), "\n";
    } catch (Throwable $e) {
        echo $call, ' threw ', $e::class, ': ', $e->getMessage(), "\n";
    }
}

unset($connection);
echo "freed\n";
?>
--EXPECT--
PsrComponents\Http\Ext\Quic\Connection
socket() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
nextTimer() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
process() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
established() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
answered() = false
alpn() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
openBidirectional() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
availableBidirectional() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
openUnidirectional() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
write(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
writable(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
read(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
finished(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
incoming() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
resetReceived(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
stopReceived(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
reset(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
stop(0) threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
keepAlive(true) = null
pendingCertificates() = null
verdict(null) threw LogicException: There is no certificate chain waiting for a verdict; call verdict() only after pendingCertificates() returned one.
close(-1) threw LogicException: -1 cannot be a QUIC variable-length integer; keep it between 0 and 2^62 - 1.
close(0) = null
closed() = true
process() after close() threw PsrComponents\Http\Ext\Quic\Exception event 9 error 0 application true reason ""
freed
