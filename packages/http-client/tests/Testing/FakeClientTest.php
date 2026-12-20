<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Testing\AssertionFailed;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Client\Testing\InvalidExpectation;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

function get(string $uri, string $method = 'GET'): Request
{
    return new Request($method, $uri);
}

it('answers requests that match a pattern', function (string $pattern, string $method, string $uri, bool $matches): void {
    $fake = new FakeClient();
    $fake->respond($pattern, new Response(204));
    $fake->respond('*', new Response(404));

    expect($fake->sendRequest(get($uri, $method))->getStatusCode())->toBe($matches ? 204 : 404);
})->with([
    'method and wildcard' => ['GET https://api.example.com/users/*', 'GET', 'https://api.example.com/users/42', true],
    'wildcard across slashes and query' => ['GET https://api.example.com/users/*', 'GET', 'https://api.example.com/users/42/posts?page=2', true],
    'method in another case' => ['get https://api.example.com/users/*', 'GET', 'https://api.example.com/users/1', true],
    'request method in another case' => ['GET https://api.example.com/users/*', 'get', 'https://api.example.com/users/1', true],
    'other method' => ['GET https://api.example.com/users/*', 'POST', 'https://api.example.com/users/1', false],
    'no method in the pattern' => ['https://api.example.com/users/*', 'DELETE', 'https://api.example.com/users/1', true],
    'exact' => ['GET https://api.example.com/users', 'GET', 'https://api.example.com/users', true],
    'anchored at the end' => ['GET https://api.example.com/users', 'GET', 'https://api.example.com/users/1', false],
    'anchored at the start' => ['api.example.com/*', 'GET', 'https://api.example.com/users', false],
    'regex characters are literal' => ['GET https://api.example.com/a.b?(x)+', 'GET', 'https://api.example.com/a.b?(x)+', true],
    'dot is not a wildcard' => ['GET https://api.example.com/a.b', 'GET', 'https://api.example.com/aXb', false],
    'credentials ignored' => ['GET https://api.example.com/*', 'GET', 'https://user:pass@api.example.com/x', true],
]);

it('uses the first definition that matches', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/*', new Response(200));
    $fake->respond('GET https://api.example.com/users', new Response(201));

    expect($fake->sendRequest(get('https://api.example.com/users'))->getStatusCode())->toBe(200);
});

it('answers from a list in order, then repeats the last', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', [new Response(500), new Response(503), new Response(200)]);

    $statuses = array_map(fn(): int => $fake->sendRequest(get('https://api.example.com/'))->getStatusCode(), range(1, 5));

    expect($statuses)->toBe([500, 503, 200, 200, 200]);
});

it('passes the request to a response callback', function (): void {
    $fake = new FakeClient();
    $fake->respond('POST *', static fn(RequestInterface $request): Response => new Response(201, ['X-Echo' => (string) $request->getBody()]));

    expect($fake->sendRequest(new Request('POST', 'https://api.example.com/', [], 'hello'))->getHeaderLine('X-Echo'))->toBe('hello');
});

it('fails when a response callback returns something else', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', static fn(): string => 'nope');

    expect(fn() => $fake->sendRequest(get('https://api.example.com/')))
        ->toThrow(InvalidExpectation::class, 'The response callback for * must return a ResponseInterface; it returned string.');
});

it('fails a request that matches no definition, listing the definitions', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/users/*', new Response(200));
    $fake->fail('https://api.example.com/down');

    expect(fn() => $fake->sendRequest(get('https://api.example.com/x?y=1')))
        ->toThrow(AssertionFailed::class, "No response is defined for GET https://api.example.com/x?y=1. Defined:\n- GET https://api.example.com/users/*\n- https://api.example.com/down");
});

it('says so when nothing is defined', function (): void {
    expect(fn() => new FakeClient()->sendRequest(get('https://api.example.com/x')))
        ->toThrow(AssertionFailed::class, 'No response is defined for GET https://api.example.com/x. Nothing is defined; call respond() first.');
});

it('simulates network failures', function (NetworkFailure $failure, bool $sent): void {
    $fake = new FakeClient();
    $request = get('https://api.example.com/x');
    $fake->fail('GET https://api.example.com/*', $failure);

    try {
        $fake->sendRequest($request);
        $this->fail('The fake should have thrown.');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe($failure)
            ->and($error->sent)->toBe($sent)
            ->and($error->request)->toBe($request);
    }
})->with([
    'resolve' => [NetworkFailure::Resolve, false],
    'connect' => [NetworkFailure::Connect, false],
    'tls' => [NetworkFailure::Tls, false],
    'timeout' => [NetworkFailure::Timeout, true],
    'closed' => [NetworkFailure::Closed, true],
]);

it('fails with Connect unless told otherwise', function (): void {
    $fake = new FakeClient();
    $fake->fail('*');

    expect(fn() => $fake->sendRequest(get('https://api.example.com/')))
        ->toThrow(NetworkError::class, 'GET https://api.example.com/ failed: the fake client simulated a Connect failure.');
});

it('rejects invalid requests exactly as Client does', function (RequestInterface $request): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));

    try {
        new Client()->sendRequest($request);
        $this->fail('Client should have rejected the request.');
    } catch (RequestError $expected) {
        expect(fn() => $fake->sendRequest($request))->toThrow(RequestError::class, $expected->getMessage());
        expect($fake->sent())->toBe([]);
    }
})->with([
    'relative' => [fn(): Request => new Request('GET', '/users')],
    'ftp' => [fn(): Request => new Request('GET', 'ftp://files.example.com/')],
    'conflicting framing' => [fn(): Request => new Request('POST', 'https://api.example.com/', ['Content-Length' => '1', 'Transfer-Encoding' => 'chunked'])],
]);

it('records requests before answering them, failed ones included', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET *', new Response(200));
    $fake->fail('POST *');
    $first = get('https://api.example.com/a');
    $second = get('https://api.example.com/b', 'POST');
    $third = get('https://api.example.com/c', 'PUT');
    $fake->sendRequest($first);

    try {
        $fake->sendRequest($second);
    } catch (NetworkError) {
    }

    try {
        $fake->sendRequest($third);
    } catch (AssertionFailed) {
    }

    expect($fake->sent())->toBe([$first, $second, $third]);
});

it('asserts on sent requests by pattern or callback', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $fake->sendRequest(get('https://api.example.com/users/1'));
    $fake->sendRequest(get('https://api.example.com/users/2'));
    $fake->sendRequest(new Request('POST', 'https://api.example.com/users', [], '{}'));

    $fake->assertSent('GET https://api.example.com/users/*');
    $fake->assertSent('GET https://api.example.com/users/*', times: 2);
    $fake->assertSent(static fn(RequestInterface $request): bool => (string) $request->getBody() === '{}', times: 1);
    $fake->assertSent('DELETE *', times: 0);
    $fake->assertNotSent('DELETE *');
    $fake->assertNotSent(static fn(RequestInterface $request): bool => $request->getUri()->getHost() !== 'api.example.com');

    expect(true)->toBeTrue();
});

it('explains failed assertions, listing what was sent', function (Closure $assert, string $message): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $fake->sendRequest(get('https://api.example.com/users/1'));
    $fake->sendRequest(get('https://user:secret@api.example.com/users/2', 'POST'));

    expect(fn() => $assert($fake))->toThrow(AssertionFailed::class, $message);
})->with([
    'not sent' => [static fn(FakeClient $fake) => $fake->assertSent('DELETE *'), "Expected a request matching DELETE * to be sent. Sent:\n- GET https://api.example.com/users/1\n- POST https://api.example.com/users/2"],
    'wrong count' => [static fn(FakeClient $fake) => $fake->assertSent('* https://api.example.com/users/*', times: 1), "Expected a request matching * https://api.example.com/users/* to be sent 1 time, but 2 were. Sent:\n- GET"],
    'callback' => [static fn(FakeClient $fake) => $fake->assertSent(static fn(): bool => false), 'Expected a request matching the given callback to be sent.'],
    'sent after all' => [static fn(FakeClient $fake) => $fake->assertNotSent('GET *'), "Expected no request matching GET * to be sent, but 1 was. Sent:\n- GET"],
    'something sent' => [static fn(FakeClient $fake) => $fake->assertNothingSent(), "Expected nothing to be sent. Sent:\n- GET https://api.example.com/users/1"],
]);

it('passes assertNothingSent when nothing was sent, and lists nothing on failure', function (): void {
    $fake = new FakeClient();
    $fake->assertNothingSent();

    expect(fn() => $fake->assertSent('*'))->toThrow(AssertionFailed::class, 'Expected a request matching * to be sent. Nothing was sent.');
});

it('rejects a match callback that returns something other than a bool', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $fake->sendRequest(get('https://api.example.com/'));

    foreach ([fn() => $fake->assertSent(static fn(): int => 1), fn() => $fake->assertNotSent(static fn(): int => 1)] as $call) {
        try {
            $call();
            $this->fail('Expected InvalidExpectation.');
        } catch (InvalidExpectation $error) {
            expect($error->expectation)->toBe('match')
                ->and($error->getMessage())->toBe('The match callback must return true or false; it returned int.');
        }
    }
});

it('rejects expectations that cannot be met', function (Closure $call, string $expectation, string $message): void {
    try {
        $call(new FakeClient());
        $this->fail('Expected InvalidExpectation.');
    } catch (InvalidExpectation $error) {
        expect($error->expectation)->toBe($expectation)
            ->and($error->getMessage())->toBe($message);
    }
})->with([
    'negative times' => [static fn(FakeClient $fake) => $fake->assertSent('*', times: -1), 'times', 'The expected number of sent requests must be zero or greater; got -1.'],
    'empty pattern in respond' => [static fn(FakeClient $fake) => $fake->respond(' ', new Response(200)), 'pattern', 'The pattern is empty. Use a URI such as https://api.example.com/users/*, optionally after a method, or * for every request.'],
    'empty pattern in fail' => [static fn(FakeClient $fake) => $fake->fail(''), 'pattern', 'The pattern is empty. Use a URI such as https://api.example.com/users/*, optionally after a method, or * for every request.'],
    'empty pattern in assertSent' => [static fn(FakeClient $fake) => $fake->assertSent(''), 'pattern', 'The pattern is empty. Use a URI such as https://api.example.com/users/*, optionally after a method, or * for every request.'],
    'empty list' => [static fn(FakeClient $fake) => $fake->respond('*', []), 'response', 'The list of responses for * is empty. Pass at least one response.'],
    'list of something else' => [static fn(FakeClient $fake) => $fake->respond('*', [new Response(200), 'x']), 'response', 'The list of responses for * must hold only ResponseInterface objects or NetworkFailure cases; item 1 is string.'],
]);

it('forgets sent requests on reset but keeps its definitions', function (): void {
    $fake = new FakeClient();
    $fake->respond('*', new Response(200));
    $fake->sendRequest(get('https://api.example.com/'));
    $fake->reset();
    $fake->assertNothingSent();

    expect($fake->sendRequest(get('https://api.example.com/'))->getStatusCode())->toBe(200)
        ->and($fake->sent())->toHaveCount(1);
});

it('hands back a readable body each time it repeats a response', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET *', new Response(200, [], 'body'));
    $fake->respond('POST *', [new Response(201, [], 'list')]);
    $reads = [];

    foreach (['GET', 'GET', 'POST', 'POST'] as $method) {
        $reads[] = $fake->sendRequest(get('https://api.example.com/', $method))->getBody()->getContents();
    }

    expect($reads)->toBe(['body', 'body', 'list', 'list']);
});

it('answers from a list that mixes network failures and responses', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET https://api.example.com/*', [NetworkFailure::Timeout, NetworkFailure::Connect, new Response(200)]);
    $outcomes = [];

    for ($i = 0; $i < 4; ++$i) {
        try {
            $outcomes[] = $fake->sendRequest(get('https://api.example.com/x'))->getStatusCode();
        } catch (NetworkError $error) {
            $outcomes[] = [$error->failure, $error->sent, str_starts_with($error->getMessage(), "GET https://api.example.com/x failed: the fake client simulated a {$error->failure->name} failure.")];
        }
    }

    expect($outcomes)->toBe([
        [NetworkFailure::Timeout, true, true],
        [NetworkFailure::Connect, false, true],
        200,
        200,
    ]);
});

it('repeats a failure that ends the list', function (): void {
    $fake = new FakeClient();
    $fake->respond('GET *', [new Response(200), NetworkFailure::Closed]);

    expect($fake->sendRequest(get('https://api.example.com/x'))->getStatusCode())->toBe(200);
    expect(fn() => $fake->sendRequest(get('https://api.example.com/x')))->toThrow(NetworkError::class);
    expect(fn() => $fake->sendRequest(get('https://api.example.com/x')))->toThrow(NetworkError::class);
});
