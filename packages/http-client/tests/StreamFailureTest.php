<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Tests\Fixtures\BrokenStream;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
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

it('reports a response body it cannot store as a ResponseError that keeps the exception as its previous', function (Closure $create): void {
    $server = TestServer::start([[twoBytes()]]);
    $caught = null;

    try {
        new Client(streamFactory: new FailingStreams($create))->sendRequest(new Request('GET', $server->uri()));
    } catch (ResponseError $error) {
        $caught = $error;
    }

    expect($caught?->getMessage())->toContain('the response body could not be stored: ')->not->toContain('must be of type')
        ->and($caught?->getPrevious())->toBeInstanceOf(RuntimeException::class);
})->with([
    'no temporary stream' => [static fn(): never => throw new RuntimeException('The disk is full.')],
    'a stream that cannot be written' => [static fn(): BrokenStream => new BrokenStream('', ['write'])],
    'a stream that cannot be rewound' => [static fn(): BrokenStream => new BrokenStream('', ['rewind'])],
]);

it('lets an error that is not about storing the body leave its stream factory or its stream as it is, without its file path in a ResponseError', function (Closure $create): void {
    $server = TestServer::start([[twoBytes()]]);
    $error = new TypeError('Argument #1 must be of type string, int given, called in /srv/app/vendor/acme/Stream.php on line 9');
    $caught = null;

    try {
        new Client(streamFactory: new FailingStreams($create($error)))->sendRequest(new Request('GET', $server->uri()));
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBe($error);
})->with([
    'no temporary stream' => [static fn(TypeError $error): Closure => static fn(): never => throw $error],
    'a stream that cannot be written' => [static fn(TypeError $error): Closure => static fn(): BrokenStream => new BrokenStream('', ['write'], $error)],
    'a stream that cannot be rewound' => [static fn(TypeError $error): Closure => static fn(): BrokenStream => new BrokenStream('', ['rewind'], $error)],
]);
