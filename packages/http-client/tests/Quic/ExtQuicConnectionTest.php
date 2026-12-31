<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Ext\ExtQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\NoAddress;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;

function extConnect(Connection $fake, ?Tls $tls = null, string $host = 'example.test', ?Closure $applicationError = null): ExtQuicConnection
{
    Connection::$connecting = static fn(): Connection => $fake;

    return ExtQuicConnection::connect('192.0.2.1', $host, 443, $tls ?? Tls::insecure(), ['h3'], $applicationError);
}

function extCalls(Connection $fake, string $method): array
{
    return array_values(array_filter($fake->calls, static fn(array $call): bool => $call[0] === $method));
}

function extStrict(): Tls
{
    return new Tls(caFile: Certificates::authority()['caFile']);
}

afterEach(function (): void {
    if (!extension_loaded('psr_http')) {
        Connection::$connecting = null;
    }
});

it('opens the extension connection to the address, with the PHP path\'s parameters and the bare host as the server name', function (): void {
    $seen = [];
    Connection::$connecting = static function (mixed ...$arguments) use (&$seen): Connection {
        $seen[] = $arguments;

        return Connection::scripted([]);
    };
    ExtQuicConnection::connect('::1', '[::1]', 443, Tls::insecure(), ['h3']);
    ExtQuicConnection::connect('192.0.2.1', 'example.test', 8443, Tls::insecure(), ['h3']);

    expect(array_map(static fn(array $call): array => array_slice($call, 0, 4), $seen))->toBe([['::1', 443, '::1', ['h3']], ['192.0.2.1', 8443, 'example.test', ['h3']]])
        ->and($seen[0][4])->toBe([
            'maxIdleTimeout' => 30_000, 'initialMaxData' => 16_777_216, 'initialMaxStreamDataBidiLocal' => 4_194_304,
            'initialMaxStreamDataBidiRemote' => 0, 'initialMaxStreamDataUni' => 1_048_576, 'initialMaxStreamsBidi' => 0,
            'initialMaxStreamsUni' => 16, 'ackDelayExponent' => 3, 'maxAckDelay' => 25, 'activeConnectionIdLimit' => 4,
        ]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('turns an address the system cannot look up into Connect naming the address, as the PHP path does, since it is handed no name', function (): void {
    Connection::$connecting = static fn(): never => throw new Exception(Exception::RESOLVE, 'Name or service not known');

    try {
        ExtQuicConnection::connect('fe80::1%zz9', '[fe80::1%zz9]', 443, Tls::insecure(), ['h3']);
        $caught = null;
    } catch (Failure $failure) {
        $caught = $failure;
    }

    expect($caught?->failure)->toBe(NetworkFailure::Connect)
        ->and($caught?->getMessage())->toBe(Failures::dial('fe80::1%zz9', 443, 'Name or service not known')->getMessage());
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('passes each seam call through and returns what the extension returns', function (string $method, array $arguments, mixed $return): void {
    $fake = Connection::scripted([$method => [$return]]);
    $quic = extConnect($fake);

    expect($quic->{$method}(...$arguments))->toBe($return)
        ->and(extCalls($fake, $method))->toBe([[$method, $arguments]]);
})->with([
    'nextTimer' => ['nextTimer', [], 0.5],
    'process' => ['process', [], null],
    'established' => ['established', [], true],
    'answered' => ['answered', [], true],
    'alpn' => ['alpn', [], 'h3'],
    'openBidirectional' => ['openBidirectional', [], 4],
    'availableBidirectional' => ['availableBidirectional', [], 3],
    'openUnidirectional' => ['openUnidirectional', [], 2],
    'write' => ['write', [4, 'ab', true], 2],
    'writable' => ['writable', [4], 7],
    'read' => ['read', [4], 'xy'],
    'finished' => ['finished', [4], true],
    'incoming' => ['incoming', [], [4, 8]],
    'resetReceived' => ['resetReceived', [4], 9],
    'resetFinalSize' => ['resetFinalSize', [4], 11],
    'stopReceived' => ['stopReceived', [4], 10],
    'reset' => ['reset', [4, 5], null],
    'stop' => ['stop', [4, 5], null],
    'keepAlive' => ['keepAlive', [true], null],
    'close' => ['close', [3, 'why'], null],
    'closed' => ['closed', [], true],
])->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('waits on the socket the extension hands it until the socket is readable, or for 5 s until its kick is woken after 0.05 s', function (): void {
    [$readable, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    [$silent, $kept] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    fwrite($writer, 'x');
    $fake = Connection::scripted(['socket' => [$readable, $silent]]);
    $quic = extConnect($fake);
    [$ready, $kicked] = Tasks::run(static function () use ($quic): array {
        $started = hrtime(true);
        $quic->wait(5.0);
        $ready = (hrtime(true) - $started) / 1e9;
        $kick = new Condition();
        Tasks::spawn(static function () use ($kick): void {
            Task::sleep(0.05);
            $kick->wake();
        });
        $started = hrtime(true);
        $quic->wait(5.0, $kick);

        return [$ready, (hrtime(true) - $started) / 1e9];
    });
    fclose($writer);
    fclose($kept);

    expect($ready)->toBeLessThan(1.0)
        ->and($kicked)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(1.0)
        ->and(extCalls($fake, 'socket'))->toBe([['socket', []], ['socket', []]]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('gives another task a turn when it waits 0 s on the socket the extension hands it', function (): void {
    [$silent, $kept] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
    $quic = extConnect(Connection::scripted(['socket' => [$silent]]));
    $turned = Tasks::run(static function () use ($quic): bool {
        $turned = false;
        Tasks::spawn(static function () use (&$turned): void {
            $turned = true;
        });
        $quic->wait(0.0);

        return $turned;
    });
    fclose($kept);

    expect($turned)->toBeTrue();
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('rejects a chain the PHP validator rejects, with one verdict', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [null, []]]);
    $quic = extConnect($fake, extStrict(), 'localhost');
    $quic->process();
    $first = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $first = $failure;
    }

    expect($first?->failure)->toBe(NetworkFailure::Tls)
        ->and($first?->getMessage())->toBe('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x12a, TLS alert BadCertificate): the server sent no certificate')
        ->and(extCalls($fake, 'verdict'))->toBe([['verdict', [42, 'the server sent no certificate']]]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('keeps the connection failed for every call after a rejected chain', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [[]]]);
    $quic = extConnect($fake, extStrict(), 'localhost');
    $first = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $first = $failure;
    }

    $again = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $again = $failure;
    }

    $broken = Connection::scripted(['pendingCertificates' => [[]], 'read' => [new Exception(Exception::HANDSHAKE, 'later', alert: 42)]]);
    $other = extConnect($broken, extStrict(), 'localhost');

    try {
        $other->process();
    } catch (Failure) {
    }

    $later = null;

    try {
        $other->read(0);
    } catch (Failure $failure) {
        $later = $failure;
    }

    expect($first)->toBeInstanceOf(Failure::class)
        ->and($again)->toBe($first)
        ->and(extCalls($fake, 'process'))->toHaveCount(1)
        ->and(extCalls($fake, 'verdict'))->toHaveCount(1)
        ->and(extCalls($fake, 'pendingCertificates'))->toHaveCount(1)
        ->and($later?->getMessage())->toContain('the server sent no certificate');
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('fails the handshake with an internal error when the validator throws something else', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [[[]]]]);
    $quic = extConnect($fake, extStrict(), 'localhost');
    $first = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $first = $failure;
    }

    $again = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $again = $failure;
    }

    expect($first?->failure)->toBe(NetworkFailure::Tls)
        ->and($first?->getMessage())->toContain('TLS alert InternalError')
        ->and($again)->toBe($first)
        ->and(extCalls($fake, 'verdict'))->toHaveCount(1)
        ->and(extCalls($fake, 'verdict')[0][1][0])->toBe(80)
        ->and(extCalls($fake, 'pendingCertificates'))->toHaveCount(1);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('still reports the rejection when the extension fails while taking the verdict', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [[]], 'verdict' => [new Exception(Exception::CLOSED, 'gone', 0)]]);
    $quic = extConnect($fake, extStrict(), 'localhost');
    $caught = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $caught = $failure;
    }

    expect($caught?->failure)->toBe(NetworkFailure::Tls)
        ->and($caught?->getMessage())->toContain('the server sent no certificate');
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('gives no verdict when asking for the chain fails', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [new Exception(Exception::UNREACHABLE)]]);
    $quic = extConnect($fake, extStrict(), 'localhost');
    $caught = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $caught = $failure;
    }

    expect($caught?->getMessage())->toBe(Failures::unreachable()->getMessage())
        ->and(extCalls($fake, 'verdict'))->toBe([]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('lets a misuse error from the validator step through without a verdict', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [new LogicException('misuse')]]);
    $quic = extConnect($fake, extStrict(), 'localhost');

    expect(static fn() => $quic->process())->toThrow(LogicException::class, 'misuse')
        ->and(extCalls($fake, 'verdict'))->toBe([]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('accepts a chain the validator accepts and never asks again', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [['der']]]);
    $quic = extConnect($fake);
    $quic->process();
    $quic->process();
    $quic->process();
    $quic->process();

    expect(extCalls($fake, 'verdict'))->toBe([['verdict', [null]]])
        ->and(extCalls($fake, 'pendingCertificates'))->toHaveCount(1)
        ->and(extCalls($fake, 'process'))->toHaveCount(4);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('keeps asking until the extension has a chain', function (): void {
    $fake = Connection::scripted(['pendingCertificates' => [null, null, ['der']]]);
    $quic = extConnect($fake);
    $quic->process();
    $quic->process();

    expect(extCalls($fake, 'verdict'))->toBe([]);

    $quic->process();

    expect(extCalls($fake, 'verdict'))->toBe([['verdict', [null]]]);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('refuses a port and an address the extension would not, before it calls the extension', function (string $address, int $port, Failure $expected): void {
    $called = false;
    Connection::$connecting = static function () use (&$called): Connection {
        $called = true;

        return Connection::scripted([]);
    };
    $caught = null;

    try {
        ExtQuicConnection::connect($address, 'example.test', $port, Tls::insecure(), ['h3']);
    } catch (Failure $failure) {
        $caught = $failure;
    }

    expect([$caught?->failure, $caught?->getMessage(), $called])->toBe([$expected->failure, $expected->getMessage(), false]);
})->with([
    'port 0' => ['192.0.2.1', 0, Failures::dial('192.0.2.1', 0, 'a port must be between 1 and 65535')],
    'port 65,536' => ['192.0.2.1', 65_536, Failures::dial('192.0.2.1', 65_536, 'a port must be between 1 and 65535')],
    'an empty address' => ['', 443, new Failure(NetworkFailure::Connect, NoAddress::handed(''))],
    'an address with a null byte' => ["a\x00b", 443, new Failure(NetworkFailure::Connect, NoAddress::handed('a\000b'))],
    'a name' => ['localhost', 443, new Failure(NetworkFailure::Connect, NoAddress::handed('localhost'))],
    'an IPv6 address in brackets' => ['[::1]', 443, new Failure(NetworkFailure::Connect, NoAddress::handed('[::1]'))],
])->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('turns each extension event into the PHP path\'s failure', function (string $key, array $arguments, bool $answered = true): void {
    $applicationError = static fn(int $code): string => sprintf('app error %d', $code);
    $fake = Connection::scripted(['process' => [new Exception(...$arguments)], 'answered' => [$answered]]);
    $quic = extConnect($fake, null, 'example.test', $applicationError);
    $expected = [
        'resolve' => Failures::dial('192.0.2.1', 443, 'no such host'),
        'connect' => Failures::dial('192.0.2.1', 443, 'refused'),
        'refused' => Failures::refused(443, '192.0.2.1'),
        'refusedAfterAnAnswer' => Failures::unreachable(false),
        'unreachable' => Failures::unreachable(),
        'version' => Failures::versionNegotiation(),
        'handshake' => Failures::handshake(120, 'no alpn'),
        'protocol' => Failures::local(0x3, 'too much'),
        'peer' => Failures::peerClosed(true, 0x10c, 'bye', $applicationError),
        'peerTransport' => Failures::peerClosed(false, 0x3, 'bye', $applicationError),
        'closed' => Failures::closed(0x100, 'done', $applicationError),
        'socketClosed' => Failures::socketClosed(),
        'idle' => Failures::idle(30_000_000_000, true),
        'reset' => Failures::statelessReset(),
    ][$key];
    $caught = null;

    try {
        $quic->process();
    } catch (Failure $failure) {
        $caught = $failure;
    }

    expect($caught)->toBeInstanceOf(Failure::class)
        ->and($caught?->failure)->toBe($expected->failure)
        ->and($caught?->getMessage())->toBe($expected->getMessage());
})->with([
    'resolve' => ['resolve', [1, 'no such host']],
    'connect' => ['connect', [2, 'refused']],
    'refused' => ['refused', [3], false],
    'refused after the server answered' => ['refusedAfterAnAnswer', [3]],
    'unreachable' => ['unreachable', [4]],
    'version' => ['version', [5]],
    'handshake' => ['handshake', [6, 'no alpn', null, false, 120]],
    'protocol' => ['protocol', [7, 'too much', 0x3]],
    'peer' => ['peer', [8, 'bye', 0x10c, true]],
    'peerTransport' => ['peerTransport', [8, 'bye', 0x3, false]],
    'closed' => ['closed', [9, 'done', 0x100]],
    'closed without an error code, as when its socket is closed from outside' => ['socketClosed', [9, 'the UDP socket was closed outside the connection']],
    'idle' => ['idle', [10, '', null, false, null, 30_000_000_000]],
    'reset' => ['reset', [11]],
])->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('throws the same failure object from every later call', function (): void {
    $fake = Connection::scripted([
        'process' => [new Exception(Exception::UNREACHABLE)],
        'read' => [new Exception(Exception::STATELESS_RESET)],
    ]);
    $quic = extConnect($fake);
    $thrown = [];

    foreach ([static fn() => $quic->process(), static fn() => $quic->read(0)] as $call) {
        try {
            $call();
        } catch (Failure $failure) {
            $thrown[] = $failure;
        }
    }

    expect($thrown)->toHaveCount(2)
        ->and($thrown[1])->toBe($thrown[0])
        ->and($thrown[0]->getMessage())->toBe(Failures::unreachable()->getMessage());
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('still reads from the extension after a failure', function (): void {
    $fake = Connection::scripted([
        'process' => [new Exception(Exception::UNREACHABLE)],
        'read' => ['tail'],
        'finished' => [true],
        'incoming' => [[4]],
        'resetReceived' => [9],
        'resetFinalSize' => [11],
    ]);
    $quic = extConnect($fake);

    try {
        $quic->process();
    } catch (Failure) {
    }

    expect($quic->read(4))->toBe('tail')
        ->and($quic->finished(4))->toBeTrue()
        ->and($quic->incoming())->toBe([4])
        ->and($quic->resetReceived(4))->toBe(9)
        ->and($quic->resetFinalSize(4))->toBe(11);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('lets a misuse error through unchanged', function (): void {
    $error = new LogicException('stream 4 is not writable');
    $quic = extConnect(Connection::scripted(['write' => [$error]]));
    $caught = null;

    try {
        $quic->write(4, 'x');
    } catch (LogicException $logic) {
        $caught = $logic;
    }

    expect($caught)->toBe($error);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');
