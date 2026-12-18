<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;

afterEach(fn() => TestServer::stopAll());

function readFrames($socket, int $count): array
{
    $codec = new Frames();
    $buffer = '';
    $offset = 0;
    $frames = [];
    $until = microtime(true) + 2;

    while (count($frames) < $count && microtime(true) < $until) {
        $buffer .= (string) fread($socket, 65_536);

        while (($frame = $codec->decode($buffer, $offset, 16_384)) instanceof Frame) {
            $frames[] = $frame;
        }

        usleep(5_000);
    }

    return $frames;
}

it('plays an HTTP/2 script to a client that sent the preface', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings([3 => 10])),
        Reply::h2(H2::response(1, 200, ['content-type' => 'text/plain'], 'hi')),
    ]]);
    $socket = stream_socket_client('tcp://127.0.0.1:' . $server->port());
    $codec = new Frames();
    fwrite($socket, H2::PREFACE . $codec->encode(Frames::settings([2 => 0])));
    fwrite($socket, implode('', array_map($codec->encode(...), Frames::headers(1, new Hpack()->encode([[':method', 'GET'], [':scheme', 'http'], [':authority', 'x'], [':path', '/a']]), true, 16_384))));
    stream_set_blocking($socket, false);
    $frames = readFrames($socket, 3);
    $decoded = $frames[1]->type === FrameType::Headers ? new Hpack()->decode($frames[1]->payload) : null;

    expect(array_map(static fn(Frame $frame): ?FrameType => $frame->type, $frames))->toBe([FrameType::Settings, FrameType::Headers, FrameType::Data])
        ->and(Frames::parseSettings($frames[0]))->toBe([3 => 10])
        ->and($decoded)->toBe([[':status', '200'], ['content-type', 'text/plain']])
        ->and($frames[2]->payload)->toBe('hi')
        ->and($frames[2]->has(Frame::END_STREAM))->toBeTrue()
        ->and(array_map(static fn(Frame $frame): ?FrameType => $frame->type, $server->frames()[0]))->toBe([FrameType::Settings, FrameType::Headers])
        ->and($server->requests()[0])->toBe([['stream' => 1, 'fields' => [[':method', 'GET'], [':scheme', 'http'], [':authority', 'x'], [':path', '/a']], 'data' => '']]);
});

it('waits for request body bytes before a reply triggered by data', function (): void {
    $server = TestServer::start([[
        Reply::h2(H2::settings()),
        Reply::h2(H2::windowUpdate(1, 100))->afterData(5),
        Reply::h2(H2::response(1, 204, [], '')),
    ]]);
    $socket = stream_socket_client('tcp://127.0.0.1:' . $server->port());
    $codec = new Frames();
    fwrite($socket, H2::PREFACE . $codec->encode(Frames::settings([])));
    fwrite($socket, implode('', array_map($codec->encode(...), Frames::headers(1, new Hpack()->encode([[':method', 'POST']]), false, 16_384))));
    stream_set_blocking($socket, false);
    $early = readFrames($socket, 2);
    fwrite($socket, $codec->encode(Frames::data(1, 'hello', false)));
    $window = readFrames($socket, 1);
    fwrite($socket, $codec->encode(Frames::data(1, '!', true)));
    $reply = readFrames($socket, 1);

    expect(array_map(static fn(Frame $frame): ?FrameType => $frame->type, $early))->toBe([FrameType::Settings])
        ->and($window[0]->type ?? null)->toBe(FrameType::WindowUpdate)
        ->and($reply[0]->type ?? null)->toBe(FrameType::Headers)
        ->and($server->requests()[0][0]['data'])->toBe('hello!');
});

it('negotiates h2 through ALPN when told to', function (): void {
    $server = TestServer::start([[Reply::h2(H2::settings())]], tls: true, alpn: ['h2', 'http/1.1']);
    $context = stream_context_create(['ssl' => ['cafile' => Certificates::authority()['caFile'], 'peer_name' => 'localhost', 'alpn_protocols' => 'h2,http/1.1']]);
    $socket = stream_socket_client('tls://127.0.0.1:' . $server->port(), $code, $message, 2, STREAM_CLIENT_CONNECT, $context);

    expect(stream_get_meta_data($socket)['crypto']['alpn_protocol'] ?? null)->toBe('h2');
});
