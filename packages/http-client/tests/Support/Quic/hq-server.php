<?php

declare(strict_types=1);

use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\HqApp;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

$config = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
Certificates::useAuthority($config['authority']);
$app = new HqApp($config['directory'], $argv[2]);
$accept = static fn(): TestServer => new TestServer(
    new Tls13Server(CipherSuite::from($config['suite']), 'hq-interop', ipAddress: true),
    parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => $config['maxStreams']]),
    echo: false,
);

Tasks::run(static function () use ($accept, $app, $config): void {
    $udp = UdpServer::start($accept(), $app->serve(...), $accept, host: $config['host']);
    fwrite(STDOUT, $udp->port . "\n");
    fflush(STDOUT);
    Task::sleep(600);
});
