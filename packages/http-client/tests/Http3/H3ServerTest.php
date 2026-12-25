<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\H3App;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\TestServer as Http1Server;

afterEach(fn() => H3Server::stopAll());

it('answers a hand-built GET with a response the frame reader and QPACK decoder read back', function (): void {
    $server = H3Server::start([H3Reply::response(200, ['x' => 'y'], 'hi')]);
    $get = H3::get($server);
    $bytes = new Loop()->run(static function () use ($server, $get): string {
        $quic = H3::connect($server);

        return H3::receive($quic, H3::send($quic, $get));
    });

    expect(H3::decode($bytes))->toBe([[[':status', '200'], ['x', 'y']], 'hi'])
        ->and($server->requests())->toBe([['stream' => 0, 'fields' => $get, 'body' => '', 'ended' => true]]);
});

it('records the fields and body of a request and echoes the body', function (): void {
    $server = H3Server::start([H3Reply::echo()]);
    $post = [[':method', 'POST'], [':scheme', 'https'], [':authority', '127.0.0.1'], [':path', '/upload'], ['content-type', 'text/plain']];
    $bytes = new Loop()->run(static function () use ($server, $post): string {
        $quic = H3::connect($server);

        return H3::receive($quic, H3::send($quic, $post, 'payload'));
    });

    expect(H3::decode($bytes))->toBe([[[':status', '200']], 'payload'])
        ->and($server->requests())->toBe([['stream' => 0, 'fields' => $post, 'body' => 'payload', 'ended' => true]]);
});

it('opens its control stream with SETTINGS and records the SETTINGS our control stream sent', function (): void {
    $server = H3Server::start([]);
    [$incoming, $control, $settings] = new Loop()->run(static function () use ($server): array {
        $quic = H3::connect($server);
        $ours = (int) $quic->openUnidirectional();
        $quic->write($ours, "\x00" . Frames::settings([0x06 => 65_536]));
        $incoming = [];
        $control = '';
        $settings = [];
        Driver::until($quic, static function () use ($quic, $server, &$incoming, &$control, &$settings): bool {
            array_push($incoming, ...$quic->incoming());
            $control .= $incoming === [] ? '' : $quic->read($incoming[0]);
            $settings = $server->settings();

            return $settings !== [] && \strlen($control) >= 6;
        }, Deadline::in(5));

        return [$incoming, $control, $settings];
    });

    expect($incoming)->toBe([3])
        ->and(bin2hex($control))->toBe(bin2hex("\x00" . Frames::settings([0x06 => 65_536])))
        ->and($settings)->toBe([0x06 => 65_536]);
});

it('resets a request stream with the scripted code', function (): void {
    $server = H3Server::start([H3Reply::reset(0x10b)]);
    $get = H3::get($server);
    $code = new Loop()->run(static function () use ($server, $get): ?int {
        $quic = H3::connect($server);
        $id = H3::send($quic, $get);
        Driver::until($quic, static fn(): bool => $quic->resetReceived($id) !== null, Deadline::in(5));

        return $quic->resetReceived($id);
    });

    expect($code)->toBe(0x10b);
});

it('stops a request stream with the scripted code as soon as its HEADERS arrive', function (): void {
    $server = H3Server::start([H3Reply::stop(0x100)->early()]);
    $get = H3::get($server);
    $code = new Loop()->run(static function () use ($server, $get): ?int {
        $quic = H3::connect($server);
        $id = H3::send($quic, $get, fin: false);
        Driver::until($quic, static fn(): bool => $quic->stopReceived($id) !== null, Deadline::in(5));

        return $quic->stopReceived($id);
    });

    expect($code)->toBe(0x100)
        ->and($server->requests())->toBe([['stream' => 0, 'fields' => $get, 'body' => '', 'ended' => false]]);
});

it('grants the bidirectional streams it is told to', function (int $maxStreams): void {
    $server = H3Server::start([], $maxStreams);
    $available = new Loop()->run(static fn(): int => H3::connect($server)->availableBidirectional());

    expect($available)->toBe($maxStreams);
})->with([2, 100]);

it('answers on HEADERS before the request ends when early', function (): void {
    $server = H3Server::start([H3Reply::response(413)->early()]);
    $get = H3::get($server);
    [$bytes, $requests] = new Loop()->run(static function () use ($server, $get): array {
        $quic = H3::connect($server);
        $id = H3::send($quic, $get, 'part', fin: false);
        $bytes = H3::receive($quic, $id);

        return [$bytes, $server->requests()];
    });

    expect(H3::decode($bytes))->toBe([[[':status', '413']], ''])
        ->and($requests)->toBe([['stream' => 0, 'fields' => $get, 'body' => 'part', 'ended' => false]]);
});

it('records RESET_STREAM and STOP_SENDING from the client and keeps the abandoned request', function (): void {
    $server = H3Server::start([H3Reply::silent()]);
    $get = H3::get($server);
    $events = new Loop()->run(static function () use ($server, $get): array {
        $quic = H3::connect($server);
        $id = H3::send($quic, $get, 'abc', fin: false);
        Driver::until($quic, static fn(): bool => $server->requests() !== [], Deadline::in(5));
        $quic->stop($id, 0x10c);
        $quic->reset($id, 0x10c);
        $events = [];
        Driver::until($quic, static function () use ($server, &$events): bool {
            $events = $server->events();

            return \count($events) === 2;
        }, Deadline::in(5));

        return $events;
    });

    expect($events)->toEqualCanonicalizing([['RESET_STREAM', 0, 0x10c], ['STOP_SENDING', 0, 0x10c]])
        ->and($server->requests())->toBe([['stream' => 0, 'fields' => $get, 'body' => 'abc', 'ended' => false]]);
});

it('records a RESET_STREAM or STOP_SENDING the client retransmits once', function (): void {
    $log = (string) tempnam(sys_get_temp_dir(), 'h3app');
    $app = new H3App([], $log, Frames::settings(H3App::SETTINGS));
    $server = new TestServer();
    $link = new Link(TestServer::core(), $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->streams()->controls = [new StopSending(0, 0x10c), new StopSending(0, 0x10c), new ResetStream(0, 0x10c, 0), new StopSending(4, 0x10c)];
    $app->serve($server, $link->now);
    $server->streams()->controls[] = new ResetStream(0, 0x10c, 0);
    $server->streams()->controls[] = new StopSending(0, 0x10e);
    $app->serve($server, $link->now);
    $events = array_values(array_filter(array_map(static fn(string $line): mixed => json_decode($line, true)['event'] ?? null, (array) file($log, FILE_IGNORE_NEW_LINES))));
    unlink($log);

    expect($events)->toBe([['STOP_SENDING', 0, 0x10c], ['RESET_STREAM', 0, 0x10c], ['STOP_SENDING', 4, 0x10c], ['STOP_SENDING', 0, 0x10e]]);
});

it('writes raw bytes on the request stream, with or without FIN', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('raw')), H3Reply::raw(H3::headers([[':status', '204']]), false)]);
    $get = H3::get($server);
    [$first, $second, $finished] = new Loop()->run(static function () use ($server, $get): array {
        $quic = H3::connect($server);
        $first = H3::receive($quic, H3::send($quic, $get));
        $id = H3::send($quic, $get);
        $second = '';
        Driver::until($quic, static function () use ($quic, $id, &$second): bool {
            $second .= $quic->read($id);

            return $second !== '';
        }, Deadline::in(5));
        Loop::running()->sleep(0.1);
        $quic->process();

        return [$first, $second . $quic->read($id), $quic->finished($id)];
    });

    expect(H3::decode($first))->toBe([[[':status', '200']], 'raw'])
        ->and($second)->toBe(H3::headers([[':status', '204']]))
        ->and($finished)->toBeFalse();
});

it('writes control-stream bytes, opens further unidirectional streams and sends GOAWAY after the reply', function (): void {
    $server = H3Server::start([H3Reply::response(200)->control(Frames::encode(0x21, 'grease'))->uni(0x21, 'extra', true)->thenGoaway(4)]);
    $get = H3::get($server);
    [$response, $streams] = new Loop()->run(static function () use ($server, $get): array {
        $quic = H3::connect($server);
        $id = H3::send($quic, $get);
        $response = H3::receive($quic, $id);
        $streams = [];
        $goaway = Frames::encode(FrameType::GOAWAY, VarInt::encode(4));
        Driver::until($quic, static function () use ($quic, &$streams, $goaway): bool {
            foreach ($quic->incoming() as $incoming) {
                $streams[$incoming] = '';
            }

            foreach (array_keys($streams) as $incoming) {
                $streams[$incoming] .= $quic->read($incoming);
            }

            return \count($streams) === 2 && str_ends_with($streams[3], $goaway) && $quic->finished(7);
        }, Deadline::in(5));

        return [$response, $streams];
    });

    expect(H3::decode($response))->toBe([[[':status', '200']], ''])
        ->and(bin2hex($streams[3]))->toBe(bin2hex("\x00" . Frames::settings([0x06 => 65_536]) . Frames::encode(0x21, 'grease') . Frames::encode(FrameType::GOAWAY, VarInt::encode(4))))
        ->and($streams[7])->toBe("\x21extra");
});

it('closes the connection with an application code after the reply, or after reading the request when silent', function (H3Reply $reply, string $expected): void {
    $server = H3Server::start([$reply]);
    $get = H3::get($server);
    [$bytes, $failure, $closed] = new Loop()->run(static function () use ($server, $get): array {
        $quic = H3::connect($server);
        $id = H3::send($quic, $get);
        $bytes = '';
        $failure = null;

        try {
            Driver::until($quic, static function () use ($quic, $id, &$bytes): bool {
                $bytes .= $quic->read($id);

                return false;
            }, Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$bytes, $failure, $quic->closed()];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toContain('0x100')
        ->and($closed)->toBeTrue()
        ->and(bin2hex($bytes))->toBe(bin2hex($expected));
})->with([
    'after the reply' => [fn(): H3Reply => H3Reply::response(200, [], 'bye')->thenClose(0x100), fn(): string => H3::headers([[':status', '200']]) . H3::data('bye')],
    'silent' => [fn(): H3Reply => H3Reply::silent()->thenClose(0x100), ''],
]);

it('delays a reply by the given time', function (): void {
    $server = H3Server::start([H3Reply::response(200)->delayed(300_000)]);
    $get = H3::get($server);
    [$bytes, $elapsed] = new Loop()->run(static function () use ($server, $get): array {
        $quic = H3::connect($server);
        $started = hrtime(true);
        $bytes = H3::receive($quic, H3::send($quic, $get));

        return [$bytes, (hrtime(true) - $started) / 1e9];
    });

    expect(H3::decode($bytes))->toBe([[[':status', '200']], ''])
        ->and($elapsed)->toBeGreaterThanOrEqual(0.3);
});

it('runs its hook again when the time the hook asks for comes, not only on the idle poll', function (): void {
    $stamps = new Loop()->run(static function (): array {
        $stamps = [];
        $udp = UdpServer::start(hook: static function (TestServer $server, int $now) use (&$stamps): int {
            $stamps[] = $now;

            return $now + 1_000_000;
        });
        UdpServer::eventually(static function () use (&$stamps): bool {
            return count($stamps) >= 6;
        });
        $udp->stop();

        return $stamps;
    });
    $gaps = array_map(static fn(int $later, int $earlier): int => $later - $earlier, array_slice($stamps, 1), array_slice($stamps, 0, -1));

    expect(count($stamps))->toBeGreaterThanOrEqual(6)
        ->and(min($gaps) / 1e9)->toBeLessThan(UdpServer::IDLE_SECONDS);
});

it('answers requests in arrival order across connections', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first'), H3Reply::response(201, [], 'second')]);
    $get = H3::get($server);
    [$first, $second] = new Loop()->run(static function () use ($server, $get): array {
        $one = H3::connect($server);
        $first = H3::receive($one, H3::send($one, $get));
        $two = H3::connect($server);

        return [$first, H3::receive($two, H3::send($two, $get))];
    });

    expect(H3::decode($first))->toBe([[[':status', '200']], 'first'])
        ->and(H3::decode($second))->toBe([[[':status', '201']], 'second'])
        ->and(array_column($server->requests(), 'stream'))->toBe([0, 0])
        ->and($server->uri('/a'))->toBe('https://127.0.0.1:' . $server->port() . '/a');
});

it('stops the request stream after an early response when told to', function (): void {
    $server = H3Server::start([H3Reply::response(413)->early()->thenStop(0x100)]);
    $post = [[':method', 'POST'], [':scheme', 'https'], [':authority', '127.0.0.1'], [':path', '/upload']];
    [$bytes, $code] = new Loop()->run(static function () use ($server, $post): array {
        $quic = H3::connect($server);
        $id = H3::send($quic, $post, 'start of a large body', fin: false);
        $bytes = '';
        Driver::until($quic, static function () use ($quic, $id, &$bytes): bool {
            $bytes .= $quic->read($id);

            return $quic->finished($id) && $quic->stopReceived($id) !== null;
        }, Deadline::in(5));

        return [$bytes, $quic->stopReceived($id)];
    });

    expect(H3::decode($bytes))->toBe([[[':status', '413']], ''])
        ->and($code)->toBe(0x100);
});

it('counts the QUIC connections it accepted', function (): void {
    $server = H3Server::start([H3Reply::response(200), H3Reply::response(200)]);
    $get = H3::get($server);
    new Loop()->run(static function () use ($server, $get): void {
        $one = H3::connect($server);
        H3::receive($one, H3::send($one, $get));
        $two = H3::connect($server);
        H3::receive($two, H3::send($two, $get));
    });

    expect($server->connections())->toBe(2);
});

it('fails, stops the process and removes its files when the server reports no port', function (string $code, float $seconds, string $expected): void {
    $directory = sys_get_temp_dir() . '/psr-components-http-client';
    $before = glob($directory . '/h3-*') ?: [];
    $program = (string) tempnam($directory, 'h3-program');
    file_put_contents($program, '<?php ' . $code);
    $error = null;
    $started = hrtime(true);

    try {
        H3Server::start([], startSeconds: $seconds, program: $program);
    } catch (RuntimeException $caught) {
        $error = $caught;
    } finally {
        unlink($program);
    }

    expect($error?->getMessage())->toBe(\sprintf('The HTTP/3 test server did not report a port%s; see %s/h3-server-errors.log.', $expected, $directory))
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0)
        ->and(array_values(array_diff(glob($directory . '/h3-*') ?: [], $before)))->toBe([]);
})->with([
    'a server that never reports one' => ['sleep(30);', 0.3, ' within 0.3 seconds'],
    'a server that exits at once' => ['exit(1);', 5.0, ''],
]);

it('finds closed TCP and UDP ports outside the ephemeral range, where no test server can bind by chance', function (): void {
    $tcp = Http1Server::closedPort();
    $udp = H3Server::closedPort();
    [$refused] = Quietly::run(static fn(): mixed => stream_socket_client('tcp://127.0.0.1:' . $tcp, $code, $message, 1));

    expect($tcp)->toBeLessThan(1024)
        ->and($udp)->toBeLessThan(1024)
        ->and($refused)->toBeFalse();
});

it('removes its script and log when it stops', function (): void {
    $before = glob(sys_get_temp_dir() . '/psr-components-http-client/h3-*') ?: [];
    $server = H3Server::start([]);
    $during = glob(sys_get_temp_dir() . '/psr-components-http-client/h3-*') ?: [];
    $server->stop();
    $server->stop();
    $after = glob(sys_get_temp_dir() . '/psr-components-http-client/h3-*') ?: [];

    expect(\count(array_diff($during, $before)))->toBe(2)
        ->and(array_values(array_diff($after, $before)))->toBe([]);
});
