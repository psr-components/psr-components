<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Tasks;

function readyPair(): array
{
    return stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
}

it('says whether the socket turned ready, and takes a wait longer than async allows', function (): void {
    [$a, $b] = readyPair();
    $result = Tasks::run(static function () use ($a, $b): array {
        $idle = Ready::readable($a, 0.02);
        fwrite($b, 'x');

        return [$idle, Ready::readable($a, 1.0), Ready::readable($a, 9.3e9)];
    });

    expect($result)->toBe([false, true, true])->and(Ready::LONGEST)->toBe(9_223_372_036.0);
});

it('fails as Closed, with no exception of async, on a socket that is already closed', function (): void {
    [$a] = readyPair();
    fclose($a);

    expect(static fn() => Tasks::run(static fn(): bool => Ready::readable($a, 1.0)))->toThrow(function (Failure $failure): void {
        expect($failure->failure)->toBe(NetworkFailure::Closed)
            ->and($failure->getMessage())->toBe('the socket was closed before the client could wait on it');
    });
});

it('lets a timeout async refuses pass as async threw it', function (): void {
    [$a] = readyPair();

    expect(static fn() => Tasks::run(static fn(): bool => Ready::readable($a, -1.0)))->toThrow(function (InvalidOption $error): void {
        expect($error->option)->toBe('timeout');
    });
});

it('says why stream_select() cannot watch a descriptor numbered 1,024 or higher', function (): void {
    $failure = Descriptors::high(static function (): ?Failure {
        [$a] = readyPair();

        try {
            Tasks::run(static fn(): bool => Ready::readable($a, 1.0));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the socket has descriptor 1024 or higher, which is beyond what stream_select() can watch. Keep fewer files and sockets open, or run where the runtime waits with Io\\Poll (PHP 8.6 or later, except on Windows)');
})->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it('watches a descriptor numbered 1,024 or higher on Io\Poll', function (): void {
    $ready = Descriptors::high(static function (): bool {
        [$a, $b] = readyPair();
        fwrite($b, 'x');

        return Tasks::run(static fn(): bool => Ready::readable($a, 1.0));
    });

    expect($ready)->toBeTrue();
})->skip(PHP_VERSION_ID < 80_600, 'stream_select() cannot watch it.');
