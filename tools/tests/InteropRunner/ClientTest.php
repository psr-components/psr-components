<?php

declare(strict_types=1);

use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Quic\CountingUdp;
use PsrComponents\Http\Client\Tests\Support\Quic\HqApp;
use PsrComponents\Http\Client\Tests\Support\Quic\HqServer;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Ext\Quic\Connection;
use PsrComponents\Http\Ext\Quic\Exception;
use PsrComponents\Tools\InteropRunner\Client;
use PsrComponents\Tools\InteropRunner\Hq;
use PsrComponents\Tools\Tests\InteropRunner\ShortWriteStream;
use PsrComponents\Tools\Tests\InteropRunner\TrackedStream;
use PsrComponents\Tools\Tests\InteropRunner\Workspace;

afterEach(function (): void {
    HqServer::stopAll();
    H3Server::stopAll();
    Workspace::removeAll();

    if (!extension_loaded('psr_http')) {
        Connection::$connecting = null;
    }
});

it('downloads every requested file over hq-interop on one connection, concurrently, byte for byte', function (): void {
    $workspace = Workspace::create();
    $names = ['small' => 1_024, 'medium' => 1 << 20, 'large' => 5 << 20];

    foreach (array_keys($names) as $seed => $name) {
        $workspace->serve($name, Pump::bytes($seed, $names[$name]));
    }

    $server = HqServer::start($workspace->www);
    $urls = array_map($server->url(...), array_map(static fn(string $name): string => '/' . $name, array_keys($names)));
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(0)
        ->and($workspace->intact(array_keys($names)))->toBeTrue()
        ->and($server->connections())->toBe(1)
        ->and($server->mostInFlight())->toBe(3)
        ->and($workspace->lines)->toHaveCount(3)
        ->and(array_map($workspace->outcome(...), $urls))->toBe(['downloaded', 'downloaded', 'downloaded']);
});

it('downloads 2,000 small files when the server allows 100 streams at a time', function (): void {
    $workspace = Workspace::create();
    $names = array_map(static fn(int $i): string => 'file-' . $i, range(0, 1_999));

    foreach ($names as $i => $name) {
        $workspace->serve($name, Pump::bytes(1_000 + $i, 16 + $i % 64));
    }

    $server = HqServer::start($workspace->www, maxStreams: 100);
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', array_map(static fn(string $name): string => $server->url('/' . $name), $names))]);

    expect($status)->toBe(0)
        ->and($workspace->intact($names))->toBeTrue()
        ->and($server->connections())->toBe(1)
        ->and($server->paths())->toHaveCount(2_000)
        ->and($server->mostInFlight())->toBeLessThanOrEqual(100);
});

it('holds open only the files of streams with data in flight', function (): void {
    $workspace = Workspace::create();
    $names = array_map(static fn(int $i): string => 'small-' . $i, range(0, 79));

    foreach ($names as $i => $name) {
        $workspace->serve($name, Pump::bytes(2_000 + $i, 300 + $i));
    }

    $server = HqServer::start($workspace->www, maxStreams: 100);
    Hq::$mostOpenFiles = 0;
    Hq::$mostActiveStreams = 0;
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', array_map(static fn(string $name): string => $server->url('/' . $name), $names))]);

    expect($status)->toBe(0)
        ->and($workspace->intact($names))->toBeTrue()
        ->and(Hq::$mostActiveStreams)->toBe(80)
        ->and(Hq::$mostOpenFiles)->toBe(1);
});

it('fails every file whose write comes up short', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('whole', Pump::bytes(81, 2_000));
    $workspace->serve('short', Pump::bytes(82, 2_000));
    $server = HqServer::start($workspace->www);
    $urls = [$server->url('/whole'), $server->url('/short')];
    stream_wrapper_register('shortwrite', ShortWriteStream::class);
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $urls), 'DOWNLOADS' => 'shortwrite://' . $workspace->downloads]);
    stream_wrapper_unregister('shortwrite');

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(2)
        ->and($workspace->lines[0])->toStartWith($urls[0] . ': failed: wrote ')
        ->and($workspace->lines[1])->toStartWith($urls[1] . ': failed: wrote ');
});

it('opens one connection per file for multiconnect', function (): void {
    $workspace = Workspace::create();
    $names = ['one', 'two', 'three'];

    foreach ($names as $seed => $name) {
        $workspace->serve($name, Pump::bytes($seed, 2_000));
    }

    $server = HqServer::start($workspace->www);
    $status = $workspace->run(['TESTCASE' => 'multiconnect', 'REQUESTS' => implode(' ', array_map(static fn(string $name): string => $server->url('/' . $name), $names))]);

    expect($status)->toBe(0)
        ->and($workspace->intact($names))->toBeTrue()
        ->and($server->connections())->toBe(3)
        ->and($server->mostInFlight())->toBe(1);
});

it('downloads over HTTP/3 for the http3 case, serving each file by its path', function (): void {
    $workspace = Workspace::create();
    $first = Pump::bytes(21, 5_000);
    $second = Pump::bytes(22, 300_000);
    $workspace->serve('first', $first);
    $workspace->serve('second', $second);
    $server = H3Server::start([], documents: $workspace->www);
    $urls = [$server->uri('/second'), $server->uri('/first')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)]);
    $paths = array_map(static fn(array $request): string => implode('', array_column(array_filter($request['fields'], static fn(array $field): bool => $field[0] === ':path'), 1)), $server->requests());
    sort($paths);

    expect($status)->toBe(0)
        ->and($workspace->downloaded('first') === $first)->toBeTrue()
        ->and($workspace->downloaded('second') === $second)->toBeTrue()
        ->and($server->connections())->toBe(1)
        ->and($paths)->toBe(['/first', '/second'])
        ->and(array_map(static fn(array $request): array => \array_slice($request['fields'], 0, 3), $server->requests()))->each->toBe([[':method', 'GET'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()]])
        ->and($workspace->lines)->toHaveCount(2)
        ->and($workspace->outcome($urls[0]))->toBe('downloaded')
        ->and($workspace->outcome($urls[1]))->toBe('downloaded');
});

it('resolves the server\'s name through its resolver, connects to the address and keeps the name as the authority', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('named', Pump::bytes(23, 2_000));
    $server = H3Server::start([], documents: $workspace->www);
    $dns = new FakeResolver();
    $dns->returns('interop.test', ['127.0.0.1']);
    $url = 'https://interop.test:' . $server->port() . '/named';
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => $url], resolver: $dns);

    expect($status)->toBe(0)
        ->and($workspace->outcome($url))->toBe('downloaded')
        ->and($dns->resolved())->toBe(['interop.test'])
        ->and(array_map(static fn(array $request): array => \array_slice($request['fields'], 0, 3), $server->requests()))->toBe([[[':method', 'GET'], [':scheme', 'https'], [':authority', 'interop.test:' . $server->port()]]]);
});

it('fails every file of a server whose name its resolver refuses, and sends nothing to either loopback address', function (): void {
    $workspace = Workspace::create();
    $udp = CountingUdp::start();
    $dns = new FakeResolver();
    $url = 'https://localhost:' . $udp->port . '/refused';
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => $url], 1.0, $dns);

    expect([$status, $udp->received()])->toBe([1, 0])
        ->and($workspace->outcome($url))->toStartWith('failed: cannot resolve localhost');
});

it('fails an HTTP/3 download that is not answered with 200 or whose stream is reset', function (): void {
    $workspace = Workspace::create();
    $server = H3Server::start([H3Reply::response(404, [], 'not here'), H3Reply::reset(0x10c)]);
    $urls = [$server->uri('/missing'), $server->uri('/reset')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(2)
        ->and($workspace->outcome($urls[0]))->toBe('failed: the server answered with status 404')
        ->and($workspace->outcome($urls[1]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[1]))->toContain('H3_REQUEST_CANCELLED');
});

it('offers only ChaCha20 for chacha20 and updates keys early for keyupdate', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('small', Pump::bytes(31, 1_000));
    $workspace->serve('medium', Pump::bytes(32, 1 << 20));
    $chacha = HqServer::start($workspace->www, suite: CipherSuite::ChaCha20Poly1305Sha256);
    $server = HqServer::start($workspace->www);
    $statuses = [
        $workspace->run(['TESTCASE' => 'chacha20', 'REQUESTS' => $chacha->url('/small')]),
        $workspace->run(['TESTCASE' => 'keyupdate', 'REQUESTS' => $server->url('/medium')]),
        $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => $server->url('/medium')]),
    ];

    $updated = $server->await(static fn(array $entries): bool => array_any($entries, static fn(array $entry): bool => isset($entry['keyUpdates'])));

    expect($statuses)->toBe([0, 0, 0])
        ->and($updated)->toBeTrue()
        ->and($workspace->intact(['small', 'medium']))->toBeTrue()
        ->and($chacha->suites())->toBe([[0x1303]])
        ->and($server->suites()[1])->toContain(0x1301)
        ->and($server->keyUpdates()[0])->toBeGreaterThanOrEqual(1)
        ->and($server->keyUpdates()[1])->toBe(0);
});

it('appends the NSS key log to SSLKEYLOGFILE and keeps it when a download fails', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('present', Pump::bytes(41, 10_000));
    $keyLog = $workspace->root . '/keys.log';
    file_put_contents($keyLog, "# earlier\n");
    $server = HqServer::start($workspace->www);
    $urls = [$server->url('/missing'), $server->url('/present')];
    $status = $workspace->run(['TESTCASE' => 'handshake', 'REQUESTS' => implode(' ', $urls), 'SSLKEYLOGFILE' => $keyLog]);
    $lines = explode("\n", (string) file_get_contents($keyLog));

    expect($status)->toBe(1)
        ->and($workspace->intact(['present']))->toBeTrue()
        ->and($workspace->lines)->toBe([\sprintf('%s: failed: the server reset the stream with error code 0x%x', $urls[0], HqApp::NOT_FOUND), $urls[1] . ': downloaded'])
        ->and($lines[0])->toBe('# earlier')
        ->and(array_map(static fn(string $line): string => explode(' ', $line)[0], \array_slice($lines, 1, 4)))->toBe(['CLIENT_HANDSHAKE_TRAFFIC_SECRET', 'SERVER_HANDSHAKE_TRAFFIC_SECRET', 'CLIENT_TRAFFIC_SECRET_0', 'SERVER_TRAFFIC_SECRET_0'])
        ->and(\array_slice($lines, 1, 4))->each->toMatch('/^[A-Z_0-9]+ [0-9a-f]{64} [0-9a-f]{64}$/')
        ->and(\array_slice($lines, 5))->toBe(['']);
});

it('downloads over IPv6 from a host name that resolves only to ::1', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('six', Pump::bytes(51, 100_000));
    $server = HqServer::start($workspace->www, host: '[::1]');
    $url = $server->url('/six', HqServer::ipv6OnlyName() ?? '[::1]');
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => $url]);

    expect($status)->toBe(0)
        ->and($workspace->intact(['six']))->toBeTrue()
        ->and($workspace->lines)->toBe([$url . ': downloaded']);
});

it('returns 127 for unsupported test cases', function (string $testcase): void {
    $workspace = Workspace::create();
    $status = $workspace->run(['TESTCASE' => $testcase, 'REQUESTS' => 'https://127.0.0.1:4433/file']);

    expect($status)->toBe(127)
        ->and($workspace->lines)->toBe(['unsupported test case ' . $testcase])
        ->and(glob($workspace->downloads . '/*'))->toBe([]);
})->with(['resumption', 'zerortt', 'v2', 'ecn', 'connectionmigration', 'versionnegotiation', 'handshakeloss', 'nonsense']);

it('writes bodies to disk as they arrive', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('large', Pump::bytes(61, 5 << 20));
    $server = HqServer::start($workspace->www);
    $request = ['TESTCASE' => 'transfer', 'REQUESTS' => $server->url('/large')];
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $status = $workspace->run($request);
    $peak = memory_get_peak_usage() - $before;

    expect($status)->toBe(0)
        ->and($workspace->intact(['large']))->toBeTrue()
        ->and($peak)->toBeLessThan(2 << 20);
});

it('fails every file of a connection whose handshake or transfer times out, and still downloads the rest', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('present', Pump::bytes(71, 1_000));
    $silent = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
    $name = (string) stream_socket_get_name($silent, false);
    $server = HqServer::start($workspace->www, maxStreams: 1);
    $unanswered = 'https://' . $name . '/present';
    $stalled = [$server->url('/stall-one'), $server->url('/stall-two')];
    $status = $workspace->run(['TESTCASE' => 'multiconnect', 'REQUESTS' => implode(' ', [$unanswered, $server->url('/present')])], 3.0);
    $stalls = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $stalled)], 3.0);
    fclose($silent);

    expect([$status, $stalls])->toBe([1, 1])
        ->and($workspace->intact(['present']))->toBeTrue()
        ->and($workspace->lines)->toHaveCount(4)
        ->and($workspace->lines[0])->toStartWith($unanswered . ': failed: the timeout passed')
        ->and($workspace->lines[1])->toBe($server->url('/present') . ': downloaded')
        ->and($workspace->lines[2])->toStartWith($stalled[0] . ': failed: the timeout passed')
        ->and($workspace->lines[3])->toStartWith($stalled[1] . ': failed: the timeout passed');
});

it('fails only the files whose download target cannot be written, over hq-interop', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('good', Pump::bytes(91, 3_000));
    $workspace->serve('dir', Pump::bytes(92, 3 << 20));
    $workspace->serve('sub/nested', Pump::bytes(93, 3_000));
    mkdir($workspace->downloads . '/dir');
    $server = HqServer::start($workspace->www);
    $urls = [$server->url('/dir'), $server->url('/sub/nested'), $server->url('/good')];
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(1)
        ->and($workspace->intact(['good']))->toBeTrue()
        ->and($workspace->lines)->toHaveCount(3)
        ->and($workspace->outcome($urls[0]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[1]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[2]))->toBe('downloaded');
});

it('fails only the files whose download target cannot be written, over HTTP/3', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('good', Pump::bytes(94, 3_000));
    $workspace->serve('dir', Pump::bytes(95, 3_000));
    $workspace->serve('sub/nested', Pump::bytes(96, 3_000));
    mkdir($workspace->downloads . '/dir');
    $server = H3Server::start([], documents: $workspace->www);
    $urls = [$server->uri('/dir'), $server->uri('/sub/nested'), $server->uri('/good')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(1)
        ->and($workspace->intact(['good']))->toBeTrue()
        ->and($workspace->lines)->toHaveCount(3)
        ->and($workspace->outcome($urls[0]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[1]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[2]))->toBe('downloaded');
});

it('fails every file, and still exits 1, when the downloads directory does not exist', function (string $testcase): void {
    $workspace = Workspace::create();
    $workspace->serve('one', Pump::bytes(97, 2_000));
    $workspace->serve('two', Pump::bytes(98, 2_000));
    $server = $testcase === 'http3' ? H3Server::start([], documents: $workspace->www) : HqServer::start($workspace->www);
    $urls = $testcase === 'http3' ? [$server->uri('/one'), $server->uri('/two')] : [$server->url('/one'), $server->url('/two')];
    $status = $workspace->run(['TESTCASE' => $testcase, 'REQUESTS' => implode(' ', $urls), 'DOWNLOADS' => $workspace->downloads . '/absent/deeper']);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(2)
        ->and($workspace->outcome($urls[0]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[1]))->toStartWith('failed: ');
})->with(['hq-interop' => 'transfer', 'h3' => 'http3']);

it('exits 1 with one explanatory line for a malformed or host-less URL in REQUESTS', function (string $requests): void {
    $workspace = Workspace::create();
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => $requests]);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(1)
        ->and($workspace->lines[0])->toStartWith('invalid URL in REQUESTS: ')
        ->and(glob($workspace->downloads . '/*'))->toBe([]);
})->with(['unterminated host' => 'https://[::1/file', 'bad port' => 'https://127.0.0.1:abc/file', 'no host' => '/file', 'among good ones' => 'https://127.0.0.1:4433/a not-a-url']);

it('exits 1 with one explanatory line when SSLKEYLOGFILE cannot be opened', function (string $path): void {
    $workspace = Workspace::create();
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => 'https://127.0.0.1:4433/file', 'SSLKEYLOGFILE' => str_replace('{root}', $workspace->root, $path)]);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(1)
        ->and($workspace->lines[0])->toStartWith('cannot open SSLKEYLOGFILE ')
        ->and($workspace->lines[0])->toContain($path === '{root}' ? $workspace->root : 'missing');
})->with(['missing directory' => '{root}/missing/keys.log', 'a directory' => '{root}']);

it('logs each file as soon as it settles rather than when the connection finishes', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('slow', Pump::bytes(101, 3 << 20));
    $workspace->serve('quick', Pump::bytes(102, 2_000));
    $server = HqServer::start($workspace->www);
    $urls = [$server->url('/slow'), $server->url('/quick')];
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(0)
        ->and($workspace->lines)->toBe([$urls[1] . ': downloaded', $urls[0] . ': downloaded']);
});

it('logs each HTTP/3 file as soon as it settles rather than when the connection finishes', function (): void {
    $workspace = Workspace::create();
    $slow = Pump::bytes(103, 3 << 20);
    $quick = Pump::bytes(104, 2_000);
    $server = H3Server::start([H3Reply::response(200, [], $slow)->delayed(500_000), H3Reply::response(200, [], $quick)]);
    $urls = [$server->uri('/slow'), $server->uri('/quick')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(0)
        ->and($workspace->downloaded('slow') === $slow)->toBeTrue()
        ->and($workspace->downloaded('quick') === $quick)->toBeTrue()
        ->and($workspace->lines)->toBe([$urls[1] . ': downloaded', $urls[0] . ': downloaded']);
});

it('serves an HTTP/3 path that stalls without answering, and fails only that file at the timeout', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('quick', Pump::bytes(105, 2_000));
    $server = H3Server::start([], documents: $workspace->www);
    $urls = [$server->uri('/stall'), $server->uri('/quick')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)], 2.0);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(2)
        ->and($workspace->lines[0])->toBe($urls[1] . ': downloaded')
        ->and($workspace->lines[1])->toStartWith($urls[0] . ': failed: ');
});

it('splits REQUESTS on any whitespace and downloads a repeated URL once, with one outcome line', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('a', Pump::bytes(111, 3_000));
    $workspace->serve('b', Pump::bytes(112, 3_000));
    $workspace->serve('c', Pump::bytes(113, 3_000));
    $server = HqServer::start($workspace->www);
    $urls = [$server->url('/a'), $server->url('/b'), $server->url('/c')];
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => "\n" . $urls[0] . "\t" . $urls[1] . '  ' . $urls[0] . "\r\n" . $urls[2] . ' ' . $urls[1] . "\n"]);

    expect($status)->toBe(0)
        ->and($workspace->intact(['a', 'b', 'c']))->toBeTrue()
        ->and($server->paths())->toBe(['/a', '/b', '/c'])
        ->and($workspace->lines)->toHaveCount(3)
        ->and(array_map($workspace->outcome(...), $urls))->toBe(['downloaded', 'downloaded', 'downloaded']);
});

it('writes HTTP/3 bodies to disk as they arrive', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('large', Pump::bytes(121, 16 << 20));
    $server = H3Server::start([], documents: $workspace->www);
    $request = ['TESTCASE' => 'http3', 'REQUESTS' => $server->uri('/large')];
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $status = $workspace->run($request);
    $peak = memory_get_peak_usage() - $before;

    expect($status)->toBe(0)
        ->and($workspace->intact(['large']))->toBeTrue()
        ->and($peak)->toBeLessThan(8 << 20);
});

it('writes HTTP/3 bodies in many pieces rather than one at the end', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('large', Pump::bytes(122, 2 << 20));
    $server = H3Server::start([], documents: $workspace->www);
    TrackedStream::reset();
    stream_wrapper_register(TrackedStream::SCHEME, TrackedStream::class);
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => $server->uri('/large'), 'DOWNLOADS' => TrackedStream::SCHEME . '://' . $workspace->downloads]);
    stream_wrapper_unregister(TrackedStream::SCHEME);

    expect($status)->toBe(0)
        ->and($workspace->intact(['large']))->toBeTrue()
        ->and(TrackedStream::$writes)->toBeGreaterThan(8)
        ->and(TrackedStream::$closed)->toBe(TrackedStream::$opened);
});

it('has closed the download file of an HTTP/3 download that failed by the time it reports the failure', function (): void {
    $workspace = Workspace::create();
    $server = H3Server::start([H3Reply::response(404, [], 'not here')]);
    $open = [];
    $workspace->observe = static function () use (&$open): void {
        $open[] = TrackedStream::$opened - TrackedStream::$closed;
    };
    TrackedStream::reset();
    stream_wrapper_register(TrackedStream::SCHEME, TrackedStream::class);
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => $server->uri('/missing'), 'DOWNLOADS' => TrackedStream::SCHEME . '://' . $workspace->downloads]);
    stream_wrapper_unregister(TrackedStream::SCHEME);

    expect($status)->toBe(1)
        ->and(TrackedStream::$opened)->toBe(1)
        ->and($open)->toBe([0]);
});

it('counts a reset stream as no longer in flight', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('present', Pump::bytes(131, 1_000));
    $server = HqServer::start($workspace->www, maxStreams: 1);
    $urls = [$server->url('/missing-one'), $server->url('/missing-two'), $server->url('/missing-three'), $server->url('/present')];
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(1)
        ->and($workspace->intact(['present']))->toBeTrue()
        ->and($server->mostInFlight())->toBe(1);
});

it('stops the stream of a file it cannot write, so the server stops sending and the other files complete', function (): void {
    $workspace = Workspace::create();
    $workspace->serve('dir', Pump::bytes(141, 8 << 20));
    $workspace->serve('good', Pump::bytes(142, 3 << 20));
    mkdir($workspace->downloads . '/dir');
    $server = HqServer::start($workspace->www);
    $urls = [$server->url('/dir'), $server->url('/good')];
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $urls)]);
    $stopped = $server->await(static fn(array $entries): bool => array_any($entries, static fn(array $entry): bool => isset($entry['stopSending'])));

    expect($status)->toBe(1)
        ->and($stopped)->toBeTrue()
        ->and($server->stopped())->toBe([0])
        ->and($workspace->intact(['good']))->toBeTrue()
        ->and($workspace->outcome($urls[0]))->toStartWith('failed: ')
        ->and($workspace->outcome($urls[1]))->toBe('downloaded');
});

it('does not open SSLKEYLOGFILE when REQUESTS is invalid', function (): void {
    $workspace = Workspace::create();
    $keyLog = $workspace->root . '/keys.log';
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => 'not-a-url', 'SSLKEYLOGFILE' => $keyLog]);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(1)
        ->and($workspace->lines[0])->toStartWith('invalid URL in REQUESTS: ')
        ->and(file_exists($keyLog))->toBeFalse();
});

it('runs only http3 on the extension', function (): void {
    $log = [];
    $client = new Client(static function (string $line) use (&$log): void {
        $log[] = $line;
    }, extension: Engine::API_VERSION);

    expect($client->run(['TESTCASE' => 'handshake', 'REQUESTS' => 'https://server:443/a']))->toBe(Client::UNSUPPORTED)
        ->and($log)->toBe(['the extension image runs only the http3 case']);
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');

it('downloads over the extension\'s connection for http3', function (): void {
    $workspace = Workspace::create();
    $keyLog = $workspace->root . '/keys.log';
    $seen = [];
    Connection::$connecting = static function (mixed ...$arguments) use (&$seen): never {
        $seen = $arguments;

        throw new Exception(Exception::REFUSED);
    };
    $log = [];
    $dns = new FakeResolver();
    $dns->returns('server', ['192.0.2.1']);
    $client = new Client(static function (string $line) use (&$log): void {
        $log[] = $line;
    }, extension: Engine::API_VERSION, resolver: $dns);
    $status = $client->run(['TESTCASE' => 'http3', 'REQUESTS' => 'https://server:443/a', 'DOWNLOADS' => $workspace->downloads, 'SSLKEYLOGFILE' => $keyLog]);

    expect($status)->toBe(Client::FAILED)
        ->and($log)->toBe(['https://server:443/a: failed: ' . Failures::refused(443, '192.0.2.1')->getMessage()])
        ->and($log[0])->toContain('nothing answered on UDP port 443')
        ->and($seen)->toHaveCount(5)
        ->and(\array_slice($seen, 0, 4))->toBe(['192.0.2.1', 443, 'server', ['h3']])
        ->and(file_exists($keyLog))->toBeFalse();
})->skip(extension_loaded('psr_http'), 'the fake stands in only when the extension is not loaded');
