<?php

declare(strict_types=1);

use PsrComponents\Http\Handlers\Exceptions\HeadersAlreadySent;
use PsrComponents\Http\Handlers\Exceptions\InvalidMiddleware;
use PsrComponents\Http\Handlers\Exceptions\InvalidResponse;
use PsrComponents\Http\Message\Response;

it('escapes control characters in the reason', function (Closure $make, string $shown): void {
    expect($make()->getMessage())->toContain($shown)->not->toMatch('/[\x00-\x1f\x7f]/');
})->with([
    'headers already sent' => [static fn(): Throwable => new HeadersAlreadySent(null, null, "output started at \"a\nb\""), '"a\\nb"'],
    'invalid middleware' => [static fn(): Throwable => new InvalidMiddleware(0, 'App\\Auth', "resolved to \"a\nb\""), '"a\\nb"'],
    'invalid response' => [static fn(): Throwable => new InvalidResponse(new Response(), "the \"a\nb\" header is bad"), '"a\\nb"'],
]);

it('marks every exception constructor internal', function (string $class): void {
    expect((string) new ReflectionMethod($class, '__construct')->getDocComment())->toContain('@internal');
})->with(array_map(static fn(string $file): string => 'PsrComponents\\Http\\Handlers\\Exceptions\\' . basename($file, '.php'), glob(__DIR__ . '/../src/Exceptions/*.php') ?: []));
