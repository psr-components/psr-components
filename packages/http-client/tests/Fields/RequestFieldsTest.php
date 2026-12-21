<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Fields\RequestFields;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Stream;

it('sends a path that starts with an empty segment as written', function (): void {
    expect(RequestFields::build(new Request('GET', 'https://bucket.example//report.csv?x=1'), false)[3])->toBe([':path', '//report.csv?x=1']);
});

it('sends the path it is given instead of working it out again', function (): void {
    expect(RequestFields::build(new Request('GET', 'https://a.example/users'), false, '/given?x=1')[3])->toBe([':path', '/given?x=1']);
});

it('leaves out content-length for a body of unknown size', function (Request $request): void {
    expect(array_column(RequestFields::build($request, false), 0))->not->toContain('content-length');
})->with([
    'pipe' => [new Request('POST', 'https://a.example/', [], new Stream(popen('printf hello', 'r')))],
    'foreign pipe reporting no bytes' => [new Request('POST', 'https://a.example/', [], new UnsizedStream('hello', 0))],
    'foreign body reporting a negative size' => [new Request('POST', 'https://a.example/', [], new UnsizedStream('', -1))],
]);
