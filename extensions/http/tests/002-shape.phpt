--TEST--
Connection is created only by connect(), cannot be cloned or serialized, and mirrors QuicConnection
--FILE--
<?php
use PsrComponents\Http\Ext\Quic\Connection;

try {
    new Connection();
} catch (Error $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
}

$class = new ReflectionClass(Connection::class);
var_dump($class->isCloneable());

try {
    unserialize('O:' . strlen(Connection::class) . ':"' . Connection::class . '":0:{}');
} catch (Exception $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
}

try {
    Connection::connect('localhost', 443, 'localhost', ['h3'], []);
} catch (Error $e) {
    echo $e::class, ': ', $e->getMessage(), "\n";
}

$expected = [
    'alpn',
    'answered',
    'availableBidirectional',
    'close',
    'closed',
    'connect',
    'established',
    'finished',
    'incoming',
    'keepAlive',
    'nextTimer',
    'openBidirectional',
    'openUnidirectional',
    'pendingCertificates',
    'process',
    'read',
    'reset',
    'resetReceived',
    'socket',
    'stop',
    'stopReceived',
    'verdict',
    'writable',
    'write',
];
$names = array_map(static fn (ReflectionMethod $method): string => $method->getName(), $class->getMethods(ReflectionMethod::IS_PUBLIC));
sort($names);
var_dump($names === $expected, array_values(array_diff($expected, $names)), array_values(array_diff($names, $expected)));
?>
--EXPECT--
Error: Call to private PsrComponents\Http\Ext\Quic\Connection::__construct() from global scope
bool(false)
Exception: Unserialization of 'PsrComponents\Http\Ext\Quic\Connection' is not allowed
Error: psr_http: connect is not built yet
bool(true)
array(0) {
}
array(0) {
}
