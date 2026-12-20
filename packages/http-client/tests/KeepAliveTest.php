<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function okay(string $extra = ''): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n{$extra}\r\nok");
}

it('reuses one connection for requests to the same origin', function (): void {
    $server = TestServer::start([[okay(), okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri('/a')));
    $client->sendRequest(new Request('GET', $server->uri('/b')));

    expect(array_map(count(...), $server->connections()))->toBe([2]);
});

it('opens a new connection when the last one cannot be reused', function (Reply $first): void {
    $server = TestServer::start([[$first, okay()], [okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri('/a')));
    $response = $client->sendRequest(new Request('GET', $server->uri('/b')));

    expect((string) $response->getBody())->toBe('ok')
        ->and(array_map(count(...), $server->connections()))->toBe([1, 1]);
})->with([
    'Connection: close' => [fn(): Reply => okay("Connection: close\r\n")],
    'HTTP/1.0' => [fn(): Reply => Reply::with("HTTP/1.0 200 OK\r\nContent-Length: 2\r\n\r\nok")],
    'body read until close' => [fn(): Reply => Reply::with("HTTP/1.1 200 OK\r\n\r\nok")->thenClose()],
    'bytes after the body' => [fn(): Reply => Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nokEXTRA")],
    'closed by the server' => [fn(): Reply => okay()->thenClose()],
    'HTTP/1.0 with Transfer-Encoding' => [fn(): Reply => Reply::with("HTTP/1.0 200 OK\r\nConnection: keep-alive\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nok\r\n0\r\n\r\n")],
]);

it('does not reuse a connection the request asked to close', function (string $header): void {
    $server = TestServer::start([[okay(), okay()], [okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri('/a'), ['Connection' => $header]));
    $client->sendRequest(new Request('GET', $server->uri('/b')));

    expect(array_map(count(...), $server->connections()))->toBe([1, 1]);
})->with(['close', 'Keep-Alive, CLOSE']);

it('keeps HTTP/1.0 connections that ask to stay open', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.0 200 OK\r\nConnection: keep-alive\r\nContent-Length: 2\r\n\r\nok"), okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri()));
    $client->sendRequest(new Request('GET', $server->uri()));

    expect(array_map(count(...), $server->connections()))->toBe([2]);
});

it('discards a connection after an error', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/2 200 OK\r\n\r\n"), okay()], [okay()]]);
    $client = new Client();

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri())))->toThrow(\PsrComponents\Http\Client\Exceptions\ResponseError::class);
    expect((string) $client->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('ok')
        ->and(array_map(count(...), $server->connections()))->toBe([1, 1]);
});

it('sends a safe request again when a reused connection turns out to be closed', function (string $method): void {
    $server = TestServer::start([[okay(), Reply::closeAfterReading()], [okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri('/first')));
    $response = $client->sendRequest(new Request($method, $server->uri('/second')));

    expect($response->getStatusCode())->toBe(200)
        ->and(array_map(count(...), $server->connections()))->toBe([2, 1])
        ->and($server->connections()[1][0])->toStartWith("{$method} /second HTTP/1.1");
})->with(['GET', 'HEAD', 'PUT', 'DELETE']);

it('sends a foreign pipe reporting no bytes again only on a method without a body', function (string $method, bool $resent): void {
    $server = TestServer::start([[okay(), Reply::closeAfterReading()], [okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri('/first')));

    try {
        $status = $client->sendRequest(new Request($method, $server->uri('/second'), [], new UnsizedStream('', 0)))->getStatusCode();
    } catch (NetworkError $error) {
        $status = $error->failure;
    }

    expect($status)->toBe($resent ? 200 : NetworkFailure::Closed)
        ->and(array_map(count(...), $server->connections()))->toBe($resent ? [2, 1] : [2]);
})->with([
    'GET' => ['GET', true],
    'HEAD' => ['HEAD', true],
    'OPTIONS' => ['OPTIONS', true],
    'TRACE' => ['TRACE', true],
    'DELETE' => ['DELETE', false],
]);

it('does not send an unsafe request twice', function (): void {
    $server = TestServer::start([[okay(), Reply::closeAfterReading()], [okay()]]);
    $client = new Client();
    $client->sendRequest(new Request('GET', $server->uri('/first')));

    try {
        $client->sendRequest(new Request('POST', $server->uri('/second'), [], 'once'));
        $this->fail('The POST should have failed.');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Closed)
            ->and($error->sent)->toBeTrue()
            ->and(array_map(count(...), $server->connections()))->toBe([2]);
    }
});

it('does not resend after a timeout on a reused connection', function (): void {
    $server = TestServer::start([[okay(), Reply::silent()], [okay()]]);
    $client = new Client(timeout: 0.3);
    $client->sendRequest(new Request('GET', $server->uri('/first')));

    try {
        $client->sendRequest(new Request('GET', $server->uri('/second')));
        $this->fail('The second request should have timed out.');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Timeout)
            ->and(array_map(count(...), $server->connections()))->toBe([2]);
    }
});

it('does not share connections between clients', function (): void {
    $server = TestServer::start([[okay()], [okay()]]);
    new Client()->sendRequest(new Request('GET', $server->uri()));
    new Client()->sendRequest(new Request('GET', $server->uri()));

    expect(array_map(count(...), $server->connections()))->toBe([1, 1]);
});
