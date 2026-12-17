<?php

declare(strict_types=1);

use PsrComponents\Tools\Docs\ExternalLinks;

function freePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($server, false);
    fclose($server);

    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

beforeAll(function (): void {
    $port = freePort();
    $GLOBALS['psr-components-server'] = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/../Fixtures/server.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    $GLOBALS['psr-components-server-url'] = "http://127.0.0.1:{$port}";

    for ($attempt = 0; $attempt < 100; ++$attempt) {
        $socket = @fsockopen('127.0.0.1', $port);

        if (false !== $socket) {
            fclose($socket);

            return;
        }

        usleep(20_000);
    }
});

afterAll(function (): void {
    proc_terminate($GLOBALS['psr-components-server']);
    proc_close($GLOBALS['psr-components-server']);
});

it('returns the final status of a URL', function (string $path, int $status): void {
    expect(new ExternalLinks()->status($GLOBALS['psr-components-server-url'] . $path))->toBe($status);
})->with([
    'ok' => ['/ok', 200],
    'missing' => ['/missing', 404],
    'redirect' => ['/moved', 200],
    'HEAD not allowed' => ['/get-only', 200],
]);

it('returns null when the server cannot be reached', function (): void {
    expect(new ExternalLinks(timeout: 1.0)->status('http://127.0.0.1:' . freePort() . '/ok'))->toBeNull();
});
