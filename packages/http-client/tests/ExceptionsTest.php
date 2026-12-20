<?php

declare(strict_types=1);

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use PsrComponents\Http\Client\Exceptions\BatchFailed;
use PsrComponents\Http\Client\Exceptions\CircuitOpen;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Message\Request;

it('implements the PSR-18 exception interfaces', function (): void {
    $request = new Request('GET', 'https://api.example.com/');
    $network = new NetworkError($request, NetworkFailure::Connect, false, 'connection refused');
    $invalid = new RequestError($request, 'bad');
    $response = new ResponseError($request, 'bad');

    expect($network)->toBeInstanceOf(NetworkExceptionInterface::class)
        ->and($network->getRequest())->toBe($request)
        ->and($invalid)->toBeInstanceOf(RequestExceptionInterface::class)
        ->and($invalid->getRequest())->toBe($request)
        ->and($response)->toBeInstanceOf(ClientExceptionInterface::class)
        ->and($response)->not->toBeInstanceOf(NetworkExceptionInterface::class)
        ->and($response->getRequest())->toBe($request);
});

it('says what failed, whether the request went out, and what to try', function (NetworkFailure $failure, bool $sent, string $advice): void {
    $request = new Request('POST', 'https://user:secret@api.example.com/x');
    $error = new NetworkError($request, $failure, $sent, 'it broke');

    expect($error->failure)->toBe($failure)
        ->and($error->sent)->toBe($sent)
        ->and($error->getMessage())->toBe('POST https://api.example.com/x failed: it broke. ' . $advice . '.');
})->with([
    'resolve' => [NetworkFailure::Resolve, false, 'Check the host name, and that DNS works from this machine'],
    'connect' => [NetworkFailure::Connect, false, 'Check that the server is running and reachable on that port'],
    'tls' => [NetworkFailure::Tls, false, "Check the server's certificate; for a private authority, pass new Tls(caFile: ...)"],
    'timeout' => [NetworkFailure::Timeout, true, 'Raise the timeout option, or find out why the server is slow'],
    'closed' => [NetworkFailure::Closed, true, 'Send it again only if it is safe to repeat'],
]);

it('keeps NetworkFailure to its cases', function (): void {
    expect(get_class_methods(NetworkFailure::class))->toBe(['cases']);
});

it('keeps query strings and fragments out of its messages', function (): void {
    $error = new NetworkError(new Request('GET', 'https://api.example.com/x?api_key=secret#frag'), NetworkFailure::Connect, false, 'refused');

    expect($error->getMessage())->toStartWith('GET https://api.example.com/x failed: refused.')
        ->not->toContain('secret')
        ->not->toContain('frag');
});

it('describes a bad response', function (): void {
    $error = new ResponseError(new Request('GET', 'https://api.example.com/'), 'the status line is not HTTP/1.x');

    expect($error->getMessage())->toBe('GET https://api.example.com/ received an invalid response: the status line is not HTTP/1.x. Check that the server speaks HTTP correctly, or report it to its owner.');
});

it('escapes control characters', function (): void {
    $error = new ResponseError(new Request('GET', 'https://api.example.com/'), "bad\x1bbyte");

    expect($error->getMessage())->toContain('bad\\033byte');
});

it('reports an open circuit as a network exception', function (): void {
    $request = new Request('POST', 'https://api.example.com/x');
    $error = new CircuitOpen($request, 'https://api.example.com:443', new DateTimeImmutable('2026-12-17T12:00:30+00:00'));

    expect($error)->toBeInstanceOf(NetworkExceptionInterface::class)
        ->and($error->getRequest())->toBe($request)
        ->and($error->getMessage())->toStartWith('POST https://api.example.com/x was not sent');
});

it('keeps the query out of a rejected request target', function (): void {
    $request = new PsrComponents\Http\Client\Tests\Fixtures\ForgedRequest(new Request('GET', 'https://api.example.com/x'), target: '/x?key=s3cret value');

    expect(fn() => new PsrComponents\Http\Client\Testing\FakeClient()->sendRequest($request))
        ->toThrow(RequestError::class, 'the request target has a space or control character at byte 13');
    try {
        new PsrComponents\Http\Client\Testing\FakeClient()->sendRequest($request);
    } catch (RequestError $error) {
        expect($error->getMessage())->not->toContain('s3cret');
    }
});

it('keeps credentials and fragments out of a rejected absolute-form target', function (): void {
    $request = new PsrComponents\Http\Client\Tests\Fixtures\ForgedRequest(new Request('GET', 'https://api.example.com/x'), target: 'https://user:s3cret@api.example.com/x y#frag');

    try {
        new PsrComponents\Http\Client\Testing\FakeClient()->sendRequest($request);
        $this->fail('Expected RequestError.');
    } catch (RequestError $error) {
        expect($error->getMessage())->toContain('the request target has a space or control character at byte 37')
            ->and($error->getMessage())->not->toContain('s3cret')
            ->and($error->getMessage())->not->toContain('frag');
    }
});

it('reports a failed batch as a client exception', function (): void {
    $failure = new NetworkError(new Request('GET', 'https://api.example.com/'), NetworkFailure::Connect, false, 'connection refused');
    $failed = new BatchFailed(['only' => $failure], 1);

    expect($failed)->toBeInstanceOf(ClientExceptionInterface::class)
        ->and($failed->failures)->toBe(['only' => $failure])
        ->and($failed->getMessage())->toStartWith('1 of 1 requests failed: only: ');
});
