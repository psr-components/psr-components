<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function movedTo(string $location): Reply
{
    return Reply::with("HTTP/1.1 302 Found\r\nLocation: {$location}\r\nContent-Length: 0\r\n\r\n");
}

function landed(): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nlanded");
}

it('asks the policy about each redirect it would follow', function (bool $follow): void {
    $server = TestServer::start([[movedTo('/b'), landed()]]);
    $seen = [];
    $client = new Client(redirectPolicy: static function (RequestInterface $next, ResponseInterface $redirect) use (&$seen, $follow): bool {
        $seen[] = [$next->getUri()->getPath(), $redirect->getStatusCode()];

        return $follow;
    });
    $response = $client->sendRequest(new Request('GET', $server->uri('/a')));

    expect($seen)->toBe([['/b', 302]])
        ->and($response->getStatusCode())->toBe($follow ? 200 : 302)
        ->and($server->received())->toHaveCount($follow ? 2 : 1);
})->with(['follow' => [true], 'refuse' => [false]]);

it('does not ask about redirects the client refuses on its own', function (): void {
    $calls = 0;
    $client = new Client(tls: new Tls(caFile: Certificates::authority()['caFile']), redirectPolicy: static function () use (&$calls): bool {
        ++$calls;

        return true;
    });
    $server = TestServer::start([[movedTo('http://127.0.0.1:1/plain')]], tls: true);
    $response = $client->sendRequest(new Request('GET', 'https://localhost:' . $server->port() . '/a'));

    expect($response->getStatusCode())->toBe(302)
        ->and($calls)->toBe(0);
});

it('rejects a policy that does not return a bool', function (): void {
    $server = TestServer::start([[movedTo('/b'), landed()]]);
    $client = new Client(redirectPolicy: static fn(): string => 'yes');

    try {
        $client->sendRequest(new Request('GET', $server->uri('/a')));
        $this->fail('Expected InvalidOption.');
    } catch (InvalidOption $error) {
        expect($error->option)->toBe('redirectPolicy')
            ->and($error->getMessage())->toContain('must return true or false; it returned string');
    }
});

it('lets an exception from the policy through unchanged', function (): void {
    $server = TestServer::start([[movedTo('/b'), landed()]]);
    $thrown = new LogicException('not this way');
    $client = new Client(redirectPolicy: static fn(): never => throw $thrown);

    try {
        $client->sendRequest(new Request('GET', $server->uri('/a')));
        $this->fail('Expected the policy exception.');
    } catch (LogicException $error) {
        expect($error)->toBe($thrown);
    }
});
