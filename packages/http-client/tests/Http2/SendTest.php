<?php

declare(strict_types=1);

use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\NetworkError;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Exceptions\ResponseError;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\BrokenStream;
use PsrComponents\Http\Client\Tests\Fixtures\FailingStreams;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;

afterEach(fn() => TestServer::stopAll());

function h2Tls(array $replies): TestServer
{
    return TestServer::start([$replies], tls: true, alpn: ['h2', 'http/1.1']);
}

function h2Clear(array $replies): TestServer
{
    return TestServer::start([$replies]);
}

function h2Client(mixed ...$options): Client
{
    return new Client(...['tls' => new Tls(caFile: Certificates::authority()['caFile'])] + $options);
}

function h2c(mixed ...$options): Client
{
    return new Client(...['http2' => Http2::PriorKnowledge] + $options);
}

function frameTypes(array $frames): array
{
    return array_map(static fn(Frame $frame): ?FrameType => $frame->type, $frames);
}

function sentOfType(TestServer $server, FrameType $type, int $count = 0): array
{
    $deadline = microtime(true) + 10;

    while (true) {
        $frames = array_values(array_filter($server->frames()[0] ?? [], static fn(Frame $frame): bool => $frame->type === $type));

        if (count($frames) >= $count || microtime(true) >= $deadline) {
            return $frames;
        }

        usleep(5_000);
    }

}

it('sends a GET over HTTP/2 negotiated through ALPN', function (): void {
    $server = h2Tls([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['content-type' => 'text/plain'], 'hello'))]);
    $response = h2Client()->sendRequest(new Request('GET', $server->uri('/x?y'), ['TE' => 'trailers', 'Connection' => 'keep-alive', 'X-Custom' => 'v']));
    $frames = $server->frames()[0];
    $fields = $server->requests()[0][0]['fields'];

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getProtocolVersion())->toBe('2')
        ->and((string) $response->getBody())->toBe('hello')
        ->and($response->getHeaderLine('Content-Type'))->toBe('text/plain')
        ->and(array_slice(frameTypes($frames), 0, 3))->toBe([FrameType::Settings, FrameType::WindowUpdate, FrameType::Headers])
        ->and(Frames::parseSettings($frames[0]))->toBe([1 => 4096, 2 => 0, 4 => 4_194_304, 6 => 65_536])
        ->and([$frames[1]->stream, Frames::parseWindowUpdate($frames[1])])->toBe([0, 16_711_681])
        ->and(array_column($fields, 0))->toBe([':method', ':scheme', ':authority', ':path', 'te', 'x-custom', 'user-agent', 'accept-encoding'])
        ->and(array_slice($fields, 0, 4))->toBe([[':method', 'GET'], [':scheme', 'https'], [':authority', 'localhost:' . $server->port()], [':path', '/x?y']])
        ->and($fields[4])->toBe(['te', 'trailers']);
});

it('keeps a field name that only looks like a number over HTTP/2, in the request and in the response', function (string $name): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [[$name, 'x']], 'hello'))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri(), [$name => 'sent']));

    expect($response->getHeader($name))->toBe(['x'])
        ->and((string) $response->getBody())->toBe('hello')
        ->and($server->requests()[0][0]['fields'])->toContain([$name, 'sent']);
})->with(['007', '-1', '+1', '9223372036854775808']);

it('keeps a field name made of digits over HTTP/2, in the request and in the response', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [['123', 'x'], ['0', 'y']], 'hello'))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri(), ['123' => 'sent']));

    expect($response->getHeader('123'))->toBe(['x'])
        ->and($response->getHeader('0'))->toBe(['y'])
        ->and((string) $response->getBody())->toBe('hello')
        ->and($server->requests()[0][0]['fields'])->toContain(['123', 'sent']);
});

it('speaks HTTP/2 in clear text by prior knowledge', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'clear'))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri('/c')));

    expect((string) $response->getBody())->toBe('clear')
        ->and($response->getProtocolVersion())->toBe('2')
        ->and(array_slice($server->requests()[0][0]['fields'], 0, 4))->toBe([[':method', 'GET'], [':scheme', 'http'], [':authority', '127.0.0.1:' . $server->port()], [':path', '/c']]);
});

it('falls back to HTTP/1.1 when HTTP/2 is off or not offered', function (Closure $start, Client $client): void {
    $server = $start();
    $response = $client->sendRequest(new Request('GET', $server->uri()));

    expect($response->getProtocolVersion())->toBe('1.1')->and((string) $response->getBody())->toBe('one');
})->with([
    'Off against a server that offers h2' => [fn(): TestServer => TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\none")]], tls: true, alpn: ['h2', 'http/1.1']), fn(): Client => h2Client(http2: Http2::Off)],
    'Negotiate against a server without ALPN' => [fn(): TestServer => TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\none")]], tls: true), fn(): Client => h2Client()],
    'Negotiate over http://' => [fn(): TestServer => TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\none")]]), fn(): Client => new Client()],
]);

it('sends a request body as DATA after the headers', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 201))]);
    $response = h2c()->sendRequest(new Request('POST', $server->uri('/p'), [], '0123456789'));
    $request = $server->requests()[0][0];
    $headers = sentOfType($server, FrameType::Headers);

    expect($response->getStatusCode())->toBe(201)
        ->and($request['data'])->toBe('0123456789')
        ->and($request['fields'])->toContain(['content-length', '10'])
        ->and($headers[0]->has(Frame::END_STREAM))->toBeFalse()
        ->and(array_values(array_filter(sentOfType($server, FrameType::Data), static fn(Frame $frame): bool => $frame->has(Frame::END_STREAM))))->toHaveCount(1);
});

it('sends a foreign pipe reporting no bytes as an empty body over HTTP/2 only on a method without one', function (string $method, string $data): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200))]);
    h2c()->sendRequest(new Request($method, $server->uri(), [], new UnsizedStream('payload', 0)));
    $request = $server->requests()[0][0];

    expect($request['data'])->toBe($data)
        ->and(array_column($request['fields'], 0))->not->toContain('content-length')
        ->and(sentOfType($server, FrameType::Headers)[0]->has(Frame::END_STREAM))->toBe($data === '');
})->with([
    'GET' => ['GET', ''],
    'HEAD' => ['HEAD', ''],
    'OPTIONS' => ['OPTIONS', ''],
    'TRACE' => ['TRACE', ''],
    'POST' => ['POST', 'payload'],
    'DELETE' => ['DELETE', 'payload'],
]);

it('reads responses without a body', function (string $method, int $status): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [':status' => (string) $status, 'content-length' => '100'], true))]);
    $response = h2c()->sendRequest(new Request($method, $server->uri()));

    expect($response->getStatusCode())->toBe($status)->and((string) $response->getBody())->toBe('');
})->with([['HEAD', 200], ['GET', 304]]);

it('reads a 204 that ends with its headers', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 204))]);

    expect(h2c()->sendRequest(new Request('DELETE', $server->uri()))->getStatusCode())->toBe(204);
});

it('skips informational responses and drops trailers', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [':status' => '103', 'link' => '</a>']) . H2::headers(1, [':status' => '200']) . H2::data(1, 'body', false) . H2::headers(1, ['x-trailer' => 't'], true))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri()));

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('body')
        ->and($response->hasHeader('link'))->toBeFalse()
        ->and($response->hasHeader('x-trailer'))->toBeFalse();
});

it('decompresses an HTTP/2 body', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['content-encoding' => 'gzip'], (string) gzencode('hello world')))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri()));

    expect((string) $response->getBody())->toBe('hello world')
        ->and($response->hasHeader('content-encoding'))->toBeFalse()
        ->and(array_column($server->requests()[0][0]['fields'], 1, 0)['accept-encoding'] ?? null)->toBe('gzip, deflate');
});

it('drops credential headers on a redirect to another origin', function (): void {
    $target = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'arrived'))]);
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 302, ['location' => 'http://localhost:' . $target->port() . '/b']))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri('/a'), ['Authorization' => 'Bearer t', 'X-Api-Key' => 'k', 'X-Other' => 'stays']));
    $first = array_column($server->requests()[0][0]['fields'], 1, 0);
    $second = array_column($target->requests()[0][0]['fields'], 1, 0);

    expect((string) $response->getBody())->toBe('arrived')
        ->and([$first['authorization'] ?? null, $first['x-api-key'] ?? null])->toBe(['Bearer t', 'k'])
        ->and($second)->not->toHaveKey('authorization')->not->toHaveKey('x-api-key')
        ->and($second['x-other'] ?? null)->toBe('stays');
});

it('never indexes the headers credentialHeaders names', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'ok'))]);
    h2c(credentialHeaders: ['X-JFrog-Art-Api'])->sendRequest(new Request('GET', $server->uri(), ['X-JFrog-Art-Api' => 'k1']));
    $headers = array_values(array_filter($server->frames()[0], static fn(Frame $frame): bool => $frame->type === FrameType::Headers));

    expect(Frames::unpad($headers[0]))->toContain("\x10" . Primitives::string('x-jfrog-art-api') . Primitives::string('k1'))
        ->and(array_column($server->requests()[0][0]['fields'], 1, 0)['x-jfrog-art-api'] ?? null)->toBe('k1');
});

it('cancels the stream when a body passes maxBodySize', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'hello'))]);

    expect(fn() => h2c(maxBodySize: 3)->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, 'maxBodySize')
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::Cancel]);
});

it('cancels the stream when a body decompresses past maxCompressionRatio', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, ['content-encoding' => 'gzip'], (string) gzencode(str_repeat("\0", 16 * 1_048_576 + 1))))]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, 'maxCompressionRatio option of 100')
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::Cancel]);
});

it('resets only the stream of a malformed response', function (string $reply, string $message): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2($reply), Reply::h2(H2::response(3, 200, [], 'next'))]);
    $client = h2c();

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/bad'))))->toThrow(ResponseError::class, $message)
        ->and((string) $client->sendRequest(new Request('GET', $server->uri('/next')))->getBody())->toBe('next')
        ->and($server->frames())->toHaveCount(1)
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::ProtocolError]);
})->with([
    'no :status' => [fn(): string => H2::headers(1, ['content-type' => 'text/plain'], true), ':status'],
    'an upper-case name' => [fn(): string => H2::headers(1, [[':status', '200'], ['X-Upper', 'v']], true), 'X-Upper'],
    'a connection-specific field' => [fn(): string => H2::headers(1, [':status' => '200', 'connection' => 'close'], true), 'connection'],
    'a pseudo-header after a regular one' => [fn(): string => H2::headers(1, [['x-a', 'b'], [':status', '200']], true), ':status'],
    'an unknown pseudo-header' => [fn(): string => H2::headers(1, [':status' => '200', ':path' => '/'], true), ':path'],
    'a status that is not three digits' => [fn(): string => H2::headers(1, [':status' => '20x'], true), '20x'],
    'a 101' => [fn(): string => H2::headers(1, [':status' => '101'], true), '101'],
    'a value with a line break' => [fn(): string => H2::headers(1, [':status' => '200', 'x-a' => "a\nb"], true), 'x-a'],
    'a value with a control character' => [fn(): string => H2::headers(1, [':status' => '200', 'x-a' => "a\x01b"], true), 'x-a'],
    'a value with leading whitespace' => [fn(): string => H2::headers(1, [':status' => '200', 'x-a' => ' a'], true), 'x-a'],
    'a value with trailing whitespace' => [fn(): string => H2::headers(1, [':status' => '200', 'x-a' => "a\t"], true), 'x-a'],
    'a name with a space' => [fn(): string => H2::headers(1, [[':status', '200'], ['x a', 'v']], true), 'x a'],
    'a name with a colon inside' => [fn(): string => H2::headers(1, [[':status', '200'], ['x:a', 'v']], true), 'x:a'],
    'an empty name' => [fn(): string => H2::headers(1, [[':status', '200'], ['', 'v']], true), 'field name'],
    'a Content-Length the body disagrees with' => [fn(): string => H2::headers(1, [':status' => '200', 'content-length' => '5']) . H2::data(1, 'abc'), 'Content-Length'],
    'trailers with a pseudo-header' => [fn(): string => H2::headers(1, [':status' => '200']) . H2::headers(1, [':status' => '200'], true), 'trailers'],
    'trailers that do not end the stream' => [fn(): string => H2::headers(1, [':status' => '200']) . H2::headers(1, ['x-t' => 'v']) . H2::data(1, ''), 'trailers'],
    'DATA on a 204' => [fn(): string => H2::headers(1, [':status' => '204']) . H2::data(1, 'x'), 'no body'],
    'DATA before the headers' => [fn(): string => H2::data(1, 'x'), 'DATA before'],
    'an informational status that ends the stream' => [fn(): string => H2::headers(1, [':status' => '103'], true), '103'],
    'an invalid Content-Length' => [fn(): string => H2::headers(1, [':status' => '200', 'content-length' => 'abc'], true), 'Content-Length: abc'],
    'two :status pseudo-headers' => [fn(): string => H2::headers(1, [[':status', '200'], [':status', '204']], true), ':status'],
    'a WINDOW_UPDATE of 0 on the stream' => [fn(): string => H2::windowUpdate(1, 0), 'WINDOW_UPDATE of 0'],
]);

it('resets a stream whose window the server raises past 2^31 - 1', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::windowUpdate(1, 0x7fffffff))]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, '2^31 - 1')
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::FlowControlError]);
});

it('resets only the stream of a PRIORITY frame of the wrong size', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2("\x00\x00\x04\x02\x00\x00\x00\x00\x01abcd")]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class)
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::FrameSizeError]);

    gc_collect_cycles();

    expect(sentOfType($server->awaitEnd(), FrameType::Goaway))->toBe([]);
});

it('ignores PRIORITY frames and frames of unknown types', function (): void {
    $server = h2Clear([Reply::h2(H2::settings() . "\x00\x00\x05\x02\x00\x00\x00\x00\x01\x00\x00\x00\x00\x10" . "\x00\x00\x02\x0a\x00\x00\x00\x00\x00ab"), Reply::h2(H2::response(1, 200, [], 'ok'))]);

    expect((string) h2c()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('ok');
});

it('reports a stream the server resets as a NetworkError', function (string $reset, string $message): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2($reset)]);

    try {
        h2c()->sendRequest(new Request('GET', $server->uri()));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Closed)->and($error->sent)->toBeTrue()->and($error->getMessage())->toContain($message);
    }
})->with([
    'INTERNAL_ERROR' => [fn(): string => H2::rst(1, ErrorCode::InternalError), 'INTERNAL_ERROR'],
    'an unknown code' => [fn(): string => H2::encode(new Frame(FrameType::RstStream, 0, 1, pack('N', 0x99))), 'error code 0x99'],
]);

it('opens a new connection once the old one cannot take another request', function (string $after): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'one')), Reply::h2($after)->afterData(0)->delayed(30_000)], [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'two'))]]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));
    usleep(100_000);

    expect((string) $client->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('two')
        ->and($server->frames())->toHaveCount(2);
})->with([
    'GOAWAY' => [fn(): string => H2::goaway(1, ErrorCode::NoError)],
    'a PUSH_PROMISE while idle' => [fn(): string => H2::encode(new Frame(FrameType::PushPromise, Frame::END_HEADERS, 1, "\x00\x00\x00\x02\x88"))],
]);

it('opens a new connection when the server closed the idle one', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'one'))->thenClose()], [Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'two'))]]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));
    usleep(100_000);

    expect((string) $client->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('two');
});

it('answers frames that arrive while the connection is idle', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'one')), Reply::h2(H2::ping('idleping'))->afterData(0)->delayed(50_000), Reply::h2(H2::response(3, 200, [], 'two'))]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));
    usleep(150_000);

    expect((string) $client->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('two')
        ->and(array_map(static fn(Frame $frame): string => $frame->payload, sentOfType($server, FrameType::Ping)))->toBe(['idleping'])
        ->and($server->frames())->toHaveCount(1);
});

it('applies every server setting it knows', function (): void {
    $server = h2Clear([Reply::h2(H2::settings([1 => 1024, 3 => 50, 4 => 100_000, 5 => 20_000, 6 => 1000, 99 => 1]) . H2::windowUpdate(0, 100_000)), Reply::h2(H2::response(1, 200)), Reply::h2(H2::windowUpdate(1, 100) . H2::response(3, 200, [], 'ok'))]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));

    expect((string) $client->sendRequest(new Request('POST', $server->uri(), [], str_repeat('b', 70_000)))->getBody())->toBe('ok')
        ->and(strlen($server->requests()[0][1]['data']))->toBe(70_000)
        ->and(array_map(static fn(Frame $frame): int => strlen($frame->payload), sentOfType($server, FrameType::Data)))->toBe([20_000, 20_000, 20_000, 5536, 4464]);
});

it('waits for the server to open its window before sending more', function (): void {
    $server = h2Clear([Reply::h2(H2::settings([4 => 10])), Reply::h2(H2::response(1, 200)), Reply::h2(H2::windowUpdate(3, 15))->afterData(10), Reply::h2(H2::response(3, 200, [], 'ok'))]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));
    $response = $client->sendRequest(new Request('POST', $server->uri(), [], '0123456789abcdefghijklmno'));

    expect((string) $response->getBody())->toBe('ok')
        ->and($server->requests()[0][1]['data'])->toBe('0123456789abcdefghijklmno')
        ->and(array_map(static fn(Frame $frame): int => strlen($frame->payload), sentOfType($server, FrameType::Data)))->toBe([10, 15]);
});

it('credits received DATA back at half of each window', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], str_repeat('z', 8_400_000)))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri()));
    $updates = array_map(static fn(Frame $frame): array => [$frame->stream, Frames::parseWindowUpdate($frame)], sentOfType($server, FrameType::WindowUpdate));

    expect($response->getBody()->getSize())->toBe(8_400_000)
        ->and($updates)->toBe([[0, 16_711_681], [1, 2_097_152], [1, 2_097_152], [1, 2_097_152], [0, 8_388_608], [1, 2_097_152]]);
});

it('refuses a response whose fields decode past 64 KiB', function (): void {
    $block = "\x88\x40\x03x-a\x7f\xb9\x16" . str_repeat('v', 3000) . str_repeat("\xbe", 22);
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::encode(new Frame(FrameType::Headers, Frame::END_HEADERS | Frame::END_STREAM, 1, $block))), Reply::h2(H2::response(3, 200, [], 'next'))]);
    $client = h2c();

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, '65536 bytes')
        ->and((string) $client->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('next');
});

it('never ends a stream whose body outruns its size', function (Closure $request, string $problem, array $resets): void {
    $server = h2Clear([Reply::h2(H2::settings([4 => 1_048_576]) . H2::windowUpdate(0, 1_048_576))]);

    expect(fn() => h2c(timeout: 5)->sendRequest($request($server->uri())))->toThrow(RequestError::class, $problem)
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, count($resets))))->toBe($resets)
        ->and(array_filter($server->frames()[0] ?? [], static fn(Frame $frame): bool => $frame->stream === 1 && $frame->type !== FrameType::RstStream && $frame->has(Frame::END_STREAM)))->toBe([]);
})->with([
    'Content-Length within the first read' => [fn(string $uri): Request => new Request('POST', $uri, ['Content-Length' => '3'], new UnsizedStream('hello')), 'longer than its Content-Length of 3 bytes', []],
    'Content-Length 0' => [fn(string $uri): Request => new Request('POST', $uri, ['Content-Length' => '0'], new UnsizedStream('hello')), 'longer than its Content-Length of 0 bytes', []],
    'getSize() within the first reads' => [fn(string $uri): Request => new Request('POST', $uri, [], new UnsizedStream(str_repeat('x', 150_000), 100_000)), 'longer than the 100000 bytes its getSize() reported', []],
    'getSize() after data went out' => [fn(string $uri): Request => new Request('POST', $uri, [], new UnsizedStream(str_repeat('x', 300_000), 200_000)), 'longer than the 200000 bytes its getSize() reported', [ErrorCode::Cancel]],
]);

it('reports a request body it cannot read over HTTP/2', function (int $failAt, array $resets): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(3, 200, [], 'next'))]);
    $client = h2c();
    $body = new class ($failAt) implements StreamInterface {
        private int $reads = 0;

        public function __construct(private readonly int $failAt) {}

        public function __toString(): string
        {
            return '';
        }
        public function close(): void {}
        public function detach()
        {
            return null;
        }
        public function getSize(): ?int
        {
            return null;
        }
        public function tell(): int
        {
            return 0;
        }
        public function eof(): bool
        {
            return false;
        }
        public function isSeekable(): bool
        {
            return false;
        }
        public function seek(int $offset, int $whence = SEEK_SET): void {}
        public function rewind(): void {}
        public function isWritable(): bool
        {
            return false;
        }
        public function write(string $string): int
        {
            return 0;
        }
        public function isReadable(): bool
        {
            return true;
        }
        public function read(int $length): string
        {
            if (++$this->reads >= $this->failAt) {
                throw new RuntimeException('disk gone');
            }

            return 'part';
        }
        public function getContents(): string
        {
            return '';
        }
        public function getMetadata(?string $key = null): mixed
        {
            return null;
        }
    };

    expect(fn() => $client->sendRequest(new Request('POST', $server->uri(), [], $body)))->toThrow(RequestError::class, 'disk gone')
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, count($resets))))->toBe($resets);
})->with([
    'before any byte' => [1, []],
    'after the first chunk' => [3, [ErrorCode::Cancel]],
]);

it('cancels the stream when the response body cannot be stored', function (bool $atOpen): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'hello'))]);
    $factory = new class ($atOpen) implements StreamFactoryInterface {
        public function __construct(private readonly bool $atOpen) {}

        public function createStream(string $content = ''): StreamInterface
        {
            return new HttpFactory()->createStream($content);
        }
        public function createStreamFromResource($resource): StreamInterface
        {
            return new HttpFactory()->createStreamFromResource($resource);
        }
        public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
        {
            if ($this->atOpen) {
                throw new RuntimeException('no temp');
            }

            return new HttpFactory()->createStreamFromFile('php://memory', 'rb');
        }
    };

    expect(fn() => h2c(streamFactory: $factory)->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, 'could not be stored')
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::Cancel]);
})->with(['at open' => [true], 'at write' => [false]]);

it('cancels the stream and lets an error that is not about storing the body leave as it is', function (bool $atOpen): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'hello'))]);
    $error = new TypeError('Argument #1 must be of type string, int given, called in /srv/app/vendor/acme/Stream.php on line 9');
    $factory = new FailingStreams(static fn(): BrokenStream => $atOpen ? throw $error : new BrokenStream('', ['write'], $error));
    $caught = null;

    try {
        h2c(streamFactory: $factory)->sendRequest(new Request('GET', $server->uri()));
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBe($error)
        ->and(array_map(Frames::parseRst(...), sentOfType($server, FrameType::RstStream, 1)))->toBe([ErrorCode::Cancel]);
})->with(['at open' => [true], 'at write' => [false]]);

it('reports a body it cannot rewind once stored', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200))]);
    $factory = new class implements StreamFactoryInterface {
        public function createStream(string $content = ''): StreamInterface
        {
            return new HttpFactory()->createStream($content);
        }
        public function createStreamFromResource($resource): StreamInterface
        {
            return new HttpFactory()->createStreamFromResource($resource);
        }
        public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
        {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

            return new HttpFactory()->createStreamFromResource($pair === false ? throw new RuntimeException('no socket pair') : $pair[0]);
        }
    };

    expect(fn() => h2c(streamFactory: $factory)->sendRequest(new Request('HEAD', $server->uri())))->toThrow(ResponseError::class, 'could not be stored');

    gc_collect_cycles();

    expect(sentOfType($server->awaitEnd(), FrameType::RstStream))->toBe([]);
});

it('stops sending the body once the response is complete', function (): void {
    $server = h2Clear([Reply::h2(H2::settings([4 => 10])), Reply::h2(H2::response(1, 200)), Reply::h2(H2::response(3, 413, [], 'too big'))->afterData(10)]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));
    $response = $client->sendRequest(new Request('POST', $server->uri(), [], str_repeat('p', 70_000)));

    expect($response->getStatusCode())->toBe(413)
        ->and((string) $response->getBody())->toBe('too big')
        ->and(array_map(static fn(Frame $frame): array => [$frame->stream, Frames::parseRst($frame)], sentOfType($server, FrameType::RstStream, 1)))->toBe([[3, ErrorCode::Cancel]]);
});

it('reports a connection closed before the response is complete', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [':status' => '200']))->thenClose()]);

    try {
        h2c()->sendRequest(new Request('GET', $server->uri()));
        $this->fail('no error');
    } catch (NetworkError $error) {
        expect($error->failure)->toBe(NetworkFailure::Closed)->and($error->getMessage())->toContain('before the response was complete');
    }
});

it('sends user info as Basic credentials over HTTP/2', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200))]);
    h2c()->sendRequest(new Request('GET', 'http://user:p%40ss@127.0.0.1:' . $server->port() . '/'));

    expect($server->requests()[0][0]['fields'])->toContain(['authorization', 'Basic ' . base64_encode('user:p@ss')]);
});

it('reads a header block spread over CONTINUATION frames', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [':status' => '200', 'x-big' => str_repeat('~', 59_000)], true))]);
    $response = h2c()->sendRequest(new Request('GET', $server->uri()));

    expect(strlen($response->getHeaderLine('x-big')))->toBe(59_000);
});

it('closes the connection on a header block past 64 KiB', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [':status' => '200', 'x-big' => str_repeat('~', 70_000)], true))]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, '65536')
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], sentOfType($server->awaitEnd(), FrameType::Goaway)))->toBe([ErrorCode::EnhanceYourCalm]);
});

it('keeps the header table in step after refusing a response with too many fields', function (): void {
    $fields = [[':status', '200']];

    for ($i = 1; $i <= 201; ++$i) {
        $fields[] = ['x-f' . $i, 'v'];
    }

    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, $fields, true)), Reply::h2(H2::encode(new Frame(FrameType::Headers, Frame::END_HEADERS | Frame::END_STREAM, 3, "\x88\xbe")))]);
    $client = h2c();

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/many'))))->toThrow(ResponseError::class, '200 header fields')
        ->and($client->sendRequest(new Request('GET', $server->uri('/after')))->getHeaderLine('x-f201'))->toBe('v');
});

it('answers PING', function (): void {
    $server = h2Clear([Reply::h2(H2::settings() . H2::settingsAck() . H2::ping('abcdefgh')), Reply::h2(H2::response(1, 200, [], 'ok'))]);
    h2c()->sendRequest(new Request('GET', $server->uri()));
    $pings = sentOfType($server, FrameType::Ping, 1);

    expect($pings)->toHaveCount(1)->and($pings[0]->payload)->toBe('abcdefgh')->and($pings[0]->has(Frame::ACK))->toBeTrue();
});

it('acknowledges the server settings', function (): void {
    $server = h2Clear([Reply::h2(H2::settings([3 => 50])), Reply::h2(H2::response(1, 200, [], 'ok'))]);
    h2c()->sendRequest(new Request('GET', $server->uri()));

    expect(array_map(static fn(Frame $frame): bool => $frame->has(Frame::ACK), sentOfType($server, FrameType::Settings, 2)))->toBe([false, true]);
});

it('closes the connection when the server breaks the protocol', function (string $frames, ErrorCode $code): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2($frames)]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class)
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], sentOfType($server->awaitEnd(), FrameType::Goaway)))->toBe([$code]);
})->with([
    'ENABLE_PUSH of 2' => [fn(): string => H2::settings([2 => 2]), ErrorCode::ProtocolError],
    'MAX_FRAME_SIZE below 16384' => [fn(): string => H2::settings([5 => 100]), ErrorCode::ProtocolError],
    'MAX_FRAME_SIZE above 2^24 - 1' => [fn(): string => H2::settings([5 => 16_777_216]), ErrorCode::ProtocolError],
    'INITIAL_WINDOW_SIZE above 2^31 - 1' => [fn(): string => H2::settings([4 => 0x80000000]), ErrorCode::FlowControlError],
    'a PUSH_PROMISE' => [fn(): string => H2::encode(new Frame(FrameType::PushPromise, Frame::END_HEADERS, 1, "\x00\x00\x00\x02\x88")), ErrorCode::ProtocolError],
    'a WINDOW_UPDATE of 0 on the connection' => [fn(): string => H2::windowUpdate(0, 0), ErrorCode::ProtocolError],
    'an HPACK block that does not decode' => [fn(): string => H2::encode(new Frame(FrameType::Headers, Frame::END_HEADERS | Frame::END_STREAM, 1, "\x80")), ErrorCode::CompressionError],
    'a frame on a stream never opened' => [fn(): string => H2::response(9, 200), ErrorCode::ProtocolError],
    'a frame between HEADERS and CONTINUATION' => [fn(): string => H2::encode(new Frame(FrameType::Headers, 0, 1, "\x88")) . H2::ping('12345678'), ErrorCode::ProtocolError],
    'CONTINUATION without a header block' => [fn(): string => H2::encode(new Frame(FrameType::Continuation, Frame::END_HEADERS, 1, "\x88")), ErrorCode::ProtocolError],
    'more than 100 PINGs in a second' => [fn(): string => str_repeat(H2::ping('12345678'), 101), ErrorCode::EnhanceYourCalm],
    'a connection window past 2^31 - 1' => [fn(): string => H2::windowUpdate(0, 0x7fffffff), ErrorCode::FlowControlError],
    'a frame larger than 16384 after the server raised its own MAX_FRAME_SIZE' => [fn(): string => H2::settings([5 => 20_000]) . H2::headers(1, [':status' => '200']) . H2::encode(Frames::data(1, str_repeat('x', 16_385), true)), ErrorCode::FrameSizeError],
    'a frame larger than 16384' => [fn(): string => H2::encode(Frames::data(1, str_repeat('x', 16_385), true)), ErrorCode::FrameSizeError],
]);

it('refuses transfer codings HTTP/2 cannot carry', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::response(1, 200, [], 'ok'))]);
    $client = h2c();

    expect(fn() => $client->sendRequest(new Request('POST', $server->uri(), ['Transfer-Encoding' => 'gzip, chunked'], 'x')))->toThrow(RequestError::class, 'the Transfer-Encoding "gzip, chunked" cannot be sent over HTTP/2')
        ->and((string) $client->sendRequest(new Request('POST', $server->uri(), ['Transfer-Encoding' => 'chunked'], 'abc'))->getBody())->toBe('ok')
        ->and($server->requests()[0][0]['data'])->toBe('abc');
});

it('stops sending the body of a stream the server resets', function (): void {
    $server = h2Clear([Reply::h2(H2::settings([4 => 10])), Reply::h2(H2::response(1, 200)), Reply::h2(H2::rst(3, ErrorCode::InternalError))->afterData(10)]);
    $client = h2c();
    $client->sendRequest(new Request('GET', $server->uri()));
    $post = fn() => $client->sendRequest(new Request('POST', $server->uri(), [], str_repeat('p', 25)));

    expect($post)->toThrow(NetworkError::class, 'INTERNAL_ERROR');

    unset($client, $post);
    gc_collect_cycles();

    expect(array_map(static fn(Frame $frame): int => strlen($frame->payload), sentOfType($server->awaitEnd(), FrameType::Data)))->toBe([10])
        ->and(sentOfType($server, FrameType::RstStream))->toBe([]);
});

function continued(int $frames): string
{
    $bytes = H2::encode(new Frame(FrameType::Headers, Frame::END_STREAM, 1, ''));

    for ($i = 1; $i < $frames; ++$i) {
        $bytes .= H2::encode(new Frame(FrameType::Continuation, 0, 1, ''));
    }

    return $bytes . H2::encode(new Frame(FrameType::Continuation, Frame::END_HEADERS, 1, "\x88"));
}

it('reads a header block split over 32 CONTINUATION frames', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(continued(32))]);

    expect(h2c()->sendRequest(new Request('GET', $server->uri()))->getStatusCode())->toBe(200);
});

it('closes the connection on a 33rd CONTINUATION frame', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(continued(33))]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, '32 CONTINUATION')
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], sentOfType($server->awaitEnd(), FrameType::Goaway)))->toBe([ErrorCode::EnhanceYourCalm]);
});

it('closes the connection when the server sends more than 100 malformed frames in a second', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(str_repeat(H2::encode(new Frame(FrameType::Priority, 0, 1, 'xx')), 101) . H2::response(1, 200))]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class)
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], sentOfType($server->awaitEnd(), FrameType::Goaway)))->toBe([ErrorCode::EnhanceYourCalm]);
});

it('closes the connection when a settings change raises a stream window above 2^31 - 1', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::windowUpdate(1, 0x7fffffff - 65_535) . H2::settings([4 => 65_536]))]);

    expect(fn() => h2c()->sendRequest(new Request('GET', $server->uri())))->toThrow(ResponseError::class, '2^31 - 1')
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], sentOfType($server->awaitEnd(), FrameType::Goaway)))->toBe([ErrorCode::FlowControlError]);
});

it('closes the connection when the server keeps sending DATA on a cancelled stream past its window', function (): void {
    $server = h2Clear([Reply::h2(H2::settings()), Reply::h2(H2::headers(1, [[':status', '200']]) . H2::data(1, str_repeat('d', 4_194_304 + 65_536)))]);
    $client = h2c(maxBodySize: 10);

    expect(fn() => $client->sendRequest(new Request('GET', $server->uri('/big'))))->toThrow(ResponseError::class, 'maxBodySize')
        ->and(fn() => $client->sendRequest(new Request('GET', $server->uri('/next'))))->toThrow(ResponseError::class, 'window')
        ->and(array_map(static fn(Frame $frame): ErrorCode|int => Frames::parseGoaway($frame)[1], sentOfType($server->awaitEnd(), FrameType::Goaway)))->toBe([ErrorCode::FlowControlError]);
});
