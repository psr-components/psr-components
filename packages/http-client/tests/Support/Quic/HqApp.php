<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use WeakMap;

final class HqApp
{
    public const int NOT_FOUND = 0x10;

    private const int CHUNK = 65_536;

    /** @var WeakMap<TestServer, int> */
    private WeakMap $connections;

    private int $count = 0;

    /** @var array<int, array<int, true>> */
    private array $answered = [];

    /** @var array<int, array<int, array{string, int}>> */
    private array $sending = [];

    /** @var array<int, int> */
    private array $keyUpdates = [];

    /** @var array<int, int> */
    private array $controlsSeen = [];

    public function __construct(private readonly string $directory, private readonly string $log)
    {
        $this->connections = new WeakMap();
    }

    public function serve(TestServer $server, int $now): ?int
    {
        if (!$server->complete || $server->app === null || $server->close !== null || $server->silent) {
            return null;
        }

        if (!isset($this->connections[$server])) {
            $this->connections[$server] = $this->count++;
            $this->record(['accepted' => $this->connections[$server], 'suites' => $server->tls->offeredSuites]);
        }

        $connection = $this->connections[$server];
        $streams = $server->streams();

        foreach (\array_slice($streams->controls, $this->controlsSeen[$connection] ?? 0) as $frame) {
            if ($frame instanceof StopSending) {
                unset($this->sending[$connection][$frame->streamId]);
                $this->record(['connection' => $connection, 'stopSending' => $frame->streamId, 'code' => $frame->errorCode]);
            }
        }

        $this->controlsSeen[$connection] = \count($streams->controls);

        foreach ($streams->finished as $id => $_) {
            if (($id & 3) === 0 && !isset($this->answered[$connection][$id])) {
                $this->answered[$connection][$id] = true;
                $this->answer($server, $connection, $id, $streams->data[$id] ?? '', $now);
            }
        }

        foreach ($this->sending[$connection] ?? [] as $id => [$body, $offset]) {
            if ($offset > 0 && ($streams->sentTo[$id] ?? -1) < $offset) {
                continue;
            }

            if ($offset >= \strlen($body)) {
                unset($this->sending[$connection][$id]);
                $this->record(['connection' => $connection, 'sent' => $id]);

                continue;
            }

            $chunk = substr($body, $offset, self::CHUNK);
            $this->sending[$connection][$id][1] = $offset + \strlen($chunk);
            $server->write($id, $chunk, $offset + \strlen($chunk) >= \strlen($body), $now);
        }

        $updates = $server->keys()->responses;

        if ($updates !== ($this->keyUpdates[$connection] ?? 0)) {
            $this->keyUpdates[$connection] = $updates;
            $this->record(['connection' => $connection, 'keyUpdates' => $updates]);
        }

        return null;
    }

    private function answer(TestServer $server, int $connection, int $id, string $request, int $now): void
    {
        $path = preg_match('#^GET (/[^\r\n]*)\r\n$#', $request, $match) === 1 ? $match[1] : '';
        $file = $this->directory . $path;
        $this->record(['connection' => $connection, 'request' => $id, 'path' => $path]);

        if (str_starts_with($path, '/stall')) {
            return;
        }

        if ($path === '' || str_contains($path, '..') || !is_file($file)) {
            $server->resetStream($id, self::NOT_FOUND, $now);
            $this->record(['connection' => $connection, 'reset' => $id]);

            return;
        }

        $this->sending[$connection][$id] = [(string) file_get_contents($file), 0];
    }

    /** @param array<string, mixed> $entry */
    private function record(array $entry): void
    {
        file_put_contents($this->log, json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
}
