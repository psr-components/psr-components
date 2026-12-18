<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use RuntimeException;

final class Nghttpd
{
    /** @var list<self> */
    private static array $running = [];

    /** @param resource $process */
    private function __construct(private $process, private readonly int $port, private readonly string $docroot, private readonly bool $tls) {}

    public static function path(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . '/nghttpd')) {
                return $directory . '/nghttpd';
            }
        }

        return null;
    }

    /** @param array<string, string> $files */
    public static function start(bool $tls, array $files = []): self
    {
        $binary = self::path() ?? throw new RuntimeException('nghttpd is not on PATH. Install nghttp2 to run it.');
        $docroot = sys_get_temp_dir() . '/psr-components-nghttpd-' . bin2hex(random_bytes(6));
        mkdir($docroot, 0o700, true);

        foreach ($files as $name => $content) {
            file_put_contents($docroot . '/' . $name, $content);
        }

        $port = self::freePort();
        $command = [$binary, '--echo-upload', '--address=127.0.0.1', '--htdocs=' . $docroot];

        if ($tls) {
            $authority = Certificates::authority();
            array_push($command, (string) $port, $authority['keyFile'], $authority['certFile']);
        } else {
            array_push($command, '--no-tls', (string) $port);
        }

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('nghttpd did not start.');
        }

        $server = new self($process, $port, $docroot, $tls);

        if (self::$running === []) {
            register_shutdown_function(self::stopAll(...));
        }

        self::$running[] = $server;
        $deadline = microtime(true) + 5;
        set_error_handler(static fn(): bool => true);

        try {
            while (($socket = stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.1)) === false) {
                if (microtime(true) > $deadline) {
                    $server->stop();

                    throw new RuntimeException('nghttpd did not listen within 5 seconds.');
                }

                usleep(20_000);
            }
        } finally {
            restore_error_handler();
        }

        fclose($socket);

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
        return ($this->tls ? 'https://localhost:' : 'http://127.0.0.1:') . $this->port . $path;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        foreach (glob($this->docroot . '/*') ?: [] as $path) {
            unlink($path);
        }

        if (is_dir($this->docroot)) {
            rmdir($this->docroot);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port.');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) strrchr($name, ':'), 1);
    }
}
