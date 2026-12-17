<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Redaction;
use PsrComponents\Http\Message\Uri;

it('removes credentials, the fragment and every query value from a URI', function (string $uri, string $expected): void {
    expect(Redaction::uri(new Uri($uri)))->toBe($expected);
})->with([
    'credentials and fragment' => ['https://u:p@api.example.com/x?token=abc&page=2#f', 'https://api.example.com/x?token=[redacted]&page=[redacted]'],
    'array parameters' => ['https://api.example.com/x?a[]=1&a[]=2', 'https://api.example.com/x?a%5B%5D=[redacted]&a%5B%5D=[redacted]'],
    'a key without a value' => ['https://api.example.com/x?flag', 'https://api.example.com/x?flag'],
    'percent-encoded keys' => ['https://api.example.com/x?api%5Fkey=s3cret&b=', 'https://api.example.com/x?api%5Fkey=[redacted]&b=[redacted]'],
    'empty pieces' => ['https://api.example.com/x?a=1&&b=2', 'https://api.example.com/x?a=[redacted]&&b=[redacted]'],
    'no query' => ['http://api.example.com:8080/x', 'http://api.example.com:8080/x'],
]);

it('hides credential-like header values', function (): void {
    $headers = [
        'Authorization' => ['Bearer secret-token'],
        'X-API-KEY' => ['k'],
        'X-Session-Id' => ['s'],
        'X-Signature' => ['sig'],
        'Set-Cookie' => ['a=1', 'b=2'],
        'Proxy-Authorization' => ['Basic x'],
        'X-Tenant' => ['acme'],
        'Content-Type' => ['application/json'],
        'Accept' => ['text/html', 'application/json'],
    ];

    expect(Redaction::headers($headers, ['x-tenant']))->toBe([
        'Authorization' => '[redacted]',
        'X-API-KEY' => '[redacted]',
        'X-Session-Id' => '[redacted]',
        'X-Signature' => '[redacted]',
        'Set-Cookie' => '[redacted]',
        'Proxy-Authorization' => '[redacted]',
        'X-Tenant' => '[redacted]',
        'Content-Type' => 'application/json',
        'Accept' => 'text/html, application/json',
    ]);
});

it('hides headers named in the redact list whatever their case', function (): void {
    expect(Redaction::headers(['x-tenant' => ['acme'], 'Cookie' => ['c'], 'Password' => ['p'], 'X-Secret' => ['s']], ['X-TENANT']))->toBe([
        'x-tenant' => '[redacted]',
        'Cookie' => '[redacted]',
        'Password' => '[redacted]',
        'X-Secret' => '[redacted]',
    ]);
});

it('scrubs each query value and the password out of free text', function (string $text, string $expected): void {
    $uri = new Uri('https://u:longpassword1@api.example.com/x?api_key=k123456789&page=2&path=s3cret%2Fvalue&flag');

    expect(Redaction::text($text, $uri))->toBe($expected);
})->with([
    'a URI with the parameters reordered' => ['failed for https://u:longpassword1@api.example.com/x?page=2&api_key=k123456789', 'failed for https://api.example.com/x?page=[redacted]&api_key=[redacted]'],
    'a parameter quoted alone' => ['rejected (api_key=k123456789)', 'rejected (api_key=[redacted])'],
    'a long value on its own' => ['token k123456789 expired', 'token [redacted] expired'],
    'a decoded value' => ['no such path s3cret/value', 'no such path [redacted]'],
    'the password on its own' => ['bad password longpassword1 for u', 'bad password [redacted] for u'],
    'a short value on its own is left alone' => ['page 2 of 3', 'page 2 of 3'],
    'nothing to scrub' => ['connection refused', 'connection refused'],
]);

it('scrubs values that hold spaces and short passwords quoted as whole words', function (string $uri, string $text, string $expected): void {
    expect(Redaction::text($text, new Uri($uri)))->toBe($expected);
})->with([
    'a short value with a space' => ['https://api.example.com/x?q=a%20b', 'search q=a b failed', 'search q=[redacted] failed'],
    'a long value with spaces' => ['https://api.example.com/x?note=hello%20there%20secret', 'bad note=hello there secret here', 'bad note=[redacted] here'],
    'the whole query' => ['https://api.example.com/x?a=1&b=2', 'sent a=1&b=2 upstream', 'sent a=[redacted]&b=[redacted] upstream'],
    'a piece without a name' => ['https://api.example.com/x?=s3cr3tvalue1', 'got s3cr3tvalue1', 'got [redacted]'],
    'an empty password' => ['https://u:@api.example.com/x', 'for u:@api.example.com', 'for api.example.com'],
    'a long password before punctuation' => ['https://u:longpassword1@api.example.com/x', 'password longpassword1. Try again', 'password [redacted]. Try again'],
    'a short password before punctuation' => ['https://u:pw@api.example.com/x', 'login pw. Try again', 'login [redacted]. Try again'],
    'a value that starts a longer one' => ['https://api.example.com/x?k=abc', 'saw k=abcdef', 'saw k=[redacted]'],
    'a query that starts a longer one' => ['https://api.example.com/x?a=1&b=2', 'sent a=1&b=23', 'sent a=[redacted]&b=[redacted]'],
    'a short value after a colon' => ['https://api.example.com/x?k=abc&z=1', 'params:k=abc', 'params:k=[redacted]'],
    'a value with a space before punctuation' => ['https://api.example.com/x?q=a%20b', 'search q=a b. Retry', 'search q=[redacted]. Retry'],
    'an empty value' => ['https://api.example.com/x?k=', 'saw k=leaked and k=', 'saw k=[redacted] and k=[redacted]'],
    'a short password as a word' => ['https://u:pw@api.example.com/x', 'login pw rejected, pwd unchanged', 'login [redacted] rejected, pwd unchanged'],
]);
