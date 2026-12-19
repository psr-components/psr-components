<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use RuntimeException;

final class Server
{
    /**
     * @param resource $process
     */
    private function __construct(public readonly int $port, private $process, private readonly string $sessions) {}

    /**
     * @param list<string> $options
     */
    public static function start(string $root, array $options = []): self
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $server = self::launch($root, $options);

            if ($server instanceof self) {
                return $server;
            }
        }

        throw new RuntimeException('php -S did not start after 5 ports.');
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

        foreach (glob($this->sessions . '/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->sessions);
    }

    /**
     * @param list<string> $options
     */
    private static function launch(string $root, array $options): ?self
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');

        if ($probe === false) {
            throw new RuntimeException('No free port.');
        }

        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $sessions = sys_get_temp_dir() . '/psr-components-sessions-' . bin2hex(random_bytes(6));
        mkdir($sessions, 0o700);
        $isolation = ['-d', 'session.save_path=' . $sessions, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'display_errors=0', '-d', 'log_errors=0'];
        $command = [PHP_BINARY, ...$isolation, ...$options, '-S', '127.0.0.1:' . $port, '-t', $root];
        $process = proc_open($command, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);

        if (!\is_resource($process)) {
            throw new RuntimeException('Could not start php -S.');
        }

        $server = new self($port, $process, $sessions);
        set_error_handler(static fn(): bool => true);

        try {
            for ($wait = 0; $wait < 200; $wait++) {
                if (!proc_get_status($process)['running']) {
                    break;
                }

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

        return null;
    }
}
