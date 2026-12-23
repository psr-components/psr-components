--TEST--
A normal build says it is not an interop build and writes no TLS key log, whatever SSLKEYLOGFILE names
--SKIPIF--
<?php
ob_start();
(new ReflectionExtension('psr_http'))->info();

if (str_contains((string) ob_get_clean(), 'interop build => yes')) {
    echo 'skip an interop build, made with --enable-psr-http-interop, writes the TLS key log';
}
?>
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;

ob_start();
(new ReflectionExtension('psr_http'))->info();
$info = (string) ob_get_clean();

$keyLog = sys_get_temp_dir() . '/psr-http-040-keys.log';
@unlink($keyLog);
putenv('SSLKEYLOGFILE=' . $keyLog);
$connection = Connection::connect('127.0.0.1', 9, '127.0.0.1', ['h3'], [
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
unset($connection);

var_dump(str_contains($info, 'interop build => no'), file_exists($keyLog));
?>
--CLEAN--
<?php
@unlink(sys_get_temp_dir() . '/psr-http-040-keys.log');
?>
--EXPECT--
bool(true)
bool(false)
