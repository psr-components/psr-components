<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Tests\Http1\Corpus;

it('parses well-formed responses', function (string $bytes): void {
    expect(Corpus::parse($bytes)['status'])->toBeGreaterThanOrEqual(200);
})->with(Corpus::accepted());

it('rejects hostile responses', function (string $bytes, string $problem): void {
    expect(fn(): array => Corpus::parse($bytes))->toThrow(Malformed::class, $problem);
})->with(Corpus::rejected());
