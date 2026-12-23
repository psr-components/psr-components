--TEST--
connect() validates its arguments, reports a host name that does not resolve, and throws an Exception whose fields are all set and read-only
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

function attempt(Closure $call): void
{
    try {
        $call();
        echo "no exception\n";
    } catch (Throwable $e) {
        echo $e::class, ': ', $e->getMessage(), "\n";
    }
}

try {
    Connection::connect('nohost.invalid', 443, 'nohost.invalid', ['h3'], $parameters);
    echo "no exception\n";
} catch (Exception $e) {
    var_dump($e->event === Exception::RESOLVE, $e->reason !== '', $e->getMessage() === $e->reason);

    foreach (['event', 'error', 'application', 'reason', 'alert', 'nanoseconds'] as $name) {
        $property = new ReflectionProperty($e, $name);
        echo $name, ': ', $property->isReadOnly() ? 'readonly' : 'writable', ', ', $property->isInitialized($e) ? 'initialised' : 'uninitialised', ', ', get_debug_type($e->{$name}), "\n";
        attempt(static function () use ($e, $name): void {
            $e->{$name} = $e->{$name};
        });
    }
}

foreach (array_keys($parameters) as $key) {
    $missing = $parameters;
    unset($missing[$key]);
    attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', ['h3'], $missing));
    $text = $parameters;
    $text[$key] = (string) $parameters[$key];
    attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', ['h3'], $text));
}

foreach ([['maxIdleTimeout', -1], ['initialMaxData', 1 << 62], ['initialMaxStreamsUni', (1 << 60) + 1], ['ackDelayExponent', 21], ['maxAckDelay', 16_384], ['activeConnectionIdLimit', 1], ['activeConnectionIdLimit', 9]] as [$key, $value]) {
    $outside = $parameters;
    $outside[$key] = $value;
    attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', ['h3'], $outside));
}

attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', [], $parameters));
attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', [str_repeat('a', 256)], $parameters));
attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', [''], $parameters));
attempt(static fn() => Connection::connect('127.0.0.1', 443, 'localhost', [3], $parameters));
attempt(static fn() => Connection::connect('127.0.0.1', 0, 'localhost', ['h3'], $parameters));
attempt(static fn() => Connection::connect('127.0.0.1', 65_536, 'localhost', ['h3'], $parameters));
attempt(static fn() => Connection::connect("127.0.0.1\0", 443, 'localhost', ['h3'], $parameters));
attempt(static fn() => Connection::connect('127.0.0.1', 443, "local\0host", ['h3'], $parameters));
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
event: readonly, initialised, int
Error: Cannot modify readonly property PsrComponents\Http\Ext\Quic\Exception::$event
error: readonly, initialised, null
Error: Cannot modify readonly property PsrComponents\Http\Ext\Quic\Exception::$error
application: readonly, initialised, bool
Error: Cannot modify readonly property PsrComponents\Http\Ext\Quic\Exception::$application
reason: readonly, initialised, string
Error: Cannot modify readonly property PsrComponents\Http\Ext\Quic\Exception::$reason
alert: readonly, initialised, null
Error: Cannot modify readonly property PsrComponents\Http\Ext\Quic\Exception::$alert
nanoseconds: readonly, initialised, null
Error: Cannot modify readonly property PsrComponents\Http\Ext\Quic\Exception::$nanoseconds
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "maxIdleTimeout" with an int from 0 to 4611686018427
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "maxIdleTimeout" with an int from 0 to 4611686018427
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxData" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxData" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamDataBidiLocal" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamDataBidiLocal" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamDataBidiRemote" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamDataBidiRemote" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamDataUni" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamDataUni" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamsBidi" with an int from 0 to 1152921504606846976
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamsBidi" with an int from 0 to 1152921504606846976
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamsUni" with an int from 0 to 1152921504606846976
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamsUni" with an int from 0 to 1152921504606846976
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "ackDelayExponent" with an int from 0 to 20
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "ackDelayExponent" with an int from 0 to 20
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "maxAckDelay" with an int from 0 to 16383
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "maxAckDelay" with an int from 0 to 16383
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "activeConnectionIdLimit" with an int from 2 to 8
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "activeConnectionIdLimit" with an int from 2 to 8
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "maxIdleTimeout" with an int from 0 to 4611686018427
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxData" with an int from 0 to 4611686018427387903
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "initialMaxStreamsUni" with an int from 0 to 1152921504606846976
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "ackDelayExponent" with an int from 0 to 20
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "maxAckDelay" with an int from 0 to 16383
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "activeConnectionIdLimit" with an int from 2 to 8
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #5 ($parameters) must have the key "activeConnectionIdLimit" with an int from 2 to 8
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #4 ($alpn) must not be empty
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #4 ($alpn) must hold only strings of 1 to 255 bytes
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #4 ($alpn) must hold only strings of 1 to 255 bytes
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #4 ($alpn) must hold only strings of 1 to 255 bytes
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #2 ($port) must be between 1 and 65535
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #2 ($port) must be between 1 and 65535
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #1 ($host) must not contain any null bytes
ValueError: PsrComponents\Http\Ext\Quic\Connection::connect(): Argument #3 ($serverName) must not contain any null bytes
