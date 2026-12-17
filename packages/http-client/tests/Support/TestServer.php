<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use RuntimeException;

final class TestServer
{
    /** @var list<self> */
    private static array $running = [];

    /** @var resource */
    private $process;

    private bool $stopped = false;

    /** @param resource $process */
    private function __construct($process, private readonly int $port, private readonly string $log, private readonly bool $tls)
    {
        $this->process = $process;
    }

    /** @param list<list<Reply>> $connections */
    public static function start(array $connections, bool $tls = false): self
    {
        $directory = sys_get_temp_dir() . '/psr-components-http-client';
        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        $script = tempnam($directory, 'script');
        $log = tempnam($directory, 'log');
        file_put_contents($script, json_encode(array_map(static fn(array $replies): array => array_map(static fn(Reply $reply): array => $reply->toArray(), $replies), $connections), JSON_THROW_ON_ERROR));
        $command = [PHP_BINARY, __DIR__ . '/server.php', $script, $log];

        if ($tls) {
            $authority = Certificates::authority();
            $command[] = $authority['certFile'];
            $command[] = $authority['keyFile'];
            $command[] = $authority['defaultCertFile'];
            $command[] = $authority['defaultKeyFile'];
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $directory . '/server-errors.log', 'a']], $pipes);

        if ($process === false) {
            throw new RuntimeException('The test server did not start.');
        }

        $port = (int) fgets($pipes[1]);

        if ($port === 0) {
            throw new RuntimeException('The test server did not report a port; see ' . $directory . '/server-errors.log.');
        }

        $server = new self($process, $port, $log, $tls);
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

    public static function closedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function uri(string $path = '/'): string
    {
        return ($this->tls ? 'https://localhost:' : 'http://127.0.0.1:') . $this->port . $path;
    }

    public function port(): int
    {
        return $this->port;
    }

    /** @return list<string> */
    public function received(): array
    {
        return array_merge(...$this->connections() ?: [[]]);
    }

    /** @return list<list<string>> */
    public function connections(): array
    {
        usleep(20_000);
        $connections = [];

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $connections[$entry['connection']][] = base64_decode($entry['request'], true);
        }

        ksort($connections);

        return array_values($connections);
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
}
