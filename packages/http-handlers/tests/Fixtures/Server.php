<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use RuntimeException;

final class Server
{
    /** @var resource */
    private $process;

    private function __construct(public readonly int $port, mixed $process)
    {
        if (!\is_resource($process)) {
            throw new RuntimeException('Could not start php -S.');
        }

        $this->process = $process;
    }

    /**
     * @param list<string> $options
     */
    public static function start(string $root, array $options = []): self
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');

        if ($probe === false) {
            throw new RuntimeException('No free port.');
        }

        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $command = [PHP_BINARY, ...$options, '-S', '127.0.0.1:' . $port, '-t', $root];
        $server = new self($port, proc_open($command, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes));

        set_error_handler(static fn(): bool => true);

        try {
            for ($attempt = 0; $attempt < 200; $attempt++) {
                $socket = stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.05);

                if ($socket !== false) {
                    fclose($socket);

                    return $server;
                }

                usleep(10_000);
            }
        } finally {
            restore_error_handler();
        }

        $server->stop();

        throw new RuntimeException('php -S did not start on port ' . $port . '.');
    }

    /**
     * @return array{status: string, headers: list<string>, body: string}
     */
    public function get(string $path): array
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port, timeout: 5);

        if ($socket === false) {
            throw new RuntimeException('Could not connect.');
        }

        fwrite($socket, "GET {$path} HTTP/1.0\r\nHost: localhost\r\n\r\n");
        $raw = (string) stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
        $lines = explode("\r\n", $head);

        return ['status' => array_shift($lines), 'headers' => $lines, 'body' => $body];
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
