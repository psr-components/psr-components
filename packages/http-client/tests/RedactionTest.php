<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Redaction;
use PsrComponents\Http\Message\Uri;

it('removes credentials, the fragment and every query value from a URI', function (string $uri, string $expected): void {
    expect(Redaction::uri(new Uri($uri)))->toBe($expected);
})->with([
    'credentials and fragment' => ['https://u:p@api.example.com/x?token=abc&page=2#f', 'https://api.example.com/x?token=[redacted]&page=[redacted]'],
    'array parameters' => ['https://api.example.com/x?a[]=1&a[]=2', 'https://api.example.com/x?a%5B%5D=[redacted]&a%5B%5D=[redacted]'],
    'a key without a value' => ['https://api.example.com/x?sk_live_abc123&page=2', 'https://api.example.com/x?[redacted]&page=[redacted]'],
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

it('hides headers whose names suggest a credential', function (string $name): void {
    expect(Redaction::sensitive($name))->toBeTrue()
        ->and(Redaction::headers([$name => ['v']], []))->toBe([$name => '[redacted]']);
})->with(['X-Jwt-Assertion', 'X-Credentials', 'Client-Credential', 'X-Passphrase', 'X-Password', 'X-Passwd', 'X-Passcode', 'X-Pass', 'X-Api-Pass', 'Pass', 'x_pass_value', 'X-Pwd', 'X-Passenger-Count', 'Bypass-Tunnel-Reminder', 'X-Passkey-Hash', 'X-Bypass-Pass', 'X-Userpass', 'X-Pass1', 'X-Smtppass', 'X-Bypassword', 'X-Bypasswd', 'X-Compasswd', 'X-Passengerpass', 'X-Csrf-Token', 'X-CSRF', 'X-Bearer', 'Cookie2', 'Set-Cookie2']);


it('hides headers named in the redact list whatever their case', function (): void {
    expect(Redaction::headers(['x-tenant' => ['acme'], 'Cookie' => ['c'], 'Password' => ['p'], 'X-Secret' => ['s']], ['X-TENANT']))->toBe([
        'x-tenant' => '[redacted]',
        'Cookie' => '[redacted]',
        'Password' => '[redacted]',
        'X-Secret' => '[redacted]',
    ]);
});
