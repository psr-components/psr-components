<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use PsrComponents\Async\Net\Connection as NetConnection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\RetryingClient;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function networkFailureOf(Closure $send): NetworkError
{
    try {
        $send();
    } catch (NetworkError $error) {
        return $error;
    }

    throw new RuntimeException('No NetworkError was thrown.');
}

it('reports a host that does not resolve', function (): void {
    $request = new Request('GET', 'http://nothing.invalid/');
    $error = networkFailureOf(fn() => new Client()->sendRequest($request));

    expect($error->failure)->toBe(NetworkFailure::Resolve)
        ->and($error->sent)->toBeFalse()
        ->and($error->getRequest())->toBe($request)
        ->and($error->getMessage())->toStartWith('GET http://nothing.invalid/ failed: ');
});

it('reports a refused connection', function (): void {
    $error = networkFailureOf(fn() => new Client()->sendRequest(new Request('GET', 'http://127.0.0.1:' . TestServer::closedPort() . '/')));

    expect($error->failure)->toBe(NetworkFailure::Connect)
        ->and($error->sent)->toBeFalse();
});

it('times out a server that never answers', function (): void {
    $server = TestServer::start([[Reply::silent()]]);
    $started = hrtime(true);
    $error = networkFailureOf(fn() => new Client(timeout: 0.2)->sendRequest(new Request('GET', $server->uri())));

    expect($error->failure)->toBe(NetworkFailure::Timeout)
        ->and($error->sent)->toBeTrue()
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0);
});

it('reports a connection closed in the middle of a body', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 10\r\n\r\nhalf")->thenClose()]]);
    $error = networkFailureOf(fn() => new Client()->sendRequest(new Request('GET', $server->uri())));

    expect($error->failure)->toBe(NetworkFailure::Closed)
        ->and($error->sent)->toBeTrue()
        ->and($error->getMessage())->toContain('4 of 10 body bytes');
});

it('reports a connection closed before any response', function (): void {
    $server = TestServer::start([[Reply::closeAfterReading()]]);
    $error = networkFailureOf(fn() => new Client()->sendRequest(new Request('GET', $server->uri())));

    expect($error->failure)->toBe(NetworkFailure::Closed)
        ->and($error->sent)->toBeTrue();
});

it('reports a chunked body cut short', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhel")->thenClose()]]);

    expect(networkFailureOf(fn() => new Client()->sendRequest(new Request('GET', $server->uri())))->failure)->toBe(NetworkFailure::Closed);
});

it('times out while waiting to send the body', function (): void {
    $server = TestServer::start([[Reply::silent()]]);
    $error = networkFailureOf(fn() => new Client(timeout: 0.3)->sendRequest(new Request('PUT', $server->uri(), ['Expect' => '100-continue'], 'payload')));

    expect($error->failure)->toBe(NetworkFailure::Timeout)->and($error->sent)->toBeTrue();
});

it('reports a server that closes while the body is being sent', function (): void {
    $server = TestServer::start([[Reply::afterHead("HTTP/1.1 413 Content Too Large\r\nContent-Length: 0\r\n\r\n")]]);
    $error = networkFailureOf(fn() => new Client(timeout: 5)->sendRequest(new Request('POST', $server->uri(), [], str_repeat('x', 32 * 1_048_576))));

    expect($error->failure)->toBe(NetworkFailure::Closed)->and($error->sent)->toBeTrue();
});

function resettingServer(int &$accepted): int
{
    $listener = Tcp::listen('127.0.0.1', 0);
    Tasks::spawn(static function () use ($listener, &$accepted): void {
        while (($connection = $listener->accept()) instanceof NetConnection) {
            ++$accepted;
            $read = 0;

            while ($read < 65_536 && ($bytes = $connection->read(65_536, 5)) !== null && $bytes !== '') {
                $read += strlen($bytes);
            }

            $connection->close();
        }
    });

    return (int) $listener->port;
}

function bigHeadPost(int $port): Request
{
    return new Request('POST', "http://127.0.0.1:{$port}/charge", ['X-Big' => str_repeat('a', 8 * 1_048_576)], 'pay=1');
}

it('reports a POST whose large head the server read in part before it reset the connection as sent', function (): void {
    $accepted = 0;
    $error = Tasks::run(static function () use (&$accepted): NetworkError {
        $port = resettingServer($accepted);

        return networkFailureOf(static fn() => new Client(timeout: 10)->sendRequest(bigHeadPost($port)));
    });

    expect($error->failure)->toBe(NetworkFailure::Closed)
        ->and($error->sent)->toBeTrue()
        ->and($accepted)->toBe(1);
});

it('does not send again a POST whose large head the server read in part before it reset the connection', function (): void {
    $accepted = 0;
    $error = Tasks::run(static function () use (&$accepted): NetworkError {
        $port = resettingServer($accepted);

        return networkFailureOf(static fn() => new RetryingClient(new Client(timeout: 10), retries: 3, baseDelay: 0.01, maxDelay: 0.01)->sendRequest(bigHeadPost($port)));
    });

    expect($error->failure)->toBe(NetworkFailure::Closed)
        ->and($error->sent)->toBeTrue()
        ->and($accepted)->toBe(1);
});

it('reports a response its factory cannot build', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n")]]);
    $factory = new class implements ResponseFactoryInterface {
        #[Override]
        public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
        {
            throw new InvalidArgumentException('no responses today');
        }
    };

    expect(fn() => new Client(responseFactory: $factory)->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'no responses today');
});

it('reports any exception its factory throws while it builds the response, and keeps that exception as the previous', function (Exception $thrown): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n")]]);
    $factory = new class ($thrown) implements ResponseFactoryInterface {
        public function __construct(private readonly Exception $thrown) {}

        #[Override]
        public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
        {
            throw $this->thrown;
        }
    };
    $caught = null;

    try {
        new Client(responseFactory: $factory)->sendRequest(new Request('GET', $server->uri()));
    } catch (Throwable $error) {
        $caught = $error;
    }

    expect($caught)->toBeInstanceOf(ResponseError::class)
        ->and($caught?->getPrevious())->toBe($thrown)
        ->and($caught?->getMessage())->toContain('received an invalid response: the factory is out of responses. Check that the server speaks HTTP correctly');
})->with([
    'an InvalidArgumentException' => [fn(): Exception => new InvalidArgumentException('the factory is out of responses')],
    'a RuntimeException' => [fn(): Exception => new RuntimeException('the factory is out of responses.')],
    'a LogicException' => [fn(): Exception => new LogicException('the factory is out of responses')],
]);

it('lets an error that is not about the response leave its factory as it is, without its file path in a ResponseError', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n")]]);
    $factory = new class implements ResponseFactoryInterface {
        #[Override]
        public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
        {
            throw new TypeError('Argument #1 must be of type string, int given, called in /srv/app/vendor/acme/Factory.php on line 9');
        }
    };

    expect(fn() => new Client(responseFactory: $factory)->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(TypeError::class);
});

it('stops a body that does not match its declared length', function (string $content, string $length, string $problem, ?string $arrived): void {
    $server = TestServer::start([[Reply::silent()]]);
    $request = new Request('POST', $server->uri(), ['Content-Length' => $length], new UnsizedStream($content));

    expect(fn() => new Client(timeout: 5)->sendRequest($request))->toThrow(RequestError::class, $problem);
    $raw = $server->received()[0] ?? null;

    expect($raw === null ? null : substr($raw, strpos($raw, "\r\n\r\n") + 4))->toBe($arrived);
})->with([
    'longer' => ['hello', '3', 'the body is longer than its Content-Length of 3 bytes', null],
    'longer than an empty Content-Length' => ['hello', '0', 'the body is longer than its Content-Length of 0 bytes', null],
    'shorter' => ['hello', '10', 'the body ended after 5 of its 10 declared bytes', null],
]);

it('never completes a request whose body outruns its size, and closes the connection', function (Closure $request, string $problem): void {
    $server = TestServer::start([[Reply::silent()]]);

    expect(fn() => new Client(timeout: 5)->sendRequest($request($server->uri())))->toThrow(RequestError::class, $problem)
        ->and($server->awaitEnd()->received())->toBe([]);
})->with([
    'Content-Length within the first read' => [fn(string $uri): Request => new Request('POST', $uri, ['Content-Length' => '3'], new UnsizedStream('hello')), 'longer than its Content-Length of 3 bytes'],
    'Content-Length 0' => [fn(string $uri): Request => new Request('POST', $uri, ['Content-Length' => '0'], new UnsizedStream('hello')), 'longer than its Content-Length of 0 bytes'],
    'getSize() within the first read' => [fn(string $uri): Request => new Request('POST', $uri, [], new UnsizedStream('hello', 3)), 'longer than the 3 bytes its getSize() reported'],
    'getSize() after several reads' => [fn(string $uri): Request => new Request('POST', $uri, [], new UnsizedStream(str_repeat('x', 150_000), 100_000)), 'longer than the 100000 bytes its getSize() reported'],
]);

it('blames the stream, not Content-Length, when a body does not match the size its stream reported', function (int $size, string $problem): void {
    $server = TestServer::start([[Reply::silent()]]);
    $request = new Request('POST', $server->uri(), [], new UnsizedStream('hello', $size));

    expect(fn() => new Client(timeout: 5)->sendRequest($request))->toThrow(function (RequestError $error) use ($problem): void {
        expect($error->getMessage())->toContain($problem)->not->toContain('Remove Content-Length');
    });
})->with([
    'longer' => [3, 'the body is longer than the 3 bytes its getSize() reported. Make getSize() return null when the length is not known'],
    'shorter' => [10, 'the body ended after 5 of the 10 bytes its getSize() reported. Make getSize() return null when the length is not known'],
]);

it('rejects malformed responses', function (string $bytes, string $problem): void {
    $server = TestServer::start([[Reply::with($bytes)->thenClose()]]);
    $request = new Request('GET', $server->uri());

    expect(fn() => new Client()->sendRequest($request))->toThrow(function (ResponseError $error) use ($request, $problem): void {
        expect($error->getRequest())->toBe($request)->and($error->getMessage())->toContain($problem);
    });
})->with([
    'status line' => ["HTTP/2 200 OK\r\n\r\n", 'the status line "HTTP/2 200 OK" is not HTTP/1.x'],
    'framing' => ["HTTP/1.1 200 OK\r\nContent-Length: 1\r\nTransfer-Encoding: chunked\r\n\r\n", 'both Transfer-Encoding and Content-Length'],
    'switching protocols' => ["HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\n\r\n", 'the server switched protocols (101), which this client does not support'],
]);
