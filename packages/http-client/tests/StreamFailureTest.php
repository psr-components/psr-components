<?php

declare(strict_types=1);

use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Tests\Fixtures\BrokenStream;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function twoBytes(): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
}

it('reports a request body it cannot read as a RequestError', function (string $failing): void {
    $server = TestServer::start([[twoBytes()]]);
    $request = new Request('POST', $server->uri(), [], new BrokenStream('payload', [$failing]));

    expect(fn() => new Client()->sendRequest($request))
        ->toThrow(RequestError::class, "cannot be sent: the body could not be read: The stream cannot {$failing}");
})->with(['tell', 'rewind', 'read']);

it('still answers when the body position cannot be restored', function (): void {
    $server = TestServer::start([[twoBytes()]]);
    $request = new Request('POST', $server->uri(), [], new BrokenStream('payload', ['seek']));

    expect((string) new Client()->sendRequest($request)->getBody())->toBe('ok');
});

it('reports a response body it cannot store as a ResponseError', function (Closure $create): void {
    $server = TestServer::start([[twoBytes()]]);
    $factory = new readonly class ($create) implements StreamFactoryInterface {
        public function __construct(private Closure $create) {}

        public function createStream(string $content = ''): StreamInterface
        {
            return new HttpFactory()->createStream($content);
        }

        public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
        {
            return ($this->create)();
        }

        public function createStreamFromResource($resource): StreamInterface
        {
            return new HttpFactory()->createStreamFromResource($resource);
        }
    };

    expect(fn() => new Client(streamFactory: $factory)->sendRequest(new Request('GET', $server->uri())))
        ->toThrow(ResponseError::class, 'the response body could not be stored: ');
})->with([
    'no temporary stream' => [fn(): Closure => static fn(): never => throw new RuntimeException('The disk is full.')],
    'a stream that cannot be written' => [fn(): Closure => static fn(): BrokenStream => new BrokenStream('', ['write'])],
]);
