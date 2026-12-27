<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http2\Setting;
use PsrComponents\Http\Client\Tests\Fixtures\BlockingStream;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Support\H2;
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
    $server = bulkServer($protocol, 8_388_608);
    $client = bulkClient($protocol, $sink);

    [$size, $turns] = Tasks::counted(
        static fn(): ?int => $client->sendRequest(new Request('GET', $server->uri('/bulk')))->getBody()->getSize(),
        static function () use (&$sink): bool {
            return $sink instanceof BlockingStream && $sink->written > 0 && $sink->written < 8_388_608;
        },
    );

    expect($size)->toBe(8_388_608)
        ->and($turns)->toBeGreaterThanOrEqual(3);
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2']);

it('lets another task run at least once for each 2 MiB of an upload the server reads as fast as it is sent', function (string $protocol): void {
    $server = TestServer::start([$protocol === '2'
        ? [Reply::h2(H2::settings([Setting::InitialWindowSize->value => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535)), Reply::h2(H2::response(1, 200, [], 'ok'))]
        : [Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);
    $client = new Client(timeout: 30, http2: $protocol === '2' ? Http2::PriorKnowledge : Http2::Off);
    $body = new BlockingStream(new HttpFactory()->createStream(str_repeat('u', 10_485_760)), 500);

    [$status, $turns] = Tasks::counted(
        static fn(): int => $client->sendRequest(new Request('POST', $server->uri('/bulk'), [], $body))->getStatusCode(),
        static fn(): bool => $body->read >= 1_048_576 && $body->read < 10_485_760,
    );

    expect($status)->toBe(200)
        ->and($turns)->toBeGreaterThanOrEqual(3);
})->with(['HTTP/1.1' => '1.1', 'HTTP/2' => '2']);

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
