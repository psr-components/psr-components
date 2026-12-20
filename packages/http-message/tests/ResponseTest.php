<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidReasonPhrase;
use PsrComponents\Http\Message\Exceptions\InvalidStatusCode;
use PsrComponents\Http\Message\Response;

it('fills in the IANA reason phrase', function (int $code, string $phrase): void {
    expect(new Response($code)->getReasonPhrase())->toBe($phrase);
})->with([[200, 'OK'], [404, 'Not Found'], [418, "I'm a teapot"], [511, 'Network Authentication Required'], [299, '']]);

it('keeps a custom reason phrase', function (): void {
    expect(new Response(200, [], '', '1.1', 'Fine')->getReasonPhrase())->toBe('Fine')
        ->and(new Response()->withStatus(201, 'Made')->getReasonPhrase())->toBe('Made')
        ->and(new Response()->withStatus(204)->getReasonPhrase())->toBe('No Content');
});

it('rejects a status code outside 100 to 599', function (int $code): void {
    expect(fn() => new Response($code))->toThrow(InvalidStatusCode::class, "{$code} is not a valid HTTP status code; use a code from 100 to 599.");
})->with([99, 600]);

it('exposes the rejected status code', function (): void {
    try {
        (void) new Response()->withStatus(700);
    } catch (InvalidStatusCode $exception) {
        expect($exception->status)->toBe(700);
    }
});

it('rejects a reason phrase that would split the response', function (): void {
    expect(fn() => new Response()->withStatus(200, "OK\r\nSet-Cookie: x=1"))->toThrow(InvalidReasonPhrase::class, 'A reason phrase cannot contain control characters such as line breaks; got "OK\r\nSet-Cookie: x=1".');

    try {
        new Response(200, [], '', '1.1', "OK\n");
    } catch (InvalidReasonPhrase $exception) {
        expect($exception->phrase)->toBe("OK\n");
    }
});

it('never changes the original', function (): void {
    $response = new Response();
    (void) $response->withStatus(500)->withHeader('A', 'b');

    expect($response->getStatusCode())->toBe(200)->and($response->getHeaders())->toBe([]);
});

it('survives serialization and checks what it unserializes', function (): void {
    $response = new Response(404, ['X-A' => ['a', 'b'], 'Content-Type' => 'text/plain'], 'missing', '2', 'Gone Fishing');
    $copy = unserialize(serialize($response));
    $tampered = static fn(string $from, string $to): string => str_replace(sprintf('s:%d:"%s"', strlen($from), $from), sprintf('s:%d:"%s"', strlen($to), $to), serialize($response));

    expect($copy)->toEqual($response)
        ->and($copy->getHeaders())->toBe($response->getHeaders())
        ->and($copy->getHeaderLine('content-type'))->toBe('text/plain')
        ->and((string) $copy->getBody())->toBe('missing')
        ->and(fn(): mixed => unserialize($tampered('b', "\r\nb")))->toThrow(PsrComponents\Http\Message\Exceptions\InvalidHeader::class)
        ->and(fn(): mixed => unserialize($tampered('X-A', 'X A')))->toThrow(PsrComponents\Http\Message\Exceptions\InvalidHeader::class)
        ->and(fn(): mixed => unserialize($tampered('Gone Fishing', "Gone\r\nFishing")))->toThrow(InvalidReasonPhrase::class)
        ->and(fn(): mixed => unserialize($tampered('2', '2.0.0')))->toThrow(PsrComponents\Http\Message\Exceptions\InvalidProtocolVersion::class)
        ->and(fn(): mixed => unserialize(str_replace('i:404;', 'i:99;', serialize($response))))->toThrow(InvalidStatusCode::class)
        ->and(unserialize(serialize(new Response()))->getBody()->getSize())->toBe(0)
        ->and(fn(): mixed => unserialize('O:' . strlen(Response::class) . ':"' . Response::class . '":0:{}'))->toThrow(Error::class, 'Invalid serialization data for PsrComponents\Http\Message\Response object')
        ->and(fn(): mixed => unserialize(str_replace('i:404;', 's:3:"404";', serialize($response))))->toThrow(Error::class, 'Invalid serialization data');
});
