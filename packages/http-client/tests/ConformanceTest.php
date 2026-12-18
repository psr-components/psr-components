<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Log\Testing\FakeLogger;

afterEach(fn() => TestServer::stopAll());

function conformant(string $kind, ClientInterface $client): ClientInterface
{
    return str_starts_with($kind, 'resilient')
        ? Client::resilient($client, retries: 0, circuitBreaker: true, clock: new FakeClock(), events: new FakeEventDispatcher(), logger: new FakeLogger())
        : $client;
}

final readonly class Conformance
{
    /** @param Closure(): array{method: string, target: string, headers: array<string, string>, body: string} $received */
    private function __construct(public ClientInterface $client, public string $base, public Closure $received) {}

    /** @param array<string, string> $headers */
    public static function answering(string $kind, int $status, array $headers = [], string $body = ''): self
    {
        if (str_ends_with($kind, 'fake')) {
            $fake = new FakeClient();
            $fake->respond('*', new Response($status, $headers, $body));

            return new self(conformant($kind, $fake), 'https://api.example.com', static function () use ($fake): array {
                $request = $fake->sent()[0];
                $fields = [];

                foreach (array_keys($request->getHeaders()) as $name) {
                    $fields[strtolower((string) $name)] = $request->getHeaderLine((string) $name);
                }

                return ['method' => $request->getMethod(), 'target' => $request->getRequestTarget(), 'headers' => $fields, 'body' => (string) $request->getBody()];
            });
        }

        $lines = "HTTP/1.1 {$status} Status\r\n";

        foreach ($headers as $name => $value) {
            $lines .= "{$name}: {$value}\r\n";
        }

        $server = TestServer::start([[Reply::with($lines . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body)]]);

        return new self(conformant($kind, new Client(redirects: 0)), rtrim($server->uri(), '/'), static function () use ($server): array {
            [$head, $body] = explode("\r\n\r\n", $server->received()[0], 2);
            $lines = explode("\r\n", $head);
            [$method, $target] = explode(' ', (string) array_shift($lines));
            $fields = [];

            foreach ($lines as $line) {
                [$name, $value] = explode(':', $line, 2);
                $fields[strtolower($name)] = trim($value);
            }

            return ['method' => $method, 'target' => $target, 'headers' => $fields, 'body' => $body];
        });
    }
}

dataset('clients', ['client', 'fake', 'resilient client', 'resilient fake']);

it('sends every method, with and without a body', function (string $kind, string $method, string $body): void {
    $subject = Conformance::answering($kind, 200, ['X-Answer' => 'yes'], $method === 'HEAD' ? '' : 'answer');
    $response = $subject->client->sendRequest(new Request($method, $subject->base . '/resource?x=1', ['X-Custom' => 'value', 'Content-Type' => 'text/plain'], $body));
    $received = ($subject->received)();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('X-Answer'))->toBe('yes')
        ->and((string) $response->getBody())->toBe($method === 'HEAD' ? '' : 'answer')
        ->and($received['method'])->toBe($method)
        ->and($received['target'])->toBe('/resource?x=1')
        ->and($received['headers']['x-custom'])->toBe('value')
        ->and($received['body'])->toBe($body);
})->with('clients')->with(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'])->with([
    'no body' => [''],
    'a body' => ['{"name":"Ada"}'],
]);

it('returns every status as a response', function (string $kind, int $status): void {
    $subject = Conformance::answering($kind, $status, $status === 302 ? ['Location' => '/elsewhere'] : []);
    $response = $subject->client->sendRequest(new Request('GET', $subject->base . '/'));

    expect($response->getStatusCode())->toBe($status);
})->with('clients')->with([200, 201, 204, 302, 400, 404, 500, 503]);

it('leaves the request as it was', function (string $kind): void {
    $subject = Conformance::answering($kind, 200);
    $request = new Request('POST', $subject->base . '/', ['X-Custom' => 'value'], 'body');
    $request->getBody()->seek(2);
    $headers = $request->getHeaders();
    $subject->client->sendRequest($request);

    expect($request->getHeaders())->toBe($headers)
        ->and($request->getBody()->tell())->toBe(2)
        ->and((string) $request->getBody())->toBe('body');
})->with('clients');

it('throws a network exception that carries the request', function (string $kind): void {
    if (str_ends_with($kind, 'fake')) {
        $fake = new FakeClient();
        $fake->fail('*');
        $client = conformant($kind, $fake);
        $request = new Request('GET', 'https://api.example.com/');
    } else {
        $client = conformant($kind, new Client());
        $request = new Request('GET', 'http://127.0.0.1:' . TestServer::closedPort() . '/');
    }

    try {
        $client->sendRequest($request);
        $this->fail('Expected a network exception.');
    } catch (NetworkExceptionInterface $error) {
        expect($error->getRequest())->toBe($request);
    }
})->with('clients');

it('throws a request exception for a request it cannot send', function (string $kind): void {
    $client = conformant($kind, str_ends_with($kind, 'fake') ? new FakeClient() : new Client());
    $request = new Request('GET', '/relative');

    try {
        $client->sendRequest($request);
        $this->fail('Expected a request exception.');
    } catch (RequestExceptionInterface $error) {
        expect($error->getRequest())->toBe($request);
    }
})->with('clients');

it('answers the same in a batch of one', function (string $kind): void {
    $subject = Conformance::answering($kind, 201, ['X-Answer' => 'yes'], 'answer');
    $responses = Client::concurrently($subject->client, ['only' => new Request('GET', $subject->base . '/resource')]);
    $response = $responses->responses['only'];

    expect($response->getStatusCode())->toBe(201)
        ->and($response->getHeaderLine('X-Answer'))->toBe('yes')
        ->and((string) $response->getBody())->toBe('answer')
        ->and($responses->failures)->toBe([]);
})->with('clients');

it('records a network failure in a batch of one', function (string $kind): void {
    if (str_ends_with($kind, 'fake')) {
        $fake = new FakeClient();
        $fake->fail('*');
        $client = conformant($kind, $fake);
        $request = new Request('GET', 'https://api.example.com/');
    } else {
        $client = conformant($kind, new Client());
        $request = new Request('GET', 'http://127.0.0.1:' . TestServer::closedPort() . '/');
    }

    $responses = Client::concurrently($client, ['only' => $request]);

    expect($responses->responses)->toBe([])
        ->and($responses->failures['only'])->toBeInstanceOf(NetworkExceptionInterface::class)
        ->and($responses->failures['only'] instanceof NetworkExceptionInterface ? $responses->failures['only']->getRequest() : null)->toBe($request);
})->with('clients');
