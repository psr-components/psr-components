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

function redirectTo(string $location, int $status = 302): Reply
{
    return Reply::with("HTTP/1.1 {$status} Moved\r\nLocation: {$location}\r\nContent-Length: 0\r\n\r\n");
}

function arrived(): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 7\r\n\r\narrived");
}

it('follows redirects over the same connection', function (): void {
    $server = TestServer::start([[redirectTo('/b'), arrived()]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri('/a')));

    expect((string) $response->getBody())->toBe('arrived')
        ->and(array_map(static fn(string $raw): string => strtok($raw, "\r"), $server->received()))->toBe(['GET /a HTTP/1.1', 'GET /b HTTP/1.1']);
});

it('follows a redirect for a GET whose foreign pipe reports no bytes', function (): void {
    $server = TestServer::start([[redirectTo('/b', 307), arrived()]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri('/a'), [], new UnsizedStream('', 0)));

    expect((string) $response->getBody())->toBe('arrived')
        ->and(array_map(static fn(string $raw): string => strtok($raw, "\r"), $server->received()))->toBe(['GET /a HTTP/1.1', 'GET /b HTTP/1.1'])
        ->and(implode('', $server->received()))->not->toContain('Transfer-Encoding');
});

it('returns the last redirect once the limit is reached', function (int $limit, string $location): void {
    $server = TestServer::start([[...array_map(static fn(int $hop): Reply => redirectTo("/{$hop}"), range(1, 7)), arrived()]]);
    $response = new Client(redirects: $limit)->sendRequest(new Request('GET', $server->uri('/0')));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaderLine('Location'))->toBe($location)
        ->and($server->received())->toHaveCount($limit + 1);
})->with([
    'none' => [0, '/1'],
    'two' => [2, '/3'],
    'the default five' => [5, '/6'],
]);

it('returns a redirect whose Location names no host', function (): void {
    $server = TestServer::start([[redirectTo('http:///elsewhere')]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri('/a')));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaderLine('Location'))->toBe('http:///elsewhere')
        ->and($server->received())->toHaveCount(1);
});

it('drops credentials on its way to another origin', function (): void {
    $target = TestServer::start([[arrived()]]);
    $server = TestServer::start([[redirectTo('http://localhost:' . $target->port() . '/b')]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri('/a'), ['Authorization' => 'Bearer secret', 'Cookie' => 'id=1', 'X-Api-Key' => 'sk_live_123', 'X-Other' => 'stays']));

    expect((string) $response->getBody())->toBe('arrived')
        ->and($server->received()[0])->toContain('Authorization: Bearer secret')->toContain('X-Api-Key: sk_live_123')
        ->and($target->received()[0])->toStartWith("GET /b HTTP/1.1\r\nHost: localhost:{$target->port()}\r\n")
        ->toContain('X-Other: stays')
        ->not->toContain('Authorization')
        ->not->toContain('Cookie')
        ->not->toContain('X-Api-Key');
});

it('drops the credential headers you name on its way to another origin', function (): void {
    $target = TestServer::start([[arrived()]]);
    $server = TestServer::start([[redirectTo('http://localhost:' . $target->port() . '/b')]]);
    $client = new Client(credentialHeaders: ['x-jfrog-art-api', 'X-OVH-CONSUMER']);
    $response = $client->sendRequest(new Request('GET', $server->uri('/a'), ['X-JFrog-Art-Api' => 'AKCp8', 'X-Ovh-Consumer' => 'ck', 'X-Other' => 'stays']));

    expect((string) $response->getBody())->toBe('arrived')
        ->and($server->received()[0])->toContain('X-JFrog-Art-Api: AKCp8')->toContain('X-Ovh-Consumer: ck')
        ->and($target->received()[0])->toContain('X-Other: stays')
        ->not->toContain('X-JFrog-Art-Api')
        ->not->toContain('X-Ovh-Consumer');
});

it('reports a failure on a later hop with the request for that hop', function (): void {
    $closed = 'http://127.0.0.1:' . TestServer::closedPort() . '/gone';
    $server = TestServer::start([[redirectTo($closed)]]);

    try {
        new Client()->sendRequest(new Request('GET', $server->uri('/a')));
        $this->fail('The second hop should have failed.');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Connect)
            ->and((string) $error->getRequest()->getUri())->toBe($closed);
    }
});

it('measures the timeout across every hop', function (): void {
    $server = TestServer::start([[redirectTo('/b'), Reply::silent()]]);
    $started = hrtime(true);

    try {
        new Client(timeout: 0.4)->sendRequest(new Request('GET', $server->uri('/a')));
        $this->fail('The second hop should have timed out.');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Timeout)
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0);
    }
});
