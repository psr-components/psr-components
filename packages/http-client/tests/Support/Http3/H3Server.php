<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class H3Server
{
    /** @var list<self> */
    private static array $running = [];

    /** @var resource */
    private $process;

    private bool $stopped = false;

    /** @param resource $process */
    private function __construct($process, private readonly int $port, private readonly string $log)
    {
        $this->process = $process;
    }

    /** @param list<H3Reply> $replies */
    public static function start(array $replies, int $maxStreams = 100): self
    {
        $directory = sys_get_temp_dir() . '/psr-components-http-client';

        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }

        $script = tempnam($directory, 'h3-script');
        $log = tempnam($directory, 'h3-log');
        file_put_contents($script, json_encode([
            'replies' => array_map(static fn(H3Reply $reply): array => $reply->toArray(), $replies),
            'maxStreams' => $maxStreams,
            'authority' => Certificates::authority(),
        ], JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __DIR__ . '/server.php', $script, $log], [1 => ['pipe', 'w'], 2 => ['file', $directory . '/h3-server-errors.log', 'a']], $pipes);

        if ($process === false) {
            throw new RuntimeException('The HTTP/3 test server did not start.');
        }

        $port = (int) fgets($pipes[1]);

        if ($port === 0) {
            throw new RuntimeException('The HTTP/3 test server did not report a port; see ' . $directory . '/h3-server-errors.log.');
        }

        $server = new self($process, $port, $log);
        self::$running[] = $server;

        return $server;
    }

    public static function stopAll(): void
    {
        foreach (self::$running as $server) {
            $server->stop();
        }

        self::$running = [];
    }

    public function uri(string $path = '/'): string
    {
        return 'https://127.0.0.1:' . $this->port . $path;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function tls(): Tls
    {
        return new Tls(caFile: Certificates::authority()['caFile']);
    }

    /** @return list<array{stream: int, fields: list<array{string, string}>, body: string, ended: bool}> */
    public function requests(): array
    {
        $requests = [];

        foreach ($this->entries() as $entry) {
            if (!isset($entry['stream'])) {
                continue;
            }

            $key = $entry['connection'] . ':' . $entry['stream'];
            $requests[$key] ??= ['stream' => $entry['stream'], 'fields' => [], 'body' => '', 'ended' => false];

            if (isset($entry['fields'])) {
                $requests[$key]['fields'] = array_map(static fn(array $field): array => [base64_decode($field[0], true), base64_decode($field[1], true)], $entry['fields']);
            }

            if (isset($entry['data'])) {
                $requests[$key]['body'] .= base64_decode($entry['data'], true);
            }

            if (isset($entry['ended'])) {
                $requests[$key]['ended'] = true;
            }
        }

        return array_values($requests);
    }

    /** @return array<int, int> */
    public function settings(): array
    {
        foreach ($this->entries() as $entry) {
            if (isset($entry['settings'])) {
                return $entry['settings'];
            }
        }

        return [];
    }

    /** @return list<array{string, int, int}> */
    public function events(): array
    {
        return array_values(array_column(array_filter($this->entries(), static fn(array $entry): bool => isset($entry['event'])), 'event'));
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }

        $this->stopped = true;
        proc_terminate($this->process);
        proc_close($this->process);
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        usleep(20_000);
        $lines = explode("\n", (string) file_get_contents($this->log));
        array_pop($lines);

        return array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }
}
