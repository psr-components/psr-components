--TEST--
psr_http loads and registers the QUIC module's API version, Connection and Exception
--FILE--
<?php
var_dump(extension_loaded('psr_http'), PsrComponents\Http\Ext\Quic\API_VERSION);
var_dump((new ReflectionClass(PsrComponents\Http\Ext\Quic\Connection::class))->isFinal());
var_dump(PsrComponents\Http\Ext\Quic\Exception::STATELESS_RESET);
?>
--EXPECT--
bool(true)
int(1)
bool(true)
int(11)
