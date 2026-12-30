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

it('keeps what a window had caught when another window opens and closes inside it', function (bool $warns): void {
    Warnings::start();

    try {
        trigger_error('outer', E_USER_WARNING);
        [, $inner] = Warnings::collect(static fn(): bool => $warns && trigger_error('inner', E_USER_WARNING));
    } finally {
        $outer = Warnings::stop();
    }

    expect($outer)->toBe(['outer'])->and($inner)->toBe($warns ? ['inner'] : []);
})->with(['when the inner window catches nothing' => [false], 'when the inner window catches a warning' => [true]]);

it('gives a window opened inside another its own warnings only, and goes on catching for the outer one with the same handler', function (): void {
    $current = static function (): mixed {
        $handler = set_error_handler(static fn(): bool => false);
        restore_error_handler();

        return $handler;
    };
    $before = $current();
    Warnings::start();

    try {
        $during = $current();
        [, $inner] = Warnings::collect(static fn(): bool => trigger_error('inner', E_USER_WARNING));
        $after = $current();
        trigger_error('outer', E_USER_WARNING);
    } finally {
        $outer = Warnings::stop();
    }

    expect($inner)->toBe(['inner'])
        ->and($outer)->toBe(['outer'])
        ->and($during)->not->toBe($before)
        ->and($after)->toBe($during)
        ->and($current())->toBe($before);
});

it('nests windows three deep, each with its own warnings in the order they were raised', function (): void {
    Warnings::start();

    try {
        trigger_error('a', E_USER_WARNING);
        Warnings::start();

        try {
            trigger_error('b', E_USER_WARNING);
            [, $inner] = Warnings::collect(static fn(): bool => trigger_error('c', E_USER_WARNING));
            trigger_error('b again', E_USER_WARNING);
        } finally {
            $middle = Warnings::stop();
        }

        trigger_error('a again', E_USER_WARNING);
    } finally {
        $outer = Warnings::stop();
    }

    expect([$outer, $middle, $inner])->toBe([['a', 'a again'], ['b', 'b again'], ['c']])
        ->and(Warnings::collect(static fn(): int => 7))->toBe([7, []]);
});

it('keeps a deciding warning when a signal handler that runs before the window closes opens a window of its own', function (): void {
    $ran = false;
    $async = pcntl_async_signals(true);
    $previous = pcntl_signal_get_handler(SIGUSR1);
    pcntl_signal(SIGUSR1, static function () use (&$ran): void {
        $ran = true;
        Warnings::collect(static fn(): bool => true);
    });

    try {
        Warnings::start();

        try {
            trigger_error('deciding', E_USER_WARNING);
            posix_kill((int) getmypid(), SIGUSR1);
        } finally {
            $caught = Warnings::stop();
        }
    } finally {
        pcntl_signal(SIGUSR1, $previous);
        pcntl_async_signals($async);
    }

    expect($ran)->toBeTrue()->and($caught)->toBe(['deciding']);
})->skip(!extension_loaded('pcntl') || !extension_loaded('posix'), 'needs pcntl and posix to send a signal');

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

it('reads the peer\'s handshake_failure alert in the words of each OpenSSL', function (string $message): void {
    expect(Warnings::handshakeFailure($message))->toBeTrue();
})->with([
    'OpenSSL 3.5' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000410:SSL routines::ssl/tls alert handshake failure",
    'OpenSSL 4.1' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000410:SSL routines::tls alert handshake failure",
    'OpenSSL 1.1.1' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:14094410:SSL routines:ssl3_read_bytes:sslv3 alert handshake failure",
]);

it('reads no other failed handshake as the peer\'s handshake_failure alert', function (string $message): void {
    expect(Warnings::handshakeFailure($message))->toBeFalse();
})->with([
    'a protocol version alert from OpenSSL 1.1.1' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:1409442E:SSL routines:ssl3_read_bytes:tlsv1 alert protocol version",
    'a protocol version alert' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A00042E:SSL routines::tlsv1 alert protocol version",
    'an unknown CA alert' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000418:SSL routines::tlsv1 alert unknown ca",
    'a certificate it refused' => "stream_socket_enable_crypto(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
    'the words without the code' => 'stream_socket_enable_crypto(): the peer sent a tls alert handshake failure',
    'nothing' => '',
]);
