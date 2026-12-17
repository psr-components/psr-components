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
        expect($exception->reason)->toBe("OK\n");
    }
});

it('never changes the original', function (): void {
    $response = new Response();
    (void) $response->withStatus(500)->withHeader('A', 'b');

    expect($response->getStatusCode())->toBe(200)->and($response->getHeaders())->toBe([]);
});
