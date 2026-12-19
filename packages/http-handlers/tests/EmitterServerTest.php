<?php

declare(strict_types=1);

use PsrComponents\Http\Handlers\Tests\Fixtures\Server;

function named(array $headers, string $name): array
{
    return array_values(array_filter($headers, static fn(string $line): bool => stripos($line, $name . ':') === 0));
}

it('emits a response through the built-in server', function (): void {
    $server = Server::start(__DIR__ . '/Fixtures/emit');

    try {
        $response = $server->get('/large.php');
    } finally {
        $server->stop();
    }

    expect($response['status'])->toBe('HTTP/1.1 201 Created')
        ->and(named($response['headers'], 'X-Kind'))->toBe(['X-Kind: large'])
        ->and(strlen($response['body']))->toBe(1_048_576)
        ->and($response['body'])->toBe(str_repeat('0123456789abcdef', 65536));
});

it('keeps native session cookies and replaces the default content type', function (): void {
    $server = Server::start(__DIR__ . '/Fixtures/emit');

    try {
        $response = $server->get('/session.php');
    } finally {
        $server->stop();
    }

    $cookies = named($response['headers'], 'Set-Cookie');

    expect($cookies)->toHaveCount(3)
        ->and($cookies[0])->toStartWith('Set-Cookie: PHPSESSID=')
        ->and(array_slice($cookies, 1))->toBe(['Set-Cookie: a=1', 'Set-Cookie: b=2'])
        ->and(named($response['headers'], 'Content-Type'))->toBe(['Content-Type: application/json'])
        ->and($response['body'])->toBe('{"ok":true}');
});

it('streams with output_buffering on', function (): void {
    $server = Server::start(__DIR__ . '/Fixtures/emit', ['-d', 'output_buffering=4096']);

    try {
        $large = $server->get('/large.php');
        $stray = $server->get('/stray.php');
        $levels = $server->get('/levels.php');
    } finally {
        $server->stop();
    }

    expect($large['status'])->toBe('HTTP/1.1 201 Created')
        ->and(strlen($large['body']))->toBe(1_048_576)
        ->and($levels['body'])->toBe('levels=0')
        ->and($stray['body'])->toBe('stray PsrComponents\Http\Handlers\Exceptions\HeadersAlreadySent');
});
