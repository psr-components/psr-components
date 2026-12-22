<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Quic\HqApp;
use PsrComponents\Http\Client\Tests\Support\Quic\HqServer;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Tools\InteropRunner\Hq;
use PsrComponents\Tools\Tests\InteropRunner\ShortWriteStream;
use PsrComponents\Tools\Tests\InteropRunner\Workspace;

afterEach(function (): void {
    HqServer::stopAll();
    H3Server::stopAll();
    Workspace::removeAll();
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
        ->and($workspace->lines)->toBe(array_map(static fn(string $url): string => $url . ': downloaded', $urls));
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
        $workspace->serve($name, Pump::bytes(2_000 + $i, 8_000));
    }

    $server = HqServer::start($workspace->www, maxStreams: 100);
    Hq::$mostOpenFiles = 0;
    Hq::$mostActiveStreams = 0;
    $status = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', array_map(static fn(string $name): string => $server->url('/' . $name), $names))]);

    expect($status)->toBe(0)
        ->and($workspace->intact($names))->toBeTrue()
        ->and(Hq::$mostActiveStreams)->toBe(80)
        ->and(Hq::$mostOpenFiles)->toBeGreaterThan(0)->toBeLessThanOrEqual(5);
});

it('fails a file whose write comes up short and downloads the rest', function (): void {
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

it('downloads over HTTP/3 for the http3 case', function (): void {
    $workspace = Workspace::create();
    $first = Pump::bytes(21, 5_000);
    $second = Pump::bytes(22, 300_000);
    $server = H3Server::start([H3Reply::response(200, [], $first), H3Reply::response(200, [], $second)]);
    $urls = [$server->uri('/first'), $server->uri('/second')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(0)
        ->and($workspace->downloaded('first') === $first)->toBeTrue()
        ->and($workspace->downloaded('second') === $second)->toBeTrue()
        ->and($server->connections())->toBe(1)
        ->and(array_map(static fn(array $request): array => $request['fields'], $server->requests()))->toBe([
            [[':method', 'GET'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', '/first']],
            [[':method', 'GET'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', '/second']],
        ])
        ->and($workspace->lines)->toBe([$urls[0] . ': downloaded', $urls[1] . ': downloaded']);
});

it('fails an HTTP/3 download that is not answered with 200 or whose stream is reset', function (): void {
    $workspace = Workspace::create();
    $server = H3Server::start([H3Reply::response(404, [], 'not here'), H3Reply::reset(0x10c)]);
    $urls = [$server->uri('/missing'), $server->uri('/reset')];
    $status = $workspace->run(['TESTCASE' => 'http3', 'REQUESTS' => implode(' ', $urls)]);

    expect($status)->toBe(1)
        ->and($workspace->lines)->toHaveCount(2)
        ->and($workspace->lines[0])->toBe($urls[0] . ': failed: the server answered with status 404')
        ->and($workspace->lines[1])->toStartWith($urls[1] . ': failed: ')
        ->and($workspace->lines[1])->toContain('H3_REQUEST_CANCELLED');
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

    expect($statuses)->toBe([0, 0, 0])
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
    $status = $workspace->run(['TESTCASE' => 'multiconnect', 'REQUESTS' => implode(' ', [$unanswered, $server->url('/present')])], 1.0);
    $stalls = $workspace->run(['TESTCASE' => 'transfer', 'REQUESTS' => implode(' ', $stalled)], 1.0);
    fclose($silent);

    expect([$status, $stalls])->toBe([1, 1])
        ->and($workspace->intact(['present']))->toBeTrue()
        ->and($workspace->lines)->toHaveCount(4)
        ->and($workspace->lines[0])->toStartWith($unanswered . ': failed: the timeout passed')
        ->and($workspace->lines[1])->toBe($server->url('/present') . ': downloaded')
        ->and($workspace->lines[2])->toStartWith($stalled[0] . ': failed: the timeout passed')
        ->and($workspace->lines[3])->toStartWith($stalled[1] . ': failed: the timeout passed');
});
