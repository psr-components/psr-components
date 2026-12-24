<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class H3Server
{
    /** @var list<self> */
    private static array $running = [];

    private const float START_SECONDS = 10.0;

    /** @var resource */
    private $process;

    private bool $stopped = false;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct($process, private readonly array $pipes, private readonly int $port, private readonly string $script, private readonly string $log)
    {
        $this->process = $process;
    }

    /** @param list<H3Reply> $replies */
    public static function start(array $replies, int $maxStreams = 100, ?string $control = null, int $idleTimeoutMs = 0, float $startSeconds = self::START_SECONDS, string $program = __DIR__ . '/server.php', int $port = 0, bool $trusted = true, int $handshakeDelayMs = 0, bool $stallHandshake = false, bool $blackHole = false, ?string $documents = null, ?int $retryCookie = null, ?int $window = null): self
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
            'control' => base64_encode($control ?? Frames::settings(H3App::SETTINGS)),
            'authority' => Certificates::authority(),
            'idleTimeoutMs' => $idleTimeoutMs,
            'port' => $port,
            'trusted' => $trusted,
            'handshakeDelayMs' => $handshakeDelayMs,
            'stallHandshake' => $stallHandshake,
            'blackHole' => $blackHole,
            'documents' => $documents,
            'retryCookie' => $retryCookie,
            'window' => $window,
        ], JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, $program, $script, $log], [1 => ['pipe', 'w'], 2 => ['file', $directory . '/h3-server-errors.log', 'a']], $pipes);

        if ($process === false) {
            throw new RuntimeException('The HTTP/3 test server did not start.');
        }

        $read = [$pipes[1]];
        $write = null;
        $except = null;
        $timedOut = stream_select($read, $write, $except, (int) $startSeconds, (int) round(fmod($startSeconds, 1.0) * 1e6)) !== 1;
        $port = $timedOut ? 0 : (int) fgets($pipes[1]);

        if ($port === 0) {
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
            array_map(unlink(...), [$script, $log]);

            throw new RuntimeException(\sprintf('The HTTP/3 test server did not report a port%s; see %s/h3-server-errors.log.', $timedOut ? ' within ' . $startSeconds . ' seconds' : '', $directory));
        }

        $server = new self($process, $pipes, $port, $script, $log);
        self::$running[] = $server;

        return $server;
    }

    public static function closedPort(): int
    {
        return UdpServer::closedPort();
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

    public function connections(): int
    {
        return \count(array_filter($this->entries(), static fn(array $entry): bool => isset($entry['accepted'])));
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
        array_map(fclose(...), $this->pipes);
        proc_terminate($this->process);
        proc_close($this->process);
        array_map(unlink(...), [$this->script, $this->log]);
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
