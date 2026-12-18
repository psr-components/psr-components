<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Http2\Unprocessed;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Factory\HttpFactory;

/** @return array{Session, Connection, resource} */
function socketSession(): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    if ($pair === false) {
        throw new RuntimeException('no socket pair');
    }

    stream_set_blocking($pair[0], false);
    $connection = new Connection('http://example.test:80', $pair[0], '2');

    return [new Session($connection), $connection, $pair[1]];
}

function sessionSend(Session $session, float $timeout, ?Closure $body = null, string $method = 'GET'): Throwable|array
{
    try {
        return $session->send([[':method', $method], [':scheme', 'http'], [':authority', 'example.test'], [':path', '/']], $body ?? static fn(): ?string => null, false, Deadline::in($timeout), static fn(): BodySink => BodySink::open(new HttpFactory(), null, null));
    } catch (Throwable $error) {
        return $error;
    }
}

it('breaks the session when a frame cannot be written', function (): void {
    [$session, $connection, $peer] = socketSession();
    fclose($peer);
    $result = new Loop()->run(static fn(): Throwable|array => sessionSend($session, 1));

    expect($result)->toBeInstanceOf(Failure::class)
        ->and($session->closed())->toBeTrue()
        ->and($connection->reusable)->toBeFalse();
});

it('reports an idle session dead when it cannot answer the server', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::ping('12345678'));
    stream_socket_shutdown($peer, STREAM_SHUT_RD);
    fclose($peer);

    expect(new Loop()->run(static fn(): bool => $session->alive()))->toBeFalse()
        ->and($session->closed())->toBeTrue();
});

it('queues writers behind a blocked frame and breaks the session when a stream is cancelled mid-frame', function (): void {
    [$session, $connection, $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $results = new Loop()->run(static function () use ($session): array {
        $results = [];
        $loop = Loop::running();
        $loop->spawn(static function () use ($session, &$results): void {
            $results['reader'] = sessionSend($session, 0.3);
        });
        $loop->spawn(static function () use ($session, &$results): void {
            Loop::running()->sleep(0.05);
            $sent = 0;
            $results['writer'] = sessionSend($session, 1, static function () use (&$sent): ?string {
                return $sent++ < 256 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        $loop->spawn(static function () use ($session, &$results): void {
            Loop::running()->sleep(0.1);
            $results['queued'] = sessionSend($session, 0.1);
        });

        while (count($results) < 3) {
            $loop->sleep(0.01);
        }

        return $results;
    });

    expect(array_map(static fn(Throwable|array $result): ?NetworkFailure => $result instanceof Failure ? $result->failure : null, $results))
        ->toEqual(['queued' => NetworkFailure::Timeout, 'reader' => NetworkFailure::Timeout, 'writer' => NetworkFailure::Timeout])
        ->and($session->closed())->toBeTrue()
        ->and($connection->reusable)->toBeFalse();
});

it('breaks the session when a frame is left half-handled', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $results = new Loop()->run(static function () use ($session, $peer): array {
        $results = [];
        $loop = Loop::running();
        $loop->spawn(static function () use ($session, &$results): void {
            $result = sessionSend($session, 0.3);
            $results['reader'] = [$result, $session->closed()];
        });
        $loop->spawn(static function () use ($session, &$results): void {
            Loop::running()->sleep(0.05);
            $sent = 0;
            $results['writer'] = sessionSend($session, 0.6, static function () use (&$sent): ?string {
                return $sent++ < 256 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        $loop->spawn(static function () use ($peer, &$results): void {
            Loop::running()->sleep(0.15);
            fwrite($peer, H2::response(1, 200) . H2::ping('blocked!'));
            $results['peer'] = [];
        });

        while (count($results) < 3) {
            $loop->sleep(0.01);
        }

        return $results;
    });

    expect($results['reader'][0])->toBeInstanceOf(Failure::class)
        ->and($results['reader'][1])->toBeTrue();
});

it('fails a request queued behind a frame as not sent when the session breaks', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    $results = new Loop()->run(static function () use ($session): array {
        $results = [];
        $loop = Loop::running();
        $loop->spawn(static function () use ($session, &$results): void {
            $sent = 0;
            $results['writer'] = sessionSend($session, 0.2, static function () use (&$sent): ?string {
                return $sent++ < 256 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        $loop->spawn(static function () use ($session, &$results): void {
            Loop::running()->sleep(0.05);
            $results['queued'] = sessionSend($session, 1);
        });

        while (count($results) < 2) {
            $loop->sleep(0.01);
        }

        return $results;
    });

    expect($results['writer'])->toBeInstanceOf(Failure::class)
        ->and($results['queued'])->toBeInstanceOf(Failure::class)
        ->and([$results['queued']->failure, $results['queued']->sent, $results['queued']->stale])->toBe([NetworkFailure::Closed, false, true]);
});

it('reports a request queued behind a frame as unprocessed when a GOAWAY arrives', function (): void {
    [$session, , $peer] = socketSession();
    fwrite($peer, H2::settings([4 => 0x7fffffff]) . H2::windowUpdate(0, 0x7fffffff - 65_535));
    stream_set_blocking($peer, false);
    $results = new Loop()->run(static function () use ($session, $peer): array {
        $results = [];
        $loop = Loop::running();
        $loop->spawn(static function () use ($session, &$results): void {
            $results['reader'] = sessionSend($session, 1);
        });
        $loop->spawn(static function () use ($session, &$results): void {
            Loop::running()->sleep(0.05);
            $sent = 0;
            $results['writer'] = sessionSend($session, 1, static function () use (&$sent): ?string {
                return $sent++ < 64 ? str_repeat('w', 65_536) : null;
            }, 'POST');
        });
        $loop->spawn(static function () use ($session, &$results): void {
            Loop::running()->sleep(0.1);
            $results['queued'] = sessionSend($session, 1);
        });
        $loop->sleep(0.15);
        fwrite($peer, H2::goaway(1));

        while (count($results) < 2) {
            fread($peer, 1_048_576);
            $loop->sleep(0.005);
        }

        fwrite($peer, H2::response(1, 200, [], 'ok'));

        while (count($results) < 3) {
            $loop->sleep(0.01);
        }

        return $results;
    });

    expect($results['reader'])->toBeArray()
        ->and($results['writer'])->toBeInstanceOf(Unprocessed::class)
        ->and($results['queued'])->toBeInstanceOf(Unprocessed::class);
});
