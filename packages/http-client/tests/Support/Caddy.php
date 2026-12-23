<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use RuntimeException;

final class Caddy
{
    /** @var list<self> */
    private static array $running = [];

    /** @param resource $process */
    private function __construct(private $process, private readonly int $port, private readonly string $directory) {}

    public static function path(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . '/caddy')) {
                return $directory . '/caddy';
            }
        }

        return null;
    }

    /** @param array<string, string> $files */
    public static function start(array $files = []): self
    {
        $binary = self::path() ?? throw new RuntimeException('caddy is not on PATH. Install Caddy to run it.');
        $directory = sys_get_temp_dir() . '/psr-components-caddy-' . bin2hex(random_bytes(6));
        $docroot = $directory . '/www';
        mkdir($docroot, 0o700, true);

        foreach ($files as $name => $content) {
            file_put_contents($docroot . '/' . $name, $content);
        }

        $port = self::freePort();
        $authority = Certificates::authority();
        file_put_contents($directory . '/Caddyfile', implode("\n", [
            '{',
            "\tadmin off",
            "\tpersist_config off",
            "\tauto_https disable_redirects",
            "\tdefault_sni localhost",
            '}',
            '',
            "https://:{$port} {",
            "\ttls {$authority['certFile']} {$authority['keyFile']}",
            "\troot * {$docroot}",
            "\tfile_server",
            '}',
            '',
        ]));

        $process = proc_open(
            [$binary, 'run', '--config', $directory . '/Caddyfile', '--adapter', 'caddyfile'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $directory . '/stderr', 'w']],
            $pipes,
            null,
            ['XDG_DATA_HOME' => $directory . '/data', 'XDG_CONFIG_HOME' => $directory . '/config', 'PATH' => (string) getenv('PATH')],
        );

        if (!is_resource($process)) {
            throw new RuntimeException('caddy did not start.');
        }

        $server = new self($process, $port, $directory);

        if (self::$running === []) {
            register_shutdown_function(self::stopAll(...));
        }

        self::$running[] = $server;
        $deadline = microtime(true) + 5;
        set_error_handler(static fn(): bool => true);

        try {
            while (($socket = stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.1)) === false) {
                if (microtime(true) > $deadline) {
                    $stderr = (string) @file_get_contents($directory . '/stderr');
                    $server->stop();

                    throw new RuntimeException('caddy did not listen within 5 seconds: ' . trim($stderr));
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
        return 'https://localhost:' . $this->port . $path;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            $deadline = microtime(true) + 0.2;

            while (microtime(true) < $deadline && proc_get_status($this->process)['running']) {
                usleep(10_000);
            }

            if (proc_get_status($this->process)['running']) {
                proc_terminate($this->process, 9);
            }

            proc_close($this->process);
        }

        self::remove($this->directory);
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::remove($path . '/' . $entry);
            }
        }

        rmdir($path);
    }

    private static function freePort(): int
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $tcp = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port.');
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($tcp, false), ':'), 1);
            $udp = @stream_socket_server('udp://127.0.0.1:' . $port, $code, $message, STREAM_SERVER_BIND);
            fclose($tcp);

            if ($udp !== false) {
                fclose($udp);

                return $port;
            }
        }

        throw new RuntimeException('No port is free for both TCP and UDP.');
    }
}
