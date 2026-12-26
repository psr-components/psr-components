<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\SpyQuic;
use PsrComponents\Http\Client\Tests\Support\Tasks;

afterEach(fn() => H3Server::stopAll());

it('ends its socket wait when its kick is woken, and looks again', function (): void {
    $server = H3Server::start([]);
    [$silent, $kept] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    [$looks, $elapsed] = Tasks::run(static function () use ($server, $silent): array {
        $quic = new SpyQuic(H3::connect($server));
        $quic->socket = $silent;
        $quic->timer = static fn(?float $timer): ?float => null;
        $kick = new Condition();
        $looks = 0;
        Tasks::spawn(static function () use ($kick): void {
            Task::sleep(0.05);
            $kick->wake();
        });
        $started = hrtime(true);
        Driver::until($quic, static function () use (&$looks): bool {
            return ++$looks === 2;
        }, Deadline::in(5), $kick);

        return [$looks, (hrtime(true) - $started) / 1e9];
    });
    fclose($kept);

    expect($looks)->toBe(2)->and($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(1.0);
});
