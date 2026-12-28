<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Warnings;

it('reads a failed accept as exhaustion when the system is out of descriptors, buffers or memory', function (string $reason): void {
    expect(Warnings::exhausted('stream_socket_accept(): Accept failed: ' . $reason))->toBeTrue();
})->with(['Too many open files', 'Too many open files in system', 'No file descriptors available', 'No buffer space available', 'Cannot allocate memory', 'Out of memory']);

it('reads any other failed accept as one to wait out', function (string $message): void {
    expect(Warnings::exhausted($message))->toBeFalse();
})->with([
    'stream_socket_accept(): Accept failed: Operation timed out',
    'stream_socket_accept(): Accept failed: Connection timed out',
    'stream_socket_accept(): Accept failed: Resource temporarily unavailable',
    'stream_socket_accept(): Accept failed: Software caused connection abort',
    'stream_socket_accept(): Accept failed: Interrupted system call',
    '',
]);

it('answers a call\'s value with the text of every warning it raised', function (): void {
    [$value, $warnings] = Warnings::collect(static function (): string {
        trigger_error('first', E_USER_WARNING);
        trigger_error('second', E_USER_NOTICE);

        return 'value';
    });

    expect($value)->toBe('value')->and($warnings)->toBe(['first', 'second']);
});

it('restores the handler that was there, and lets an exception through with it restored', function (): void {
    $current = static function (): mixed {
        $handler = set_error_handler(static fn(): bool => false);
        restore_error_handler();

        return $handler;
    };
    $before = $current();

    expect(Warnings::collect(static fn(): int => 7))->toBe([7, []])
        ->and($current())->toBe($before)
        ->and(static fn() => Warnings::collect(static function (): never {
            throw new RuntimeException('through');
        }))->toThrow(RuntimeException::class, 'through')
        ->and($current())->toBe($before);
});

it('reads a datagram the system would not take for now as a full buffer', function (string $message): void {
    expect(Warnings::full($message))->toBeTrue()->and(Warnings::tooLong($message))->toBeFalse();
})->with(['stream_socket_sendto(): Resource temporarily unavailable', "stream_socket_sendto(): No buffer space available\n"]);

it('reads a datagram longer than the system sends as too long', function (): void {
    expect(Warnings::tooLong("stream_socket_sendto(): Message too long\n"))->toBeTrue()
        ->and(Warnings::full('stream_socket_sendto(): Message too long'))->toBeFalse();
});

it('reads any other failed send as neither full nor too long', function (string $message): void {
    expect(Warnings::full($message))->toBeFalse()->and(Warnings::tooLong($message))->toBeFalse();
})->with(['stream_socket_sendto(): Connection refused', 'stream_socket_sendto(): No route to host', 'stream_socket_sendto(): Address family not supported by protocol', '']);
