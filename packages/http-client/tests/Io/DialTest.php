<?php

declare(strict_types=1);

use Psr\Http\Message\UriInterface;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Certificates as AsyncCertificates;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\Tls as AsyncTls;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Dial;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\TlsClients;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\ForgedUri;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\SlowResolver;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Uri;

afterEach(function (): void {
    TestServer::stopAll();
});

function dialed(UriInterface|string $uri, ResolverInterface $resolver, Tls $tls = new Tls(), float $connectTimeout = 5, ?Deadline $deadline = null, array $alpn = []): Connection|Failure
{
    try {
        return Dial::tcp(is_string($uri) ? new Uri($uri) : $uri, $tls, $alpn, $resolver, $connectTimeout, $deadline ?? Deadline::in(5));
    } catch (Failure $failure) {
        return $failure;
    }
}

function refused(Connection|Failure $outcome): Failure
{
    if ($outcome instanceof Connection) {
        $outcome->close();

        throw new RuntimeException('The dial connected where it should have failed.');
    }

    return $outcome;
}

function ipv6Loopback(): bool
{
    $socket = @stream_socket_server('tcp://[::1]:0');

    if ($socket === false) {
        return false;
    }

    fclose($socket);

    return true;
}

it('asks the resolver once for a name and dials what it answers', function (): void {
    $server = TestServer::start([[]]);
    $dns = new FakeResolver();
    $dns->returns('ok.test', ['127.0.0.1']);
    $connection = Tasks::run(static fn(): Connection|Failure => dialed('http://ok.test:' . $server->port() . '/', $dns));

    expect($connection)->toBeInstanceOf(Connection::class);
    $connection->close();

    expect([$dns->resolved(), $connection->remote])->toBe([['ok.test'], '127.0.0.1:' . $server->port()]);
});

it('dials an IP address as given, bracketed or not, and never asks the resolver', function (string $address, string $host): void {
    if ($address === '::1' && !ipv6Loopback()) {
        $this->markTestSkipped('this system has no IPv6 loopback');
    }

    $dns = new FakeResolver();
    [$remote, $expected] = Tasks::run(static function () use ($address, $host, $dns): array {
        $listener = Tcp::listen($address, 0);
        $outcome = dialed("http://{$host}:{$listener->port}/", $dns);
        $listener->close();
        $remote = $outcome instanceof Connection ? $outcome->remote : $outcome->getMessage();

        if ($outcome instanceof Connection) {
            $outcome->close();
        }

        return [$remote, "{$host}:{$listener->port}"];
    });

    expect($remote)->toBe($expected);
    $dns->assertNothingAsked();
})->with(['IPv4' => ['127.0.0.1', '127.0.0.1'], 'IPv6 in brackets' => ['::1', '[::1]']]);

it('dials an IPv6 address with its zone and never asks the resolver', function (UriInterface $uri, string $zoned): void {
    $dns = new FakeResolver();
    $outcome = Tasks::run(static fn(): Connection|Failure => dialed($uri, $dns, connectTimeout: 1));
    $failure = $outcome instanceof Failure ? $outcome->failure : null;

    if ($outcome instanceof Connection) {
        $outcome->close();
    }

    expect($outcome instanceof Connection || ($failure === NetworkFailure::Connect && str_contains($outcome->getMessage(), $zoned)))->toBeTrue();
    $dns->assertNothingAsked();
})->with(static function (): array {
    $zoned = 'fe80::1%' . (PHP_OS_FAMILY === 'Darwin' ? 'lo0' : 'lo');
    $port = TestServer::closedPort();

    return [
        'bare' => [new ForgedUri(new Uri("http://127.0.0.1:{$port}/"), $zoned), $zoned],
        'in brackets' => [new ForgedUri(new Uri("http://127.0.0.1:{$port}/"), "[{$zoned}]"), $zoned],
        'in brackets over https, its TlsClient built without a name, to a closed port where no handshake starts' => [new ForgedUri(new Uri("https://127.0.0.1:{$port}/"), "[{$zoned}]"), $zoned],
    ];
});

it('dials the zone of an IPv6 host written after %25, as RFC 6874 writes it in a URI, or after a bare %, and never asks the resolver', function (string $written): void {
    $zone = PHP_OS_FAMILY === 'Darwin' ? 'lo0' : 'lo';

    try {
        $listener = Tcp::listen("fe80::1%{$zone}", 0);
    } catch (Throwable $error) {
        $this->markTestSkipped("fe80::1%{$zone} cannot be bound here: {$error->getMessage()}");
    }

    $dns = new FakeResolver();
    $host = str_replace('ZONE', $zone, $written);
    [$outcome, $accepted] = Tasks::run(static function () use ($listener, $host, $dns): array {
        $accepting = Tasks::spawn(static fn(): ?Connection => $listener->accept(timeout: 5));
        $outcome = dialed(new ForgedUri(new Uri("http://127.0.0.1:{$listener->port}/"), $host), $dns, connectTimeout: 5);
        $accepted = $accepting->await();
        $listener->close();
        $accepted?->close();

        if ($outcome instanceof Connection) {
            $outcome->close();
        }

        return [$outcome instanceof Connection ? 'connected' : $outcome->getMessage(), $accepted instanceof Connection];
    });

    expect([$outcome, $accepted])->toBe(['connected', true]);
    $dns->assertNothingAsked();
})->with([
    'in brackets, after %25' => ['[fe80::1%25ZONE]'],
    'in brackets, after %' => ['[fe80::1%ZONE]'],
    'bare, after %25' => ['fe80::1%25ZONE'],
    'bare, after %' => ['fe80::1%ZONE'],
]);

it('reads %25 with nothing after it as the zone 25, the bare % being the delimiter, and dials it as an address', function (): void {
    $dns = new FakeResolver();
    $outcome = refused(Tasks::run(static fn(): Connection|Failure => dialed(new ForgedUri(new Uri('http://127.0.0.1:' . TestServer::closedPort() . '/'), '[fe80::1%25]'), $dns, connectTimeout: 1)));

    expect([$outcome->failure, str_contains($outcome->getMessage(), 'fe80::1%25')])->toBe([NetworkFailure::Connect, true]);
    $dns->assertNothingAsked();
});

it('refuses a zone after %25 that no system takes as Resolve, saying what brackets hold', function (string $host): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed(new ForgedUri(new Uri('http://127.0.0.1:80/'), $host), $dns)));

    expect([$failure->failure, str_contains($failure->getMessage(), 'brackets hold only an IPv6 address')])->toBe([NetworkFailure::Resolve, true]);
    $dns->assertNothingAsked();
})->with(['[fe80::1%25en%200]', '[fe80::1%25' . str_repeat('a', 33) . ']', '[1.2.3.4%25en0]']);

it('refuses a host with a colon that is no IP address the client can connect to, before the resolver, as Resolve', function (string $host): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed(new ForgedUri(new Uri('http://127.0.0.1:80/'), $host), $dns)));

    expect([$failure->failure, str_contains($failure->getMessage(), trim($host, '[]'))])->toBe([NetworkFailure::Resolve, true]);
    $dns->assertNothingAsked();
})->with(['[fe80::1%en 0]', '[fe80::1%]', '[v1.fe80::1]', '[1.2.3.4%en0:1]', 'fe80::1%', 'v1.fe80::1', '1.2.3.4%en0:1', 'fe80::1%' . str_repeat('a', 33)]);

it('refuses brackets around anything but an IPv6 address as Resolve, saying what brackets hold, before the resolver', function (string $host, string $scheme): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed(new ForgedUri(new Uri("{$scheme}://127.0.0.1:80/"), $host), $dns)));

    expect($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and($failure->getMessage())->toContain($host)->toContain('brackets hold only an IPv6 address');
    $dns->assertNothingAsked();
})->with(static function (): array {
    $hosts = [
        'an IPvFuture literal' => '[v1.internal.example]',
        'a name' => '[example.com]',
        'an IPv4 address' => '[127.0.0.1]',
        'an opening bracket alone' => '[::1',
        'a closing bracket alone' => '::1]',
        'brackets twice' => '[[::1]]',
        'nothing' => '[]',
        'a bracket inside a name' => 'a[b].example',
    ];
    $cases = [];

    foreach ($hosts as $name => $host) {
        $cases[$name] = [$host, 'http'];
        $cases[$name . ' over https'] = [$host, 'https'];
    }

    return $cases;
});

it('refuses a host holding a control byte or a space as Resolve, quoting it escaped, before the resolver and before any address parser sees it', function (string $host, string $scheme, string $quoted): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed(new ForgedUri(new Uri("{$scheme}://127.0.0.1:80/"), $host), $dns)));

    expect($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and($failure->getMessage())->toContain($quoted)->toContain('control character or a space')
        ->and(strpbrk($failure->getMessage(), "\0\t\x7f"))->toBeFalse();
    $dns->assertNothingAsked();
})->with([
    'a NUL in a name' => ["a\0b.example", 'http', 'a\x00b.example'],
    'a NUL in a name over https' => ["a\0b.example", 'https', 'a\x00b.example'],
    'a NUL in an IPv6 address over https' => ["[::1\0]", 'https', '[::1\x00]'],
    'a tab' => ["a\tb.example", 'https', 'a\x09b.example'],
    'a space' => ['a b.example', 'https', 'a b.example'],
    'DEL' => ["a\x7fb.example", 'http', 'a\x7fb.example'],
]);

it('refuses a host whose last label is a number, before the resolver, as Resolve', function (string $host, ?string $full, string $scheme = 'http'): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed("{$scheme}://{$host}:80/", $dns)));

    expect([$failure->failure, str_contains($failure->getMessage(), $host)])->toBe([NetworkFailure::Resolve, true])
        ->and($full === null ? str_contains($failure->getMessage(), 'four decimal numbers') : str_contains($failure->getMessage(), "in full, as {$full}"))->toBeTrue();
    $dns->assertNothingAsked();
})->with([
    ['127.1', '127.0.0.1'],
    ['0x7f.0.0.1', '127.0.0.1'],
    ['2130706433', '127.0.0.1'],
    ['127.0.0.1.', '127.0.0.1'],
    ['0x7f', '0.0.0.127'],
    ['example.0x10', null],
    ['0177.0.0.1', '127.0.0.1'],
    ['1.2.3.4.5', null],
    ['256.1', null],
    ['1.16777216', null],
    ['08.1', null],
    ['0x.0xff', '0.0.0.255'],
    'over https' => ['127.1', '127.0.0.1', 'https'],
    'over https, not an address at all' => ['example.0x10', null, 'https'],
]);

it('hands a host whose last label is not a number to the resolver', function (string $host): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed("http://{$host}:80/", $dns)));

    expect($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and($dns->resolved())->toBe([$host]);
})->with(['localhost.', 'v1.example', 'example.123abc']);

it('refuses a host outside ASCII as Resolve with the advice the suite\'s Uri gives', function (string $host, string $scheme): void {
    $dns = new FakeResolver();
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed(new ForgedUri(new Uri("{$scheme}://127.0.0.1:80/"), $host), $dns)));

    expect($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and($failure->getMessage())->toContain('idn_to_ascii()');
    $dns->assertNothingAsked();
})->with([
    'a byte above 0x7f' => ["b\u{fc}cher.example", 'http'],
    'an escape of one' => ['b%C3%BCcher.example', 'http'],
    'a byte above 0x7f over https' => ["b\u{fc}cher.example", 'https'],
    'an escape of one over https' => ['b%C3%BCcher.example', 'https'],
]);

it('fails a port outside 1 to 65535 as Connect, naming the port and the range, before the resolver and without connecting', function (UriInterface $uri, int $port): void {
    $dns = new FakeResolver();
    $dns->returns('ok.test', ['127.0.0.1']);
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed($uri, $dns)));

    expect($failure->failure)->toBe(NetworkFailure::Connect)
        ->and($failure->getMessage())->toContain("port {$port}")->toContain('between 1 and 65535')->toContain('ok.test');
    $dns->assertNothingAsked();
})->with(static fn(): array => [
    'port 0, which the suite\'s Uri takes' => [new Uri('http://ok.test:0/'), 0],
    'port 65536' => [new ForgedUri(new Uri('http://ok.test/'), 'ok.test', 65_536), 65_536],
    'port -1' => [new ForgedUri(new Uri('https://ok.test/'), 'ok.test', -1), -1],
]);

it('fails a name over https that no certificate can be checked against as Resolve, never as InvalidOption', function (): void {
    $dns = new FakeResolver();
    $failure = Tasks::run(static fn(): Connection|Failure => dialed('https://a~b.example/', $dns));

    expect($failure)->toBeInstanceOf(Failure::class)
        ->and($failure instanceof Failure ? $failure->failure : null)->toBe(NetworkFailure::Resolve);
    $dns->assertNothingAsked();
});

it('fails as Resolve with the name and the resolver\'s reason when the resolver throws', function (): void {
    $server = TestServer::start([[]]);
    $thrown = null;

    try {
        new FakeResolver()->resolve('gone.test');
    } catch (NameNotFound $caught) {
        $thrown = $caught;
    }

    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed('http://gone.test:' . $server->port() . '/', new FakeResolver())));

    expect($thrown)->toBeInstanceOf(NameNotFound::class)
        ->and($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and($failure->getMessage())->toContain('gone.test')->toContain((string) $thrown?->getMessage())
        ->and($server->accepted())->toBe(0);
});

it('fails a lookup slower than a connectTimeout of 0.1 s within it, the resolver taking 5 s', function (): void {
    $dns = new SlowResolver(5);
    $started = hrtime(true);
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed('http://slow.test:80/', $dns, connectTimeout: 0.1)));
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect([$failure->failure, $elapsed >= 0.1, $elapsed < 1.0, $dns->calls])->toBe([NetworkFailure::Resolve, true, true, 1])
        ->and($failure->getMessage())->toContain('slow.test')->toContain('0.1 seconds')->toContain('Raise connectTimeout');
});

it("names the request's timeout, not connectTimeout, when the request's 0.1 s deadline ends the lookup before a connectTimeout of 5 s", function (): void {
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed('http://slow.test:80/', new SlowResolver(5), connectTimeout: 5, deadline: Deadline::in(0.1))));

    expect($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and($failure->getMessage())->toContain("the request's timeout ran out, with ")->toContain(" seconds of it left for this step. Raise the request's timeout")->not->toContain('connectTimeout');
});

it("lets the TimedOut of the caller's own 0.05 s scope through when it passes during the lookup, with connectTimeout 5", function (): void {
    $thrown = null;

    try {
        Tasks::run(static fn(): mixed => Scope::open(static fn(): Connection|Failure => dialed('http://slow.test:80/', new SlowResolver(5), connectTimeout: 5), timeout: 0.05));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(TimedOut::class)
        ->and($thrown instanceof TimedOut ? $thrown->seconds : null)->toBe(0.05);
});

it('dials the IP addresses of a resolver answer and drops the rest, and fails as Resolve when none is left', function (array $answer, ?string $dialed): void {
    $server = TestServer::start([[]]);
    $outcome = Tasks::run(static fn(): Connection|Failure => dialed('http://db.test:' . $server->port() . '/', new SlowResolver(0, $answer)));

    if ($outcome instanceof Connection) {
        $outcome->close();
    }

    expect($outcome instanceof Connection ? $outcome->remote : [$outcome->failure, str_contains($outcome->getMessage(), 'db.test'), $server->accepted()])
        ->toBe($dialed === null ? [NetworkFailure::Resolve, true, 0] : $dialed . ':' . $server->port());
})->with([
    'a name before the address' => [['db.internal', '127.0.0.1'], '127.0.0.1'],
    'a name alone' => [['db.internal'], null],
    'nothing' => [[], null],
    'an address with a zone no system takes' => [['fe80::1%en 0'], null],
    'an IPv4 address with a leading zero, which only some systems take' => [['0177.0.0.1'], null],
    'an IPv6 address ending in an IPv4 address with a leading zero' => [['::ffff:0177.0.0.1'], null],
    'names and malformed addresses before the address' => [['db.internal', '::ffff:0177.0.0.1', 'fe80::1%en 0', '127.0.0.1'], '127.0.0.1'],
]);

it('fails at once without connecting or asking the resolver when its deadline has already passed', function (): void {
    $server = TestServer::start([[]]);
    $dns = new FakeResolver();
    $dns->returns('ok.test', ['127.0.0.1']);
    [$byAddress, $byName] = Tasks::run(static fn(): array => [
        refused(dialed('http://127.0.0.1:' . $server->port() . '/', $dns, deadline: Deadline::in(0.0))),
        refused(dialed('http://ok.test:' . $server->port() . '/', $dns, deadline: Deadline::in(0.0))),
    ]);

    expect([$byAddress->failure, $byName->failure, $server->accepted()])->toBe([NetworkFailure::Connect, NetworkFailure::Resolve, 0]);
    $dns->assertNothingAsked();
});

it('tries the next address at once when the first refuses, inside the 250 ms stagger', function (): void {
    $server = TestServer::start([[]]);
    $dns = new FakeResolver();
    $dns->returns('two.test', ['::1', '127.0.0.1']);
    $started = hrtime(true);
    $connection = Tasks::run(static fn(): Connection|Failure => dialed('http://two.test:' . $server->port() . '/', $dns));
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect($connection)->toBeInstanceOf(Connection::class);
    $connection->close();

    expect([$connection->remote, $elapsed < 0.25])->toBe(['127.0.0.1:' . $server->port(), true]);
});

it('fails as Connect listing every address and its answer when each refuses', function (): void {
    $port = TestServer::closedPort();
    $dns = new FakeResolver();
    $dns->returns('two.test', ['::1', '127.0.0.1']);
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed("http://two.test:{$port}/", $dns)));

    expect($failure->failure)->toBe(NetworkFailure::Connect)
        ->and($failure->getMessage())->toContain('::1: ')->toContain('127.0.0.1: ')->toContain((string) $port)->toContain('two.test');
});

it('fails as Connect after a connectTimeout of 0.05 s naming the address with no answer yet', function (Closure $run): void {
    $failure = refused($run(static fn(): Connection|Failure => dialed('http://192.0.2.1:80/', new FakeResolver(), connectTimeout: 0.05)));

    expect([$failure->failure, str_contains($failure->getMessage(), '192.0.2.1'), str_contains($failure->getMessage(), 'no answer yet'), str_contains($failure->getMessage(), '0.05')])->toBe([NetworkFailure::Connect, true, true, true])
        ->and($failure->getMessage())->toContain('Raise connectTimeout, or check that the address is reachable and that no firewall drops the connection');
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it("names the request's timeout, not connectTimeout, when the request's 0.05 s deadline ends the connect before a connectTimeout of 5 s", function (Closure $run): void {
    $failure = refused($run(static fn(): Connection|Failure => dialed('http://192.0.2.1:80/', new FakeResolver(), connectTimeout: 5, deadline: Deadline::in(0.05))));

    expect($failure->failure)->toBe(NetworkFailure::Connect)
        ->and($failure->getMessage())->toContain("the request's timeout ran out, with ")->toContain(" seconds of it left for this step. Raise the request's timeout")->toContain('192.0.2.1: no answer yet')->not->toContain('connectTimeout');
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('says why when the socket it opened is numbered beyond what stream_select() can watch', function (): void {
    $server = TestServer::start([[]]);
    $outcome = Descriptors::high(static fn(): Connection|Failure => Tasks::run(static fn(): Connection|Failure => dialed('http://127.0.0.1:' . $server->port() . '/', new FakeResolver())));
    $failure = refused($outcome);

    expect($failure->failure)->toBe(NetworkFailure::Connect)
        ->and($failure->getMessage())->toStartWith('the socket has descriptor 1024 or higher');
})->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it("fails as Tls with OpenSSL's reason when the certificate is for another name", function (): void {
    $server = TestServer::start([[]], tls: true);
    $dns = new FakeResolver();
    $dns->returns('other.test', ['127.0.0.1']);
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed('https://other.test:' . $server->port() . '/', $dns, new Tls(caFile: Certificates::authority()['caFile']))));

    expect([$failure->failure, str_contains($failure->getMessage(), 'other.test')])->toBe([NetworkFailure::Tls, true])
        ->and($failure->getPrevious()?->getMessage())->toContain('other.test')
        ->and($failure->getMessage())->toContain('pass caFile or caPath to Tls');
});

it('names Tls legacy when a TLS 1.2 server offering only ECDHE-ECDSA-AES128-SHA refuses the strict handshake, and connects with it', function (): void {
    [$served, $strict, $legacy] = Tasks::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $ssl = ['local_cert' => AsyncCertificates::issue(['localhost'])->both, 'ciphers' => 'ECDHE-ECDSA-AES128-SHA'];

        if (!AsyncTls::serves($scope, $ssl, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER)) {
            return [false, null, null];
        }

        $dial = static function (Tls $tls) use ($scope, $ssl): Connection|Failure {
            [$listener, $port] = AsyncTls::listen();
            $serving = $scope->spawn(static function () use ($listener, $ssl): void {
                $stream = AsyncTls::accept($listener);

                if ($stream !== false) {
                    AsyncTls::serve($stream, $ssl, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
                    Task::sleep(0.05);
                    fclose($stream);
                }
            });
            $outcome = dialed("https://127.0.0.1:{$port}/", new FakeResolver(), $tls);
            $serving->await();

            return $outcome;
        };

        return [true, $dial(Tls::insecure()), $dial(Tls::insecure(legacy: true))];
    }));

    if (!$served) {
        $this->markTestSkipped(sprintf('%s cannot serve ECDHE-ECDSA-AES128-SHA even to a client that offers it', OPENSSL_VERSION_TEXT));
    }

    expect($strict)->toBeInstanceOf(Failure::class)
        ->and($legacy)->toBeInstanceOf(Connection::class);
    $legacy->close();

    expect($strict->failure)->toBe(NetworkFailure::Tls)
        ->and($strict->getMessage())->toContain('new Tls(legacy: true)')
        ->and($legacy->tls?->cipher)->toBe('ECDHE-ECDSA-AES128-SHA');
});

it('fails as Tls when the handshake does not finish within a connectTimeout of 0.2 s', function (): void {
    $server = TestServer::start([[Reply::noHandshake()]], tls: true);
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed('https://127.0.0.1:' . $server->port() . '/', new FakeResolver(), Tls::insecure(), 0.2)));

    expect([$failure->failure, str_contains($failure->getMessage(), '0.2')])->toBe([NetworkFailure::Tls, true])
        ->and($failure->getMessage())->toContain('Raise connectTimeout, or check that the server speaks TLS on port ' . $server->port());
});

it('negotiates the protocols it is given and reports the one the server chose', function (): void {
    $server = TestServer::start([[]], tls: true, alpn: ['h2']);
    $connection = Tasks::run(static fn(): Connection|Failure => dialed('https://127.0.0.1:' . $server->port() . '/', new FakeResolver(), Tls::insecure(), alpn: ['h2', 'http/1.1']));

    expect($connection)->toBeInstanceOf(Connection::class);
    $connection->close();

    expect($connection->tls?->alpn)->toBe('h2');
});

function cancelledWhileDialing(Closure $run, string $uri): ?Throwable
{
    return $run(static fn(): ?Throwable => Scope::open(static function (Scope $scope) use ($uri): ?Throwable {
        $dialing = $scope->spawn(static fn(): Connection|Failure => dialed($uri, new FakeResolver(), Tls::insecure()));
        Task::sleep(0.05);
        $dialing->cancel();

        try {
            $dialing->await();
        } catch (Throwable $caught) {
            return $caught;
        }

        return null;
    }));
}

it('closes the socket it opened when its task is cancelled during the handshake', function (): void {
    $server = TestServer::start([[Reply::noHandshake()]], tls: true);
    $before = count(get_resources('stream'));
    $thrown = cancelledWhileDialing(static fn(Closure $main): mixed => Tasks::run($main), 'https://127.0.0.1:' . $server->port() . '/');

    expect([$thrown instanceof Cancelled, count(get_resources('stream'))])->toBe([true, $before]);
});

it('lets Cancelled through and leaves no stream behind when its task is cancelled while its only address has not answered', function (Closure $run): void {
    $before = count(get_resources('stream'));
    $thrown = cancelledWhileDialing($run, 'http://192.0.2.1:80/');

    expect([$thrown instanceof Cancelled, count(get_resources('stream'))])->toBe([true, $before]);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('treats as an address exactly what Tcp::connect() takes as one, so it never hands async an address it refuses', function (string $candidate, bool $address): void {
    $port = TestServer::closedPort();
    [$dial, $async] = Tasks::run(static function () use ($candidate, $port): array {
        $outcome = dialed("http://candidate.test:{$port}/", new SlowResolver(0, [$candidate]), connectTimeout: 1);

        if ($outcome instanceof Connection) {
            $outcome->close();
        }

        try {
            Tcp::connect($candidate, $port, timeout: 1)->close();
            $async = true;
        } catch (InvalidOption) {
            $async = false;
        } catch (ConnectFailed|TimedOut) {
            $async = true;
        }

        return [!($outcome instanceof Failure && str_contains($outcome->getMessage(), 'resolved to no IP address')), $async];
    });

    expect([$dial, $async])->toBe([$address, $address]);
})->with(static function (): array {
    $zone = PHP_OS_FAMILY === 'Darwin' ? 'lo0' : 'lo';

    return [
        'IPv4' => ['127.0.0.1', true],
        'IPv4 in brackets' => ['[127.0.0.1]', false],
        'IPv6' => ['::1', true],
        'IPv6 in brackets' => ['[::1]', false],
        'IPv6 expanded' => ['0:0:0:0:0:0:0:1', true],
        'IPv6 in upper case' => ['::FFFF:7F00:1', true],
        'IPv4-mapped IPv6' => ['::ffff:127.0.0.1', true],
        'IPv4-mapped IPv6 with a leading zero' => ['::ffff:0177.0.0.1', false],
        'IPv6 with a zone' => ["fe80::1%{$zone}", true],
        'IPv6 with a zone of 32 characters' => ['fe80::1%' . str_repeat('a', 32), true],
        'IPv6 with a zone of 33 characters' => ['fe80::1%' . str_repeat('a', 33), false],
        'IPv6 with an empty zone' => ['fe80::1%', false],
        'IPv6 with a space in its zone' => ['fe80::1%en 0', false],
        'IPv6 in brackets with a zone' => ["[fe80::1%{$zone}]", false],
        'an IPvFuture literal' => ['[v1.internal.example]', false],
        'a name in brackets' => ['[localhost]', false],
        'IPv6 with a NUL' => ["::1\0", false],
        'IPv4 with a zone' => ["127.0.0.1%{$zone}", false],
        'IPv4 with a leading zero' => ['0177.0.0.1', false],
        'IPv4 written short' => ['127.1', false],
        'a name' => ['localhost', false],
        'empty' => ['', false],
    ];
});

it('builds no TlsClient and gives no certificate host for a host the dial refuses, failing as Resolve with the dial\'s reason and never with a PHP error', function (string $host, string $reason): void {
    $outcomes = [];

    foreach ([static fn(): mixed => TlsClients::of(new Tls(), $host, []), static fn(): mixed => TlsClients::certificateHost($host)] as $call) {
        try {
            $call();
            $outcomes[] = 'accepted';
        } catch (Failure $failure) {
            $outcomes[] = [$failure->failure, str_contains($failure->getMessage(), $reason)];
        }
    }

    expect($outcomes)->toBe([[NetworkFailure::Resolve, true], [NetworkFailure::Resolve, true]]);
})->with([
    'a NUL' => ["a\0b.example", 'control character'],
    'a NUL in an IPv6 address' => ["::1\0", 'control character'],
    'an IPvFuture literal' => ['[v1.internal.example]', 'brackets hold only an IPv6 address'],
    'brackets around an IPv4 address' => ['[127.0.0.1]', 'brackets hold only an IPv6 address'],
    'an opening bracket alone' => ['[::1', 'brackets hold only an IPv6 address'],
]);

it('reads a bracketed IPv6 host for TLS as the dial does: no server name, and the address without brackets or zone for the certificate', function (): void {
    expect(TlsClients::of(new Tls(), '[::1]', [])->name)->toBeNull()
        ->and(TlsClients::certificateHost('[::1]'))->toBe('::1')
        ->and(TlsClients::certificateHost('fe80::1%en0'))->toBe('fe80::1')
        ->and(TlsClients::certificateHost('[fe80::1%25en0]'))->toBe('fe80::1')
        ->and(TlsClients::of(new Tls(), 'example.com', [])->name)->toBe('example.com');
});

it('quotes at most eight of the entries a resolver answered with no address, each escaped and cut short, and counts the rest', function (): void {
    $answer = ["evil\u{202E}txt.example\n" . str_repeat('a', 300), ...array_fill(0, 20_000, 'not-an-address')];
    $failure = refused(Tasks::run(static fn(): Connection|Failure => dialed('http://many.test:80/', new SlowResolver(0, $answer))));

    expect($failure->failure)->toBe(NetworkFailure::Resolve)
        ->and(strlen($failure->getMessage()))->toBeLessThan(2_048)
        ->and(preg_match('/[^\x20-\x7e]/', str_replace('…', '', $failure->getMessage())))->toBe(0)
        ->and($failure->getMessage())->toContain('evil\xe2\x80\xaetxt.example\x0a')->toContain('not-an-address and 19993 more');
});

it('names at most eight of the addresses it had no time left to try, and counts the rest', function (): void {
    $addresses = array_map(static fn(int $i): string => "192.0.2.{$i}", range(1, 20));
    $dial = Dial::to(new Uri('http://many.test:80/'), 5, Deadline::in(0));

    try {
        $dial->ensureTimeLeft($addresses);
        $failure = null;
    } catch (Failure $caught) {
        $failure = $caught;
    }

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toContain('192.0.2.1, 192.0.2.2')->toContain('192.0.2.8 and 12 more')->not->toContain('192.0.2.20');
});

it('lists at most eight of the addresses a failed connect tried, with what each answered, and counts the rest', function (Closure $run): void {
    $addresses = array_map(static fn(int $i): string => "192.0.2.{$i}", range(1, 20));
    $dns = new FakeResolver();
    $dns->returns('many.test', $addresses);
    $failure = refused($run(static fn(): Connection|Failure => dialed('http://many.test:80/', $dns, connectTimeout: 30, deadline: Deadline::in(30))));

    expect($failure->failure)->toBe(NetworkFailure::Connect)
        ->and($failure->getMessage())->toContain('192.0.2.1: refused by script; 192.0.2.2: refused by script')->toContain('and 12 more')->not->toContain('192.0.2.20');
})->with(Scripted::runners(array_fill_keys(array_map(static fn(int $i): string => "192.0.2.{$i}", range(1, 20)), Scripted::refuses('refused by script'))));
