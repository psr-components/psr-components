<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Exchange;
use PsrComponents\Http\Client\Internal\Http2\Setting;
use PsrComponents\Http\Client\Internal\Http3\Session as Http3Session;
use PsrComponents\Http\Client\Internal\Io\Budget;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Tests\Fixtures\BlockingStream;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Fixtures\ScriptedPeer;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\ScriptedQuic;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function bulkServer(string $protocol, int $bytes): TestServer
{
    $body = str_repeat('b', $bytes);

    return TestServer::start([$protocol === '2'
        ? [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['content-length' => (string) $bytes], $body))->slowly(262_144)]
        : [Reply::with("HTTP/1.1 200 OK\r\nContent-Length: {$bytes}\r\n\r\n" . $body)->slowly(262_144)]]);
}

/** @return array{Connection, ScriptedPeer} */
function scriptedConnection(string $protocol, string $replies, string $held = '', int $gate = 0): array
{
    [$socket, $peer] = ScriptedPeer::connect($replies, $held, $gate);

    return [new Connection('http://example.test:80', Sockets::adopt($socket), $protocol), $peer];
}

/** @param array<string, string> $headers */
function scriptedResponse(string $protocol, string $body, array $headers = []): string
{
    $headers = ['content-length' => (string) strlen($body), ...$headers];

    if ($protocol === '2') {
        return H2::response(1, 200, $headers, $body);
    }

    $head = "HTTP/1.1 200 OK\r\n";

    foreach ($headers as $name => $value) {
        $head .= "{$name}: {$value}\r\n";
    }

    return "{$head}\r\n{$body}";
}

/**
 * @param array<string, string> $headers
 * @return array{?int, int}
 */
function scriptedDownload(string $protocol, string $body, array $headers = []): array
{
    if ($protocol === '3') {
        $quic = new ScriptedQuic(H3::headers([[':status', '200'], ['content-length', (string) strlen($body)], ...array_map(null, array_keys($headers), array_values($headers))]) . H3::data($body));
        $connection = new Connection('https://example.test:443', $quic, '3');
        $connection->session = new Http3Session($quic, budget: $connection->budget);
    } else {
        [$connection] = scriptedConnection($protocol, scriptedResponse($protocol, $body, $headers));
    }

    return Tasks::counted(static fn(): ?int => new Exchange(new HttpFactory(), new HttpFactory(), true)->send(new Request('GET', 'https://example.test/bulk'), $connection, Deadline::in(30))->getBody()->getSize());
}

/** @param ?Closure(int): void $onWrite */
function bulkClient(string $protocol, ?BlockingStream &$sink = null, ?Closure $onWrite = null): Client
{
    return new Client(
        streamFactory: new FailingStreams(static function (string $filename, string $mode) use (&$sink, $onWrite): BlockingStream {
            return $sink = new BlockingStream(new HttpFactory()->createStreamFromFile($filename, $mode), 500, $onWrite);
        }),
        timeout: 30,
        http2: $protocol === '2' ? Http2::PriorKnowledge : Http2::Off,
    );
}

it('lets another task run at least once for each 2 MiB of a download that arrives faster than it is stored', function (string $protocol): void {
    $sink = null;
    $streams = new FailingStreams(static function (string $filename, string $mode) use (&$sink): BlockingStream {
        return $sink = new BlockingStream(new HttpFactory()->createStreamFromFile($filename, $mode), 0);
    });
    [$connection] = scriptedConnection($protocol, scriptedResponse($protocol, str_repeat('b', 8_388_608)));

    [$size, $turns] = Tasks::counted(
        static fn(): ?int => new Exchange(new HttpFactory(), $streams, true)->send(new Request('GET', 'http://example.test/bulk'), $connection, Deadline::in(30))->getBody()->getSize(),
        static function () use (&$sink): bool {
            return $sink instanceof BlockingStream && $sink->written > 0 && $sink->written < 8_388_608;
        },
    );

    expect($size)->toBe(8_388_608)
        ->and($turns)->toBeGreaterThanOrEqual(3);
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2']);

it('lets another task run at least once for each 2 MiB of an upload the peer takes as fast as it is sent', function (string $protocol): void {
    $body = new BlockingStream(new HttpFactory()->createStream(str_repeat('u', 10_485_760)), 0);
    [$connection, $peer] = $protocol === '2'
        ? scriptedConnection($protocol, H2::settings([Setting::InitialWindowSize->value => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535), scriptedResponse($protocol, 'ok'), 10_485_760)
        : scriptedConnection($protocol, scriptedResponse($protocol, 'ok'));

    [$status, $turns] = Tasks::counted(
        static fn(): int => new Exchange(new HttpFactory(), new HttpFactory(), true)->send(new Request('POST', 'http://example.test/bulk', [], $body), $connection, Deadline::in(30))->getStatusCode(),
        static fn(): bool => $body->read >= 1_048_576 && $body->read < 10_485_760,
    );

    expect($status)->toBe(200)
        ->and($peer->written)->toBeGreaterThan(10_485_760)
        ->and($turns)->toBeGreaterThanOrEqual(3);
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2']);

it('lets another task run once for each 2 MiB it stores of a compressed download, however few bytes arrive', function (string $protocol): void {
    $stored = 33_554_432;

    [$size, $turns] = scriptedDownload($protocol, (string) gzencode(str_repeat('a', $stored)), ['content-encoding' => 'gzip']);

    expect($size)->toBe($stored)
        ->and($turns)->toBeGreaterThanOrEqual(intdiv($stored, Budget::BYTES) - 1);
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2', 'HTTP/3' => '3']);

it('lets another task run once for each 2 MiB it stores of an HTTP/3 download that is not compressed, however fast it arrives', function (): void {
    $stored = 33_554_432;

    [$size, $turns] = scriptedDownload('3', str_repeat('a', $stored));

    expect($size)->toBe($stored)
        ->and($turns)->toBeGreaterThanOrEqual(intdiv($stored, Budget::BYTES) - 1);
});

it('lets no other task run while it stores a body of 1 MiB that arrives at once', function (string $protocol, bool $compressed): void {
    $body = str_repeat('b', 1_048_576);

    [$size, $turns] = $compressed
        ? scriptedDownload($protocol, (string) gzencode($body), ['content-encoding' => 'gzip'])
        : scriptedDownload($protocol, $body);

    expect($size)->toBe(1_048_576)
        ->and($turns)->toBe(0);
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2', 'HTTP/3' => '3'])->with(['as it is' => false, 'compressed' => true]);

it('lets a task cancel a download that arrives faster than it is stored, part-way through the body', function (string $protocol): void {
    $server = bulkServer($protocol, 8_388_608);
    $stored = new Condition();
    $client = bulkClient($protocol, onWrite: static function (int $written) use ($stored): void {
        if ($written >= 1_048_576) {
            $stored->wake();
        }
    });

    $outcome = Scope::open(static function (Scope $scope) use ($client, $server, $stored): string {
        $outcome = 'running';
        $download = $scope->spawn(static function () use ($client, $server, &$outcome): void {
            try {
                $outcome = sprintf('%d bytes', $client->sendRequest(new Request('GET', $server->uri('/bulk')))->getBody()->getSize());
            } catch (Cancelled $cancelled) {
                $outcome = 'cancelled';

                throw $cancelled;
            }
        });
        $canceller = $scope->spawn(static function () use ($stored, $download): void {
            $stored->wait();
            $download->cancel();
        });

        while (!$download->done) {
            Task::sleep(0.01);
        }

        $canceller->cancel();

        return $outcome;
    });

    expect($outcome)->toBe('cancelled');
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2']);
