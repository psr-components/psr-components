<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use PsrComponents\Http\Client\Internal\Http3\FrameReader;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Tests\Support\Quic\ServerStreams;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use WeakMap;

final class H3App
{
    public const array SETTINGS = [0x06 => 65_536];

    private const int MAX_PAYLOAD = 1 << 30;

    /** @var WeakMap<TestServer, int> */
    private WeakMap $connections;

    private int $count = 0;

    /** @var array<int, int> */
    private array $control = [];

    /** @var array<int, int> */
    private array $controlsSeen = [];

    /** @var array<int, array<int, int>> */
    private array $offsets = [];

    /** @var array<int, array<int, FrameReader>> */
    private array $readers = [];

    /** @var array<int, array<int, string>> */
    private array $bodies = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $assigned = [];

    /** @var array<int, array<int, true>> */
    private array $resets = [];

    /** @var array<int, array<int, true>> */
    private array $done = [];

    /** @var array<int, array<int, array{?int, string}>> */
    private array $unis = [];

    /** @var list<array{TestServer, int, int, array<string, mixed>, int}> */
    private array $pending = [];

    /** @var array<int, true> */
    private array $forgetting = [];

    /** @var array<int, array<string, true>> */
    private array $signals = [];

    /**
     * @param list<array<string, mixed>> $replies
     */
    public function __construct(private array $replies, private readonly string $log, private readonly string $preface, private readonly ?string $directory = null)
    {
        $this->connections = new WeakMap();
    }

    public function serve(TestServer $server, int $now): ?int
    {
        if ($server->complete && $server->app !== null && $server->close === null && !$server->silent) {
            if (!isset($this->connections[$server])) {
                $this->connections[$server] = $this->count++;
                $this->record(['accepted' => $this->connections[$server]]);
            }

            $connection = $this->connections[$server];
            $this->control[$connection] ??= $server->openUnidirectional("\x00" . $this->preface, $now, false);
            $streams = $server->streams();
            $this->events($connection, $streams);

            foreach ($streams->data as $id => $bytes) {
                $new = substr($bytes, $this->offsets[$connection][$id] ?? 0);
                $this->offsets[$connection][$id] = \strlen($bytes);
                $finished = isset($streams->finished[$id]);

                if (($id & 3) === 0) {
                    $this->request($server, $connection, $id, $new, $finished, $now);
                } elseif (($id & 3) === 2) {
                    $this->uni($connection, $id, $new);
                }
            }
        }

        $this->answer($now);

        return $this->pending === [] ? null : min(array_column($this->pending, 4));
    }

    private function events(int $connection, ServerStreams $streams): void
    {
        foreach (\array_slice($streams->controls, $this->controlsSeen[$connection] ?? 0) as $frame) {
            if ($frame instanceof ResetStream) {
                $this->resets[$connection][$frame->streamId] = true;
                $this->signal($connection, ['RESET_STREAM', $frame->streamId, $frame->errorCode]);
            } elseif ($frame instanceof StopSending) {
                $this->signal($connection, ['STOP_SENDING', $frame->streamId, $frame->errorCode]);
            }
        }

        $this->controlsSeen[$connection] = \count($streams->controls);
    }

    /** @param array{string, int, int} $event */
    private function signal(int $connection, array $event): void
    {
        $key = implode(':', $event);

        if (!isset($this->signals[$connection][$key])) {
            $this->signals[$connection][$key] = true;
            $this->record(['event' => $event]);
        }
    }

    private function request(TestServer $server, int $connection, int $id, string $bytes, bool $finished, int $now): void
    {
        if (isset($this->forgetting[$connection]) && !isset($this->readers[$connection][$id])) {
            $server->forget();

            return;
        }

        if (!isset($this->readers[$connection][$id])) {
            $this->readers[$connection][$id] = new FrameReader(self::MAX_PAYLOAD);
            $this->bodies[$connection][$id] = '';
            $this->record(['connection' => $connection, 'stream' => $id]);
        }

        $reader = $this->readers[$connection][$id];
        $reader->push($bytes);
        $data = '';

        while (($frame = $reader->next()) !== null) {
            if ($frame->type === FrameType::DATA) {
                $data .= $frame->payload;
            } elseif ($frame->type === FrameType::HEADERS && !isset($this->assigned[$connection][$id])) {
                $fields = new Decoder(self::MAX_PAYLOAD, self::MAX_PAYLOAD)->decode($frame->payload) ?? [];
                $this->record(['connection' => $connection, 'stream' => $id, 'fields' => array_map(static fn(array $field): array => [base64_encode($field[0]), base64_encode($field[1])], $fields)]);
                $reply = $this->directory === null ? array_shift($this->replies) ?? ['kind' => 'none'] : $this->file($fields);
                $this->assigned[$connection][$id] = $reply;

                if ($reply['early'] ?? false) {
                    $this->schedule($server, $connection, $id, $reply, $now);
                }
            }
        }

        if ($data !== '') {
            $this->bodies[$connection][$id] .= $data;
            $this->record(['connection' => $connection, 'stream' => $id, 'data' => base64_encode($data)]);
        }

        if (!$finished || isset($this->done[$connection][$id]) || isset($this->resets[$connection][$id])) {
            return;
        }

        $this->done[$connection][$id] = true;
        $this->record(['connection' => $connection, 'stream' => $id, 'ended' => true]);
        $reply = $this->assigned[$connection][$id] ?? null;

        if ($reply !== null && !($reply['early'] ?? false)) {
            $this->schedule($server, $connection, $id, $reply, $now);
        }
    }

    /**
     * @param list<array{string, string}> $fields
     * @return array<string, mixed>
     */
    private function file(array $fields): array
    {
        $path = '';

        foreach ($fields as [$name, $value]) {
            if ($name === ':path') {
                $path = $value;
            }
        }

        if (str_starts_with($path, '/stall')) {
            return H3Reply::silent()->toArray();
        }

        $file = (string) $this->directory . $path;
        return ($path === '' || str_contains($path, '..') || !is_file($file) ? H3Reply::response(404, [], 'not here') : H3Reply::response(200, [], (string) file_get_contents($file)))->toArray();
    }

    private function uni(int $connection, int $id, string $bytes): void
    {
        [$type, $buffer] = $this->unis[$connection][$id] ?? [null, ''];

        if ($type === null) {
            $buffer .= $bytes;
            $offset = 0;
            $type = VarInt::read($buffer, $offset);
            $bytes = substr($buffer, $offset);
        }

        $this->unis[$connection][$id] = [$type, $type === null ? $buffer : ''];

        if ($type === 0x00) {
            $this->controlFrames($this->readers[$connection][$id] ??= new FrameReader(self::MAX_PAYLOAD), $bytes);
        }
    }

    private function controlFrames(FrameReader $reader, string $bytes): void
    {
        $reader->push($bytes);

        while (($frame = $reader->next()) !== null) {
            if ($frame->type === FrameType::SETTINGS) {
                $this->record(['settings' => Frames::parseSettings($frame->payload)]);
            }
        }
    }

    /** @param array<string, mixed> $reply */
    private function schedule(TestServer $server, int $connection, int $id, array $reply, int $now): void
    {
        $this->pending[] = [$server, $connection, $id, $reply, $now + (int) ($reply['delay'] ?? 0) * 1_000];
    }

    private function answer(int $now): void
    {
        foreach ($this->pending as $index => [$server, $connection, $id, $reply, $at]) {
            if ($at > $now) {
                continue;
            }

            unset($this->pending[$index]);

            if ($server->close === null && !$server->silent) {
                $this->perform($server, $connection, $id, $reply, $now);
            }
        }

        $this->pending = array_values($this->pending);
    }

    /** @param array<string, mixed> $reply */
    private function perform(TestServer $server, int $connection, int $id, array $reply, int $now): void
    {
        if ($reply['kind'] === 'close') {
            $server->shutdown(new ConnectionClose(true, $reply['close'], 0, ''), $now);

            return;
        }

        if ($reply['kind'] === 'none') {
            return;
        }

        if ($reply['kind'] === 'write') {
            $server->write($id, (string) base64_decode($reply['bytes'], true), false, $now);

            return;
        }

        $control = $this->control[$connection];

        if ($reply['control'] !== '' || $reply['endControl']) {
            $server->write($control, (string) base64_decode($reply['control'], true), $reply['endControl'], $now);
        }

        if ($reply['stopControl'] !== null) {
            $this->stop($server, 2, $reply['stopControl'], $now);
        }

        foreach ($reply['unis'] as [$type, $bytes, $fin]) {
            $server->openUnidirectional(VarInt::encode($type) . base64_decode($bytes, true), $now, $fin);
        }

        foreach ($reply['pieces'] as [$head, $tail, $after]) {
            $uni = $server->openUnidirectional((string) base64_decode($head, true), $now, false);
            $this->pending[] = [$server, $connection, $uni, ['kind' => 'write', 'bytes' => $tail], $now + $after * 1_000];
        }

        match ($reply['kind']) {
            'response' => $server->write($id, H3::headers([[':status', (string) $reply['status']], ...array_map(static fn(array $field): array => [(string) base64_decode($field[0], true), (string) base64_decode($field[1], true)], $reply['headers'])]) . ($reply['bytes'] === '' ? '' : H3::data((string) base64_decode($reply['bytes'], true))), true, $now),
            'raw' => $server->write($id, (string) base64_decode($reply['bytes'], true), $reply['fin'], $now),
            'reset' => $server->resetStream($id, $reply['code'], $now),
            'stop' => $this->stop($server, $id, $reply['code'], $now),
            'echo' => $server->write($id, H3::headers([[':status', '200']]) . ($this->bodies[$connection][$id] === '' ? '' : H3::data($this->bodies[$connection][$id])), true, $now),
            default => null,
        };

        if ($reply['stopAfter'] !== null) {
            $this->stop($server, $id, $reply['stopAfter'], $now);
        }

        if ($reply['later'] !== null) {
            $this->pending[] = [$server, $connection, $id, $reply['later'], $now + (int) $reply['laterAfter'] * 1_000];
        }

        if ($reply['goaway'] !== null) {
            $server->write($control, Frames::encode(FrameType::GOAWAY, VarInt::encode($reply['goaway'])), false, $now);
        }

        if ($reply['forget'] === 'acked') {
            $server->forgetOnceAcked();
        } elseif ($reply['forget'] === 'next') {
            $this->forgetting[$connection] = true;
        } elseif ($reply['forget'] === 'now') {
            $server->forget();
        } elseif ($reply['forget'] === 'silent') {
            $server->silenceOnceAcked();
        }

        if ($reply['close'] !== null && $reply['closeAfter'] > 0) {
            $this->pending[] = [$server, $connection, $id, ['kind' => 'close', 'close' => $reply['close']], $now + (int) $reply['closeAfter'] * 1_000];
        } elseif ($reply['close'] !== null) {
            $server->shutdown(new ConnectionClose(true, $reply['close'], 0, ''), $now);
        }
    }

    private function stop(TestServer $server, int $id, int $code, int $now): void
    {
        if ($server->streams()->streams->receive($id) !== null) {
            $server->stopStream($id, $code, $now);
        }
    }

    /** @param array<string, mixed> $entry */
    private function record(array $entry): void
    {
        file_put_contents($this->log, json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
}
