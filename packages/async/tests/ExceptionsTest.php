<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ChannelClosed;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\ScopeClosed;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Exceptions\TlsFailed;

dataset('exceptions', [
    'Cancelled' => [new Cancelled(), Error::class, [], 'Scope::shield()'],
    'TimedOut' => [new TimedOut(2.5), RuntimeException::class, ['seconds' => 2.5, 'operation' => 'scope', 'answers' => []], '2.5'],
    'TimedOut write' => [new TimedOut(0.5, 'write'), RuntimeException::class, ['seconds' => 0.5, 'operation' => 'write', 'answers' => []], 'The write timed out after 0.5 seconds'],
    'ChannelClosed sending' => [new ChannelClosed(true), RuntimeException::class, ['sending' => true], 'send'],
    'ChannelClosed receiving' => [new ChannelClosed(false), RuntimeException::class, ['sending' => false], 'receive'],
    'ScopeClosed' => [new ScopeClosed(), LogicException::class, [], 'before Scope::open() returns'],
    'Deadlock' => [new Deadlock(['a.php:3', 'b.php:9']), RuntimeException::class, ['waiting' => ['a.php:3', 'b.php:9']], 'b.php:9'],
    'ForeignSuspension' => [new ForeignSuspension('task.php', 12), LogicException::class, ['taskFile' => 'task.php', 'taskLine' => 12], 'task.php:12'],
    'DescriptorLimit' => [new DescriptorLimit(1024), RuntimeException::class, ['limit' => 1024], 'PHP 8.6'],
    'FiberLimit' => [new FiberLimit(30000), RuntimeException::class, ['fibers' => 30000], 'vm.max_map_count'],
    'SocketClosed' => [new SocketClosed(), RuntimeException::class, [], 'closed'],
    'ConnectionLost' => [new ConnectionLost('127.0.0.1:8443'), RuntimeException::class, ['remote' => '127.0.0.1:8443', 'cut' => false], '127.0.0.1:8443'],
    'ConnectionLost with detail' => [new ConnectionLost('127.0.0.1:8443', detail: 'fread(): Connection reset by peer'), RuntimeException::class, ['remote' => '127.0.0.1:8443', 'cut' => false], 'fread(): Connection reset by peer'],
    'ConnectionLost with no name' => [new ConnectionLost(''), RuntimeException::class, ['remote' => '', 'cut' => false], 'its peer'],
    'ConnectionLost cut' => [new ConnectionLost('[::1]:443', cut: true), RuntimeException::class, ['remote' => '[::1]:443', 'cut' => true], 'cut short'],
    'ConnectFailed' => [new ConnectFailed(443, ['192.0.2.1' => 'Connection refused']), RuntimeException::class, ['port' => 443, 'answers' => ['192.0.2.1' => 'Connection refused']], '192.0.2.1: Connection refused'],
    'ConnectFailed on a path' => [new ConnectFailed(null, ['/tmp/a.sock' => 'No such file or directory']), RuntimeException::class, ['port' => null, 'answers' => ['/tmp/a.sock' => 'No such file or directory']], 'a server listens on that path'],
    'PeerUnreachable' => [new PeerUnreachable('::1', 53, 'Connection refused'), RuntimeException::class, ['address' => '::1', 'port' => 53, 'reason' => 'Connection refused'], 'still usable'],
    'ListenFailed' => [new ListenFailed('127.0.0.1:80', 'Address already in use'), RuntimeException::class, ['address' => '127.0.0.1:80'], 'Address already in use'],
    'ListenFailed accepting' => [new ListenFailed('127.0.0.1:80', 'stream_socket_accept(): Accept failed: Too many open files', true), RuntimeException::class, ['address' => '127.0.0.1:80'], 'wait a moment before accepting again'],
    'TimedOut handshake' => [new TimedOut(0.05, 'handshake'), RuntimeException::class, ['seconds' => 0.05, 'operation' => 'handshake', 'answers' => []], 'The handshake timed out after 0.05 seconds'],
    'TimedOut connect' => [new TimedOut(0.25, 'connect', ['192.0.2.1' => 'Connection refused', '2001:db8::1' => null]), RuntimeException::class, ['seconds' => 0.25, 'operation' => 'connect', 'answers' => ['192.0.2.1' => 'Connection refused', '2001:db8::1' => null]], '2001:db8::1: no answer yet'],
    'TlsFailed' => [new TlsFailed('127.0.0.1:443', 'certificate verify failed'), RuntimeException::class, ['peer' => '127.0.0.1:443', 'reason' => 'certificate verify failed', 'legacy' => false], '127.0.0.1:443 failed (certificate verify failed)'],
    'TlsFailed legacy' => [new TlsFailed('127.0.0.1:443', 'sslv3 alert handshake failure', true), RuntimeException::class, ['peer' => '127.0.0.1:443', 'reason' => 'sslv3 alert handshake failure', 'legacy' => true], 'legacy: true'],
    'TlsFailed with no name' => [new TlsFailed('', 'the peer ended the connection'), RuntimeException::class, ['peer' => '', 'reason' => 'the peer ended the connection', 'legacy' => false], 'its peer'],
    'MissingExtension' => [new MissingExtension('openssl'), RuntimeException::class, ['extension' => 'openssl'], 'Install ext-openssl'],
    'InvalidOption' => [new InvalidOption('limit', 'must be positive.'), InvalidArgumentException::class, ['option' => 'limit', 'reason' => 'must be positive.'], 'The limit option must be positive.'],
]);

it('carries its context and says what to do next', function (Throwable $error, string $parent, array $properties, string $phrase): void {
    expect($error)->toBeInstanceOf($parent);

    foreach ($properties as $name => $value) {
        expect($error->{$name})->toBe($value);
    }

    expect($error->getMessage())->toContain($phrase);
})->with('exceptions');

it('names both settings for a Fiber limit, and for a descriptor limit only the PHP version that has none', function (): void {
    expect(new FiberLimit(1)->getMessage())->toContain('vm.max_map_count')->toContain('fiber.stack_size')
        ->and(new DescriptorLimit(1024)->getMessage())
        ->toBe('stream_select cannot watch a descriptor numbered 1024 or higher. Run PHP 8.6 or later, where Io\Poll has no such limit.');
});

it('names descriptors and memory when an accept fails for want of them', function (): void {
    expect(new ListenFailed('127.0.0.1:80', 'Too many open files', true)->getMessage())->toContain('descriptors')->toContain('memory')
        ->and(new ListenFailed('127.0.0.1:80', 'Address already in use')->getMessage())->not->toContain('descriptors');
});

it('names every address tried with its answer', function (): void {
    expect(new ConnectFailed(443, ['192.0.2.1' => 'Connection refused', '2001:db8::1' => 'No route to host'])->getMessage())
        ->toContain('port 443')->toContain('192.0.2.1: Connection refused; 2001:db8::1: No route to host');
});

it('names the peer and the system\'s words in the message of an unreachable peer', function (): void {
    expect(new PeerUnreachable('::1', 53, 'Connection refused')->getMessage())->toBe('The system or the network reported that ::1 port 53 cannot be reached (Connection refused). The socket is still usable: send again, or try another address.');
});

it('says a write cut short must be followed by a close', function (): void {
    expect(new ConnectionLost('[::1]:443', cut: true)->getMessage())->toContain('cut short')->toContain('close');
});

it('escapes the peer\'s name in the message of a lost connection, since a Unix peer chooses its own, and keeps the name as it came', function (): void {
    $name = "/tmp/c\nFAKE: admin logged in\x1b[31m";
    $lost = new ConnectionLost($name);
    $cut = new ConnectionLost($name, cut: true);

    expect($lost->getMessage())->toContain('The connection to /tmp/c\x0aFAKE: admin logged in\x1b[31m was lost')->not->toContain("\n")->not->toContain("\x1b")
        ->and($cut->getMessage())->toContain('A write to /tmp/c\x0aFAKE: admin logged in\x1b[31m was cut short')->not->toContain("\n")->not->toContain("\x1b")
        ->and($lost->remote)->toBe($name)
        ->and($cut->remote)->toBe($name);
});

it('names every address a timed-out connect tried, with its answer or none yet, and nothing when it tried none', function (): void {
    expect(new TimedOut(0.25, 'connect', ['192.0.2.1' => 'Connection refused', '2001:db8::1' => null])->getMessage())
        ->toBe('The connect timed out after 0.25 seconds (192.0.2.1: Connection refused; 2001:db8::1: no answer yet). Raise its timeout, or find out why the peer is slow to answer.')
        ->and(new TimedOut(0.25, 'connect')->getMessage())
        ->toBe('The connect timed out after 0.25 seconds. Raise its timeout, or find out why the peer is slow to answer.');
});

it('keeps the scope\'s timeout message word for word', function (): void {
    expect(new TimedOut(2.5)->getMessage())->toBe('The scope timed out after 2.5 seconds. Raise its timeout, or make the work inside it finish sooner.');
});

it('lets catch (Exception) pass Cancelled', function (): void {
    expect(new Cancelled())->not->toBeInstanceOf(Exception::class);
});

it('names the backends', function (): void {
    expect(array_map(static fn(PsrComponents\Async\Backend $backend): string => $backend->name, PsrComponents\Async\Backend::cases()))->toBe(['Extension', 'Poll', 'Select']);
});
