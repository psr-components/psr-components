--TEST--
With only OpenSSL's null provider active, connect() throws an Exception or the module refuses to load, and nothing crashes
--SKIPIF--
<?php
$directory = sys_get_temp_dir() . '/psr-http-null-provider-skip-' . getmypid();
@mkdir($directory);
file_put_contents($directory . '/openssl.cnf', "openssl_conf = openssl_init\n[openssl_init]\nproviders = provider_sect\n[provider_sect]\nnull = null_sect\n[null_sect]\nactivate = 1\n");
$environment = getenv();
unset($environment['LD_PRELOAD']);
$environment['OPENSSL_CONF'] = $directory . '/openssl.cnf';
$process = proc_open([getenv('TEST_PHP_EXECUTABLE') ?: PHP_BINARY, '-n', '-r', 'echo "started";'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
$output = stream_get_contents($pipes[1]);
fclose($pipes[1]);
proc_close($process);
unlink($directory . '/openssl.cnf');
rmdir($directory);
if ($output !== 'started') {
    echo 'skip PHP itself cannot start with only the null provider: ', trim((string) $output);
}
?>
--FILE--
<?php
$directory = sys_get_temp_dir() . '/psr-http-null-provider-' . getmypid();
@mkdir($directory);
$config = $directory . '/openssl.cnf';
$script = $directory . '/child.php';
file_put_contents($config, "openssl_conf = openssl_init\n[openssl_init]\nproviders = provider_sect\n[provider_sect]\nnull = null_sect\n[null_sect]\nactivate = 1\n");
file_put_contents($script, <<<'PHP'
<?php
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

if (!extension_loaded('psr_http')) {
    echo "not loaded\n";
    exit(0);
}

$silent = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
$name = stream_socket_get_name($silent, false);

try {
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
    echo "connected\n";
} catch (Exception $e) {
    echo 'exception ', $e->event, ' ', $e->reason !== '' ? 'with a reason' : 'without a reason', "\n";
}
PHP);
$environment = getenv();
unset($environment['LD_PRELOAD']);
$environment['OPENSSL_CONF'] = $config;
$process = proc_open([getenv('TEST_PHP_EXECUTABLE') ?: PHP_BINARY, '-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=psr_http', $script], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
$output = trim((string) stream_get_contents($pipes[1]));
fclose($pipes[1]);
$status = proc_close($process);
unlink($config);
unlink($script);
rmdir($directory);
$refused = str_contains($output, 'psr_http') && str_contains($output, 'not loaded');
$threw = preg_match('/^exception \d+ with a reason$/', $output) === 1;
echo $status === 0 && ($refused || $threw) ? "ok\n" : "status {$status}: {$output}\n";
?>
--EXPECT--
ok
