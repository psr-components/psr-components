<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidHeader;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

dataset('injections', [
    'CR in a name' => ["X-Evil\r", 'a'],
    'LF in a name' => ["X-Evil\n", 'a'],
    'NUL in a name' => ["X\0Evil", 'a'],
    'CR in a value' => ['X-Evil', "a\rb"],
    'LF in a value' => ['X-Evil', "a\nb"],
    'NUL in a value' => ['X-Evil', "a\0b"],
    'CRLF smuggling a header' => ['X-Evil', "a\r\n Evil: 1"],
    'CRLF inside a list' => ['X-Evil', ['ok', "a\r\nEvil: 1"]],
]);

it('rejects injection through the constructor', function (string $name, string|array $value): void {
    expect(fn() => new Request('GET', '/', [$name => $value]))->toThrow(InvalidHeader::class);
})->with('injections');

it('rejects injection through withHeader()', function (string $name, string|array $value): void {
    expect(fn() => new Response()->withHeader($name, $value))->toThrow(InvalidHeader::class);
})->with('injections');

it('rejects injection through withAddedHeader()', function (string $name, string|array $value): void {
    expect(fn() => new Response()->withAddedHeader($name, $value))->toThrow(InvalidHeader::class);
})->with('injections');

it('rejects a host that would smuggle a line break', function (): void {
    expect(fn() => new Request('GET', 'http://evil%0d%0a.com/'))->toThrow(InvalidArgumentException::class);
});

it('says what is wrong with a header', function (string $name, mixed $value, string $message): void {
    expect(fn() => new Response()->withHeader($name, $value))->toThrow(InvalidHeader::class, $message);
})->with([
    'name' => ["Bad Name\r\n", 'a', '"Bad Name\r\n" is not a valid header name; use letters, digits and !#$%&\'*+-.^_`|~ only.'],
    'value' => ['X-Evil', "a\nb", 'The value of header "X-Evil" contains a character HTTP does not allow, such as a line break; remove it or encode it.'],
    'type' => ['X-Flag', true, 'The value of header "X-Flag" must be a string, a number or a non-empty list of them; got bool.'],
    'empty list' => ['X-List', [], 'The value of header "X-List" must be a string, a number or a non-empty list of them; got an empty array.'],
]);

it('exposes the rejected header', function (): void {
    try {
        (void) new Response()->withHeader('X-Evil', "a\nb");
    } catch (InvalidHeader $exception) {
        expect($exception->name)->toBe('X-Evil')->and($exception->value)->toBe("a\nb");
    }
});

it('joins repeated values and looks names up case-insensitively', function (): void {
    $response = new Response()->withAddedHeader('X-Multi', 'a')->withAddedHeader('x-multi', 'b');

    expect($response->getHeaderLine('X-MULTI'))->toBe('a, b')
        ->and($response->getHeaders())->toBe(['X-Multi' => ['a', 'b']])
        ->and($response->getHeader('missing'))->toBe([])
        ->and($response->getHeaderLine('missing'))->toBe('');
});

it('replaces a header under its new spelling', function (): void {
    $response = new Response(200, ['content-type' => 'text/plain', 'Accept' => 'x'])->withHeader('Content-Type', 'text/html');

    expect($response->getHeaders())->toBe(['Accept' => ['x'], 'Content-Type' => ['text/html']])
        ->and($response->withoutHeader('ACCEPT')->getHeaders())->toBe(['Content-Type' => ['text/html']])
        ->and($response->withoutHeader('missing')->getHeaders())->toBe($response->getHeaders());
});

it('trims values and casts numbers', function (): void {
    $response = new Response(200, ['X-Count' => 3, 'X-Ratio' => 1.5, 'X-Pad' => " \tpadded\t ", 42 => 'numeric name']);

    expect($response->getHeaders())->toBe(['X-Count' => ['3'], 'X-Ratio' => ['1.5'], 'X-Pad' => ['padded'], '42' => ['numeric name']]);
});

it('merges constructor headers that differ only in case', function (): void {
    expect(new Response(200, ['Accept' => 'a', 'accept' => ['b', 'c']])->getHeaders())->toBe(['Accept' => ['a', 'b', 'c']]);
});

it('warns when a with*() result is discarded', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        new Response()->withHeader('A', 'b');
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe(['The return value of method PsrComponents\Http\Message\Response::withHeader() should either be used or intentionally ignored by casting it as (void)']);
});

it('keeps numeric header names when adding another header', function (): void {
    $response = new Response()->withHeader('123', 'a')->withAddedHeader('X', 'b')->withAddedHeader('123', 'c');

    expect($response->hasHeader('123'))->toBeTrue()
        ->and($response->getHeader('123'))->toBe(['a', 'c'])
        ->and($response->getHeader('X'))->toBe(['b']);
});
