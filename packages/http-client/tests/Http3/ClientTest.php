<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\Setting;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Support\Http3\H3;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Session;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Stream;

afterEach(fn() => H3Server::stopAll());

it('sends a GET over HTTP/3 and reports protocol version 3', function (): void {
    $server = H3Server::start([H3Reply::response(200, ['content-type' => 'text/plain'], 'hello')]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/greeting')));
    $fields = $server->requests()[0]['fields'];

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getProtocolVersion())->toBe('3')
        ->and($response->getHeaderLine('Content-Type'))->toBe('text/plain')
        ->and((string) $response->getBody())->toBe('hello')
        ->and(array_slice($fields, 0, 4))->toBe([[':method', 'GET'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', '/greeting']]);
});

it('keeps a field name that only looks like a number over HTTP/3, in the request and in the response', function (string $name): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200'], [$name, 'x']]) . H3::data('hello'))]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/'), [$name => 'sent']));

    expect($response->getHeader($name))->toBe(['x'])
        ->and((string) $response->getBody())->toBe('hello')
        ->and($server->requests()[0]['fields'])->toContain([$name, 'sent']);
})->with(['007', '-1', '+1', '9223372036854775808']);

it('keeps a field name made of digits over HTTP/3, in the request and in the response', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200'], ['123', 'x'], ['0', 'y']]) . H3::data('hello'))]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/'), ['123' => 'sent']));

    expect($response->getHeader('123'))->toBe(['x'])
        ->and($response->getHeader('0'))->toBe(['y'])
        ->and((string) $response->getBody())->toBe('hello')
        ->and($server->requests()[0]['fields'])->toContain(['123', 'sent']);
});

it('lets an error that is not about storing the body leave as it is over HTTP/3, and serves the next request on the same connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'hello'), H3Reply::response(200, [], 'next')]);
    $error = new TypeError('Argument #1 must be of type string, int given, called in /srv/app/vendor/acme/Stream.php on line 9');
    $calls = 0;
    $client = new Client(tls: $server->tls(), http3: Http3::Only, streamFactory: new FailingStreams(static function (string $filename, string $mode) use (&$calls, $error): Psr\Http\Message\StreamInterface {
        return ++$calls === 1 ? throw $error : new HttpFactory()->createStreamFromFile($filename, $mode);
    }));
    $caught = null;

    try {
        $client->sendRequest(new Request('GET', $server->uri('/')));
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBe($error)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/next')))->getBody())->toBe('next')
        ->and($server->connections())->toBe(1);
});

it('sends a batch of 20 GETs as 20 streams on one QUIC connection', function (): void {
    $server = H3Server::start(array_fill(0, 20, H3Reply::response(200, [], 'ok')));
    $requests = array_map(static fn(int $index): Request => new Request('GET', $server->uri('/' . $index)), range(0, 19));
    $responses = Client::concurrently(new Client(tls: $server->tls(), http3: Http3::Only), $requests, 20);

    expect($responses->failures)->toBe([])
        ->and(array_map(static fn($response): string => (string) $response->getBody(), $responses->responses))->toBe(array_fill(0, 20, 'ok'))
        ->and(count($server->requests()))->toBe(20)
        ->and($server->connections())->toBe(1);
});

it('follows a redirect to another path on the same server', function (): void {
    $server = H3Server::start([H3Reply::response(307, ['location' => '/moved']), H3Reply::response(200, [], 'moved here')]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/old')));
    $paths = array_map(static fn(array $request): string => array_column($request['fields'], 1, 0)[':path'], $server->requests());

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('moved here')
        ->and($paths)->toBe(['/old', '/moved'])
        ->and($server->connections())->toBe(1);
});

it('fails as a NetworkError, at once, when a redirect names port 0', function (): void {
    $server = H3Server::start([H3Reply::response(302, ['location' => 'https://127.0.0.1:0/next'])]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $started = hrtime(true);

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/'))))->toThrow(function (NetworkError $error): void {
        expect($error->failure)->toBe(NetworkFailure::Connect)
            ->and($error->getMessage())->toContain('a port must be between 1 and 65535');
    })
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0)
        ->and(count($server->requests()))->toBe(1);
});

it('returns a redirect that names no host without following it, as over HTTP/1.1 and HTTP/2', function (): void {
    $server = H3Server::start([H3Reply::response(302, ['location' => 'https://:8443/next'])]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/')));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaderLine('Location'))->toBe('https://:8443/next')
        ->and(count($server->requests()))->toBe(1);
});

it('returns a redirect to http:// without following it, as over HTTP/1.1 and HTTP/2', function (): void {
    $server = H3Server::start([H3Reply::response(302, ['location' => 'http://plain.example:8080/next'])]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/')));

    expect($response->getStatusCode())->toBe(302)
        ->and($response->getHeaderLine('Location'))->toBe('http://plain.example:8080/next')
        ->and(count($server->requests()))->toBe(1);
});

it('refuses an http:// request', function (): void {
    $request = new Request('GET', 'http://plain.example/path');

    expect(fn() => new Client(http3: Http3::Only)->sendRequest($request))->toThrow(function (RequestError $error) use ($request): void {
        expect($error->getRequest())->toBe($request)
            ->and($error->getMessage())->toBe('GET http://plain.example/path cannot be sent: HTTP/3 needs https://, but this request is to http://plain.example. Send it to an https:// URL, or use a client with http3: Http3::Off for plain-http origins.');
    });
});

it('fails a response past maxBodySize as a ResponseError and reuses the connection for the next request', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], str_repeat('x', 100_000)), H3Reply::response(200, [], 'small')]);
    $client = new Client(tls: $server->tls(), maxBodySize: 1_000, http3: Http3::Only);

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/large'))))->toThrow(ResponseError::class)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/small')))->getBody())->toBe('small')
        ->and($server->connections())->toBe(1);
});

it('fails a malformed response the server follows at once with CONNECTION_CLOSE as a ResponseError, not a network error', function (): void {
    $server = H3Server::start([H3Reply::raw(H3::headers([[':status', '200'], ['content-length', '10']]) . H3::data('short'))->thenClose(0x100)]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/'))))->toThrow(ResponseError::class, 'the response body has 5 bytes, not the 10 its Content-Length declares');
})->repeat(3);

it('refuses to send a request whose header fields exceed the SETTINGS_MAX_FIELD_SECTION_SIZE of the server, and keeps the connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first'), H3Reply::response(200, [], 'third')], control: Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => 400]));
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $first = (string) $client->sendRequest(new Request('GET', $server->uri('/first')))->getBody();
    $request = new Request('GET', $server->uri('/second'), ['X-Large' => str_repeat('x', 300)]);
    $error = null;

    try {
        $client->sendRequest($request);
    } catch (RequestError $caught) {
        $error = $caught;
    }

    expect($first)->toBe('first')
        ->and($error?->getRequest())->toBe($request)
        ->and($error?->getMessage())->toStartWith('GET ' . $server->uri('/second') . ' cannot be sent: its header fields take ')
        ->and($error?->getMessage())->toEndWith(' bytes counted as the server counts them (each name and value plus 32), above the 400 bytes the server accepts in SETTINGS_MAX_FIELD_SECTION_SIZE. Send fewer or shorter headers.')
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/third')))->getBody())->toBe('third')
        ->and(array_map(static fn(array $request): string => array_column($request['fields'], 1, 0)[':path'], $server->requests()))->toBe(['/first', '/third'])
        ->and($server->connections())->toBe(1);
});

it('sends the next GET on a new connection after a stateless reset of the pooled one, without losing it', function (Closure $forget, int $pauseMicros): void {
    $server = H3Server::start([$forget(H3Reply::response(200, [], 'first')), H3Reply::response(200, [], 'second')]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $first = (string) $client->sendRequest(new Request('GET', $server->uri('/first')))->getBody();
    usleep($pauseMicros);
    $second = $client->sendRequest(new Request('GET', $server->uri('/second')));

    expect([$first, (string) $second->getBody()])->toBe(['first', 'second'])
        ->and($second->getProtocolVersion())->toBe('3')
        ->and(array_map(static fn(array $request): string => array_column($request['fields'], 1, 0)[':path'], $server->requests()))->toBe(['/first', '/second'])
        ->and($server->connections())->toBe(2);
})->with([
    'while the connection is idle' => [static fn(H3Reply $reply): H3Reply => $reply->thenForgetOnceAcked(), 300_000],
    'with the GET in flight' => [static fn(H3Reply $reply): H3Reply => $reply->thenForgetAtNextRequest(), 0],
]);

it('keeps a response that arrives in the same read as a stateless reset and sends the next GET on a new connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first')->thenForgetNow(), H3Reply::response(200, [], 'second')]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $first = (string) $client->sendRequest(new Request('GET', $server->uri('/first')))->getBody();
    $second = $client->sendRequest(new Request('GET', $server->uri('/second')));

    expect([$first, (string) $second->getBody()])->toBe(['first', 'second'])
        ->and($second->getProtocolVersion())->toBe('3')
        ->and($server->connections())->toBe(2);
});

it('fails the next GET within moments when the server behind a pooled connection has gone away', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first')]);
    $client = new Client(tls: $server->tls(), timeout: 10, http3: Http3::Only);
    $first = (string) $client->sendRequest(new Request('GET', $server->uri('/first')))->getBody();
    $uri = $server->uri('/second');
    $server->stop();
    $started = hrtime(true);

    expect($first)->toBe('first')
        ->and(fn() => $client->sendRequest(new Request('GET', $uri)))->toThrow(fn(NetworkError $error) => expect($error->failure)->toBe(NetworkFailure::Connect))
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(3.0);
});

it('fails a response that breaks HTTP/3 as a ResponseError naming the error code', function (): void {
    $server = H3Server::start([H3Reply::raw("\x02\x00")]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/'))))->toThrow(function (ResponseError $error): void {
        expect($error->reason)->toStartWith('the server broke HTTP/3: ')
            ->and($error->reason)->toEndWith(', so this client closed the connection with H3_FRAME_UNEXPECTED (0x105)')
            ->and($error->getMessage())->toEndWith('. Check that the server speaks HTTP correctly, or report it to its owner.');
    });
});

it('refuses a transfer coding HTTP/3 cannot carry', function (): void {
    $server = H3Server::start([]);

    expect(fn() => new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('POST', $server->uri('/'), ['Transfer-Encoding' => 'gzip, chunked'], 'x')))->toThrow(function (RequestError $error): void {
        expect($error->reason)->toBe('the Transfer-Encoding "gzip, chunked" cannot be sent over HTTP/2 or HTTP/3, which have no transfer codings. Encode the body before sending it, or send it over HTTP/1.1 with http2: Http2::Off and http3: Http3::Off');
    });
});

it('fails a response HTTP/3 does not allow as a ResponseError', function (H3Reply $reply, string $reason): void {
    $server = H3Server::start([$reply]);

    expect(fn() => new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/'))))->toThrow(function (ResponseError $error) use ($reason): void {
        expect($error->reason)->toBe($reason);
    });
})->with([
    'a 101' => [H3Reply::response(101), 'the server answered 101, which HTTP/2 and HTTP/3 do not allow'],
    'a connection-specific field' => [H3Reply::response(200, ['connection' => 'close']), 'the response has the connection-specific field connection, which HTTP/2 and HTTP/3 do not allow'],
]);

it('returns a complete response the server follows at once with CONNECTION_CLOSE, then opens a new connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'body')->thenClose(0x100), H3Reply::response(200, [], 'next')]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $first = (string) $client->sendRequest(new Request('GET', $server->uri('/')))->getBody();
    $second = (string) $client->sendRequest(new Request('GET', $server->uri('/')))->getBody();

    expect([$first, $second])->toBe(['body', 'next'])
        ->and($server->connections())->toBe(2);
})->repeat(5);

it('opens a new connection when the server closed the pooled one while it was idle', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first')->thenClose(0x100, 50_000), H3Reply::response(200, [], 'second')]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $first = (string) $client->sendRequest(new Request('GET', $server->uri('/')))->getBody();
    usleep(200_000);
    $second = (string) $client->sendRequest(new Request('GET', $server->uri('/')))->getBody();

    expect([$first, $second])->toBe(['first', 'second'])
        ->and($server->connections())->toBe(2);
});

it('resends a GET once on a fresh connection when the pooled one closes before any response byte', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first'), H3Reply::silent()->thenClose(0x100), H3Reply::response(200, [], 'again')]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $client->sendRequest(new Request('GET', $server->uri('/')));
    $response = $client->sendRequest(new Request('GET', $server->uri('/')));

    expect((string) $response->getBody())->toBe('again')
        ->and(count($server->requests()))->toBe(3)
        ->and($server->connections())->toBe(2);
});

it('does not resend a POST when the pooled connection closes before any response byte', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'first'), H3Reply::silent()->thenClose(0x100), H3Reply::response(200, [], 'again')]);
    $client = new Client(tls: $server->tls(), http3: Http3::Only);
    $client->sendRequest(new Request('GET', $server->uri('/')));

    expect(fn() => $client->sendRequest(new Request('POST', $server->uri('/'), [], 'payload')))->toThrow(function (NetworkError $error) use ($server): void {
        expect($error->failure)->toBe(NetworkFailure::Closed)
            ->and($error->sent)->toBeTrue()
            ->and($error->getMessage())->toBe('POST ' . $server->uri('/') . ' failed: the server closed the QUIC connection with H3_NO_ERROR (0x100): no reason given. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator. Send it again only if it is safe to repeat.');
    })
        ->and(count($server->requests()))->toBe(2);
});

it('resends the requests a GOAWAY left unprocessed on a new connection', function (): void {
    $server = H3Server::start([H3Reply::response(200, [], 'ok'), H3Reply::response(200, [], 'ok'), ...array_fill(0, 7, H3Reply::silent()), H3Reply::silent()->thenGoaway(8), ...array_fill(0, 8, H3Reply::response(200, [], 'ok'))]);
    $requests = array_map(static fn(int $index): Request => new Request('GET', $server->uri('/' . $index)), range(0, 9));
    $responses = Client::concurrently(new Client(tls: $server->tls(), http3: Http3::Only), $requests);

    expect($responses->failures)->toBe([])
        ->and(array_map(static fn($response): string => (string) $response->getBody(), $responses->responses))->toBe(array_fill(0, 10, 'ok'))
        ->and($server->connections())->toBe(2);
});

it('fails Tls when the server certificate is not trusted', function (): void {
    $server = H3Server::start([]);

    expect(fn() => new Client(http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/'))))->toThrow(function (NetworkError $error): void {
        expect($error->failure)->toBe(NetworkFailure::Tls)
            ->and($error->reason)->toStartWith('the TLS handshake over QUIC failed with CRYPTO_ERROR')
            ->and($error->getMessage())->not->toMatch('/(?<!\.)\.\.(?!\.)/');
    });
});

it('holds about 1 MiB of a 16 MiB upload when the server grants any window and acknowledges nothing, and fails at the timeout', function (): void {
    $warm = H3Server::start([H3Reply::response(200, [], 'ok')]);
    new Client(tls: $warm->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $warm->uri('/')));
    $server = H3Server::start([], blackHole: true, window: VarInt::MAX);
    $file = tmpfile();
    ftruncate($file, 16 * 1_048_576);
    $resident = static fn(): int => 1_024 * (int) (PHP_OS_FAMILY === 'Darwin' ? shell_exec('ps -o rss= -p ' . getmypid()) : preg_replace('/^.*VmRSS:\s+(\d+).*$/s', '$1', (string) file_get_contents('/proc/self/status')));
    $held = extension_loaded('psr_http') ? $resident : memory_get_peak_usage(...);
    $client = new Client(tls: $server->tls(), http3: Http3::Only, timeout: 2.0);
    $error = null;
    memory_reset_peak_usage();
    $before = $held();

    try {
        $client->sendRequest(new Request('POST', $server->uri('/upload'), [], new Stream($file)));
    } catch (NetworkError $caught) {
        $error = $caught;
    }

    $grown = $held() - $before;

    expect($error?->failure)->toBe(NetworkFailure::Timeout)
        ->and($grown)->toBeLessThan(4 * 1_048_576);
})->skip(str_contains((string) getenv('LD_PRELOAD'), 'libasan'), 'AddressSanitizer keeps freed memory in quarantine and adds shadow memory, which inflates the resident set size this test bounds');

it('answers a GET sent while an upload fills the send buffer before that upload has read its whole body', function (): void {
    $size = 6 * 1_048_576;
    $server = H3Server::start(array_fill(0, 3, H3Reply::response(200, [], 'ok')), window: VarInt::MAX);
    $client = new Client(tls: $server->tls(), http3: Http3::Only, timeout: 30.0);
    $client->sendRequest(new Request('GET', $server->uri('/warm')));
    $file = tmpfile();
    ftruncate($file, $size);
    $read = null;

    $statuses = Tasks::run(static function () use ($client, $server, $file, &$read): array {
        return H3Session::concurrently([
            static fn(): int => $client->sendRequest(new Request('POST', $server->uri('/upload'), [], new Stream($file)))->getStatusCode(),
            static function () use ($client, $server, $file, &$read): int {
                $status = $client->sendRequest(new Request('GET', $server->uri('/small')))->getStatusCode();
                $read = is_resource($file) ? ftell($file) : null;

                return $status;
            },
        ]);
    });

    expect($statuses)->toBe([200, 200])
        ->and($read)->toBeInt()->toBeGreaterThan(0)->toBeLessThan($size)
        ->and($server->connections())->toBe(1);
});

it('fails as a NetworkError when the server sends a HelloRetryRequest cookie too large to send back', function (): void {
    $server = H3Server::start([], retryCookie: 65_400);

    expect(fn() => new Client(tls: $server->tls(), http3: Http3::Only)->sendRequest(new Request('GET', $server->uri('/'))))->toThrow(NetworkError::class);
});

it('fails Connect when the QUIC handshake does not finish within connectTimeout', function (): void {
    $silent = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $name = (string) stream_socket_get_name($silent, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    $client = new Client(connectTimeout: 0.5, http3: Http3::Only);
    $started = hrtime(true);

    try {
        expect(fn() => $client->sendRequest(new Request('GET', 'https://127.0.0.1:' . $port . '/')))->toThrow(function (NetworkError $error) use ($port): void {
            expect($error->failure)->toBe(NetworkFailure::Connect)
                ->and($error->sent)->toBeFalse()
                ->and($error->reason)->toBe('the QUIC handshake with 127.0.0.1:' . $port . " did not finish: connectTimeout's 0.5 seconds ran out. Raise connectTimeout, or check that the server accepts HTTP/3 on UDP port " . $port . ', or set http3: Http3::Off if this network blocks UDP');
        })
            ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(2.0);
    } finally {
        fclose($silent);
    }
});

it('sends a POST once when the server rejects it after starting the response', function (Closure $wrap, int $gapMicros): void {
    $server = H3Server::start(array_fill(0, 12, H3Reply::raw(H3::headers([[':status', '200']]) . H3::data('partial'), false)->thenLater(H3Reply::reset(0x10b), $gapMicros)));
    $client = $wrap(new Client(tls: $server->tls(), http3: Http3::Only, timeout: 5));
    $error = null;

    try {
        $client->sendRequest(new Request('POST', $server->uri('/pay'), [], 'amount=100'));
    } catch (NetworkError $caught) {
        $error = $caught;
    }

    expect($error)->toBeInstanceOf(NetworkError::class)
        ->and($error?->failure)->toBe(NetworkFailure::Closed)
        ->and($error?->sent)->toBeTrue()
        ->and($error?->getMessage())->toContain('after it had begun to answer')
        ->and(count($server->requests()))->toBe(1);
})->with([
    'Client' => [static fn(Client $client): Client => $client],
    'Client::resilient()' => [static fn(Client $client): Psr\Http\Client\ClientInterface => Client::resilient($client)],
])->with(['the reset 20 ms after the head' => [20_000], 'the reset in the same flight as the head' => [0]]);

it('sends a POST again when the server rejects it with H3_REQUEST_REJECTED before any response bytes', function (): void {
    $server = H3Server::start([H3Reply::reset(0x10b), H3Reply::response(200, [], 'second')]);
    $response = new Client(tls: $server->tls(), http3: Http3::Only, timeout: 5)->sendRequest(new Request('POST', $server->uri('/pay'), [], 'amount=100'));

    expect((string) $response->getBody())->toBe('second')
        ->and(count($server->requests()))->toBe(2);
});
