<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
use PsrComponents\Http\Client\Internal\Http1\Malformed;

it('reads the Content-Length of a response', function (): void {
    expect(ResponseFields::contentLength([['content-type', 'text/plain']]))->toBeNull()
        ->and(ResponseFields::contentLength([['content-length', '12'], ['content-length', '12']]))->toBe(12);
});

it('refuses a Content-Length that is not one number', function (array $headers): void {
    expect(static fn(): ?int => ResponseFields::contentLength($headers))->toThrow(Malformed::class, 'invalid Content-Length');
})->with([
    'two different values' => [[['content-length', '1'], ['content-length', '2']]],
    'not digits' => [[['content-length', '1x']]],
    'too long' => [[['content-length', '1234567890123456789']]],
]);
