<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class Containers
{
    public const string HOST = '127.0.0.1';

    private const string AIOQUIC = 'psr-components-quic-interop/aioquic:1.10.0';

    private const string CADDY = 'caddy:2.11.9@sha256:ba5419d52b77fc3e52d78418342ed27f009d9d36dbae790d12a5dfbbde1b4ab7';

    private const float READY_SECONDS = 60.0;

    private const int MAX_DATAGRAM = 65_527;

    private static ?bool $available = null;

    private static bool $built = false;

    private static bool $pulled = false;

    private static bool $registered = false;

    /** @var array<string, self> */
    private static array $running = [];

    public readonly int $port;

    private function __construct(public readonly string $id, private readonly ?string $docroot) {}

    public static function available(): bool
    {
        return self::$available ??= self::run(['docker', 'info', '--format', '{{.ServerVersion}}'])[0] === 0;
    }

    /** @param array<string, string> $files */
    public static function aioquic(array $files): self
    {
        if (!self::$built) {
            self::docker(['build', '--quiet', '--tag', self::AIOQUIC, __DIR__ . '/docker/aioquic']);
            self::$built = true;
        }

        $docroot = sys_get_temp_dir() . '/psr-components-aioquic-' . bin2hex(random_bytes(6));
        mkdir($docroot, 0o755, true);

        foreach ($files as $name => $content) {
            file_put_contents($docroot . '/' . $name, $content);
        }

        $authority = Certificates::authority();

        return self::start(4433, $docroot, [
            '--volume', $authority['ipCertFile'] . ':/certs/cert.pem:ro',
            '--volume', $authority['ipKeyFile'] . ':/certs/key.pem:ro',
            '--volume', $docroot . ':/data:ro',
            '--env', 'STATIC_ROOT=/data',
            self::AIOQUIC,
            '--certificate', '/certs/cert.pem',
            '--private-key', '/certs/key.pem',
            '--host', '0.0.0.0',
            '--port', '4433',
            '--legacy-http',
        ]);
    }

    public static function caddy(): self
    {
        if (!self::$pulled) {
            self::docker(['pull', '--quiet', self::CADDY]);
            self::$pulled = true;
        }

        $authority = Certificates::authority();

        return self::start(443, null, [
            '--volume', $authority['ipCertFile'] . ':/certs/cert.pem:ro',
            '--volume', $authority['ipKeyFile'] . ':/certs/key.pem:ro',
            '--volume', __DIR__ . '/docker/caddy/Caddyfile:/etc/caddy/Caddyfile:ro',
            self::CADDY,
        ]);
    }

    public static function stopAll(): void
    {
        foreach (self::$running as $container) {
            $container->stop();
        }
    }

    /** @param resource $socket */
    public static function quiet($socket, float $seconds): bool
    {
        Loop::running()->sleep(0.2);

        while (\is_string(self::datagram($socket))) {
        }

        try {
            Loop::running()->readable($socket, Deadline::in($seconds));
        } catch (Failure) {
            return true;
        }

        return self::datagram($socket) === null;
    }

    /** @param list<string> $alpn */
    public function connect(array $alpn): QuicConnection
    {
        return PhpQuicConnection::connect(self::HOST, $this->port, new Tls(caFile: Certificates::authority()['caFile']), $alpn);
    }

    public function stop(): void
    {
        unset(self::$running[$this->id]);
        self::run(['docker', 'stop', '--time', '1', $this->id]);
        self::remove($this->docroot);
    }

    /** @param list<string> $arguments */
    private static function start(int $containerPort, ?string $docroot, array $arguments): self
    {
        try {
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", self::docker(['run', '--rm', '--detach', '--publish', self::HOST . '::' . $containerPort . '/udp', ...$arguments]))), static fn(string $line): bool => $line !== ''));
            $id = $lines[array_key_last($lines)] ?? throw new RuntimeException('docker run printed no container ID.');
        } catch (RuntimeException $failure) {
            self::remove($docroot);

            throw $failure;
        }

        $container = new self($id, $docroot);

        if (!self::$registered) {
            register_shutdown_function(self::stopAll(...));
            self::$registered = true;
        }

        self::$running[$id] = $container;
        $published = trim(self::docker(['port', $id, $containerPort . '/udp']));
        $container->port = (int) substr($published, (int) strrpos($published, ':') + 1);

        if (!$container->answers()) {
            $logs = self::run(['docker', 'logs', $id])[1];
            $container->stop();

            throw new RuntimeException(\sprintf('The container %s did not answer on UDP port %d within %d seconds. Its log:%s%s', $id, $container->port, self::READY_SECONDS, PHP_EOL, $logs));
        }

        return $container;
    }

    private function answers(): bool
    {
        $socket = stream_socket_client('udp://' . self::HOST . ':' . $this->port) ?: throw new RuntimeException('No UDP socket could be opened.');
        stream_set_blocking($socket, false);
        $probe = "\xc0\x1a\x2a\x3a\x4a\x08" . random_bytes(8) . "\x08" . random_bytes(8);
        $probe = str_pad($probe, 1_200, "\x00");
        $deadline = microtime(true) + self::READY_SECONDS;
        set_error_handler(static fn(): bool => true);

        try {
            while (microtime(true) < $deadline) {
                stream_socket_sendto($socket, $probe);
                $read = [$socket];
                $write = null;
                $except = null;

                if (stream_select($read, $write, $except, 0, 200_000) === 1 && \is_string($reply = stream_socket_recvfrom($socket, self::MAX_DATAGRAM)) && $reply !== '') {
                    return true;
                }

                usleep(50_000);
            }

            return false;
        } finally {
            restore_error_handler();
            fclose($socket);
        }
    }

    private static function remove(?string $docroot): void
    {
        if ($docroot === null) {
            return;
        }

        foreach (glob($docroot . '/*') ?: [] as $path) {
            unlink($path);
        }

        rmdir($docroot);
    }

    /** @param resource $socket */
    private static function datagram($socket): ?string
    {
        $read = [$socket];
        $write = null;
        $except = null;

        if (@stream_select($read, $write, $except, 0) !== 1) {
            return null;
        }

        $datagram = @stream_socket_recvfrom($socket, self::MAX_DATAGRAM);

        return \is_string($datagram) ? $datagram : null;
    }

    /** @param list<string> $arguments */
    private static function docker(array $arguments): string
    {
        [$code, $output] = self::run(['docker', ...$arguments]);

        if ($code !== 0) {
            throw new RuntimeException(\sprintf('docker %s failed with exit code %d:%s%s', implode(' ', $arguments), $code, PHP_EOL, $output));
        }

        return $output;
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, string}
     */
    public static function run(array $command): array
    {
        set_error_handler(static fn(): bool => true);

        try {
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        } finally {
            restore_error_handler();
        }

        if (!\is_resource($process)) {
            return [-1, 'could not start ' . $command[0]];
        }

        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}
