<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use Closure;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use RuntimeException;

final class HqServer
{
    private const float START_SECONDS = 10.0;

    /** @var list<self> */
    private static array $running = [];

    /** @var resource */
    private $process;

    private bool $stopped = false;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct($process, private readonly array $pipes, public readonly int $port, private readonly string $host, private readonly string $script, private readonly string $log)
    {
        $this->process = $process;
    }

    public static function start(string $directory, int $maxStreams = 100, string $host = UdpServer::HOST, CipherSuite $suite = CipherSuite::Aes128GcmSha256): self
    {
        $temporary = sys_get_temp_dir() . '/psr-components-http-client';

        if (!is_dir($temporary)) {
            mkdir($temporary, 0o700, true);
        }

        $script = (string) tempnam($temporary, 'hq-script');
        $log = (string) tempnam($temporary, 'hq-log');
        file_put_contents($script, json_encode([
            'directory' => $directory,
            'maxStreams' => $maxStreams,
            'host' => $host,
            'suite' => $suite->value,
            'authority' => Certificates::authority(),
        ], JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __DIR__ . '/hq-server.php', $script, $log], [1 => ['pipe', 'w'], 2 => ['file', $temporary . '/hq-server-errors.log', 'a']], $pipes);

        if ($process === false) {
            throw new RuntimeException('The hq-interop test server did not start.');
        }

        $read = [$pipes[1]];
        $write = null;
        $except = null;
        $port = stream_select($read, $write, $except, (int) self::START_SECONDS) === 1 ? (int) fgets($pipes[1]) : 0;

        if ($port === 0) {
            fclose($pipes[1]);
            proc_terminate($process);
            proc_close($process);
            array_map(unlink(...), [$script, $log]);

            throw new RuntimeException(\sprintf('The hq-interop test server did not report a port; see %s/hq-server-errors.log.', $temporary));
        }

        $server = new self($process, $pipes, $port, $host, $script, $log);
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

    public static function ipv6OnlyName(string $hosts = '/etc/hosts'): ?string
    {
        $addresses = [];

        foreach (is_readable($hosts) ? (array) file($hosts, FILE_IGNORE_NEW_LINES) : [] as $line) {
            $fields = preg_split('/\s+/', trim(explode('#', (string) $line)[0]), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            foreach (\array_slice($fields, 1) as $name) {
                $addresses[$name][] = $fields[0];
            }
        }

        foreach ($addresses as $name => $bound) {
            if (array_unique($bound) === ['::1']) {
                return (string) $name;
            }
        }

        return null;
    }

    public function url(string $path, ?string $host = null): string
    {
        return 'https://' . ($host ?? $this->host) . ':' . $this->port . $path;
    }

    public function connections(): int
    {
        return \count(array_filter($this->entries(), static fn(array $entry): bool => isset($entry['accepted'])));
    }

    /** @return list<list<int>> */
    public function suites(): array
    {
        return array_values(array_column(array_filter($this->entries(), static fn(array $entry): bool => isset($entry['accepted'])), 'suites'));
    }

    /** @return array<int, int> */
    public function keyUpdates(): array
    {
        $updates = [];

        foreach ($this->entries() as $entry) {
            if (isset($entry['accepted'])) {
                $updates[$entry['accepted']] = 0;
            } elseif (isset($entry['keyUpdates'])) {
                $updates[$entry['connection']] = $entry['keyUpdates'];
            }
        }

        return $updates;
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_values(array_column(array_filter($this->entries(), static fn(array $entry): bool => isset($entry['request'])), 'path'));
    }

    /** @return list<int> */
    public function stopped(): array
    {
        return array_values(array_column(array_filter($this->entries(), static fn(array $entry): bool => isset($entry['stopSending'])), 'stopSending'));
    }

    public function mostInFlight(): int
    {
        $inFlight = [];
        $most = 0;

        foreach ($this->entries() as $entry) {
            if (isset($entry['request'])) {
                $inFlight[$entry['connection']] = ($inFlight[$entry['connection']] ?? 0) + 1;
                $most = max($most, $inFlight[$entry['connection']]);
            } elseif (isset($entry['sent']) || isset($entry['reset'])) {
                --$inFlight[$entry['connection']];
            }
        }

        return $most;
    }

    /** @param Closure(list<array<string, mixed>>): bool $found */
    public function await(Closure $found, float $seconds = 5.0): bool
    {
        $until = hrtime(true) + (int) ($seconds * 1e9);

        while (!$found($this->entries())) {
            if (hrtime(true) >= $until) {
                return false;
            }

            usleep(5_000);
        }

        return true;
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
        $lines = explode("\n", (string) file_get_contents($this->log));
        array_pop($lines);

        return array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }
}
