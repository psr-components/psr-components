<?php

declare(strict_types=1);

use PsrComponents\Async\Tests\Support\Installed;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;

afterEach(fn() => TestServer::stopAll());

it('sends a GET over plain HTTP/1.1 and reads its body in a process whose autoloader knows only the src of http-client, of its siblings and of the PSR packages', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello")]]);
    [$status, $stdout, $stderr] = Installed::run('http-client', <<<'PHP'
        use PsrComponents\Http\Client\Client;
        use PsrComponents\Http\Factory\HttpFactory;

        $response = new Client()->sendRequest(new HttpFactory()->createRequest('GET', $argv[1]));

        echo $response->getStatusCode(), ' ', $response->getProtocolVersion(), ' ', $response->getBody(), "\n";
        PHP, $server->uri('/'));

    expect($stdout . $stderr)->toBe("200 1.1 hello\n")
        ->and($status)->toBe(0);
});
