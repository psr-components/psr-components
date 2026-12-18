<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

it('fetches a token once for a whole batch', function (): void {
    $reply = Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\ntoken")->delayed(200_000);
    $server = TestServer::start(array_fill(0, 9, [$reply, $reply, $reply]));
    $cache = new MemoryPool();
    $client = new readonly class ($cache, new Client(), $server) implements ClientInterface {
        public function __construct(private MemoryPool $cache, private ClientInterface $inner, private TestServer $server) {}

        #[Override]
        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $token = $this->cache->get('token', fn(): string => (string) $this->inner->sendRequest(new Request('GET', $this->server->uri('/token')))->getBody());

            return $this->inner->sendRequest($request->withHeader('Authorization', 'Bearer ' . $token));
        }
    };
    $requests = [];

    foreach (range(1, 8) as $index) {
        $requests[] = new Request('GET', $server->uri('/item/' . $index));
    }

    $started = hrtime(true);
    $responses = Client::concurrently($client, $requests, limit: 8);
    $elapsed = (float) (hrtime(true) - $started) / 1e9;
    $received = implode('', $server->received());

    expect(substr_count($received, 'GET /token '))->toBe(1)
        ->and(substr_count($received, 'Authorization: Bearer token'))->toBe(8)
        ->and($responses->responses)->toHaveCount(8)
        ->and($responses->failures)->toBe([])
        ->and($elapsed)->toBeLessThan(1.0);
});
