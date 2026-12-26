<?php

declare(strict_types=1);

use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Http3\H3App;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$config = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
Certificates::useAuthority($config['authority']);
$overrides = ['initialMaxStreamsBidi' => $config['maxStreams']] + ($config['idleTimeoutMs'] > 0 ? ['maxIdleTimeout' => $config['idleTimeoutMs']] : []) + (isset($config['window']) ? ['initialMaxData' => $config['window'], 'initialMaxStreamDataBidiRemote' => $config['window']] : []);
$app = new H3App($config['replies'], $argv[2], (string) base64_decode($config['control'], true), $config['documents'] ?? null);
$accept = static fn(): TestServer => new TestServer(
    new Tls13Server(trusted: $config['trusted'], ipAddress: true, retryCookie: $config['retryCookie'] ?? null),
    parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, $overrides),
    echo: false,
);

Tasks::run(static function () use ($accept, $app, $config): void {
    $udp = UdpServer::start($accept(), $app->serve(...), $accept, $config['port'], $config['handshakeDelayMs'], $config['stallHandshake'], $config['blackHole']);
    fwrite(STDOUT, $udp->port . "\n");
    fflush(STDOUT);
    Task::sleep(60);
});
