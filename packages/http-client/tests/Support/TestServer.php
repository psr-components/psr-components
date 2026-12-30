<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Io\Quietly;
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

    /**
     * @param list<list<Reply>> $connections
     * @param list<string> $alpn
     */
    public static function start(array $connections, bool $tls = false, array $alpn = [], int $port = 0, bool $ipAddress = false): self
    {
        $directory = sys_get_temp_dir() . '/psr-components-http-client';
        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }
        $script = tempnam($directory, 'script');
        $log = tempnam($directory, 'log');
        file_put_contents($script, json_encode(['connections' => array_map(static fn(array $replies): array => array_map(static fn(Reply $reply): array => $reply->toArray(), $replies), $connections), 'alpn' => implode(',', $alpn), 'port' => $port], JSON_THROW_ON_ERROR));
        $command = [PHP_BINARY, __DIR__ . '/server.php', $script, $log];

        if ($tls) {
            $authority = Certificates::authority();
            $command[] = $ipAddress ? $authority['ipCertFile'] : $authority['certFile'];
            $command[] = $ipAddress ? $authority['ipKeyFile'] : $authority['keyFile'];
            $command[] = $authority['defaultCertFile'];
            $command[] = $authority['defaultKeyFile'];
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $directory . '/server-errors.log', 'a']], $pipes);

        if ($process === false) {
            throw new RuntimeException('The test server did not start.');
        }

        $port = (int) fgets($pipes[1]);

        if ($port === 0) {
            fclose($pipes[1]);
            proc_close($process);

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
        for ($port = 1; $port < 1024; ++$port) {
            [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('tcp://127.0.0.1:' . $port, $code, $message, 1));

            if ($socket === false && str_contains((string) $warning, 'refused')) {
                return $port;
            }

            if (\is_resource($socket)) {
                fclose($socket);
            }
        }

        throw new RuntimeException('Every TCP port below 1024 on 127.0.0.1 accepts connections or fails other than by refusing; free one for the closed-port tests.');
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

    public function awaitReceived(int $count, float $seconds = 10): int
    {
        $deadline = microtime(true) + $seconds;

        while (($received = $this->requestsLogged()) < $count && microtime(true) < $deadline) {
            usleep(1_000);
        }

        return $received;
    }

    public function awaitAccepted(int $count, float $seconds = 10): int
    {
        $deadline = microtime(true) + $seconds;

        while (($accepted = $this->acceptedLogged()) < $count && microtime(true) < $deadline) {
            usleep(1_000);
        }

        return $accepted;
    }

    public function awaitFrames(FrameType $type, int $count, float $seconds = 10): int
    {
        $deadline = microtime(true) + $seconds;

        while (($logged = $this->framesLogged($type)) < $count && microtime(true) < $deadline) {
            usleep(1_000);
        }

        return $logged;
    }

    /** @return list<list<string>> */
    public function connections(): array
    {
        usleep(20_000);
        $connections = [];

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (isset($entry['request'])) {
                $connections[$entry['connection']][] = base64_decode($entry['request'], true);
            }
        }

        ksort($connections);

        return array_values($connections);
    }

    public function awaitEnd(int $connection = 0): self
    {
        $deadline = microtime(true) + 10;

        while (!in_array($connection, $this->marked('ended'), true)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException(sprintf('The client never closed connection %d to the test server.', $connection));
            }
        }

        return $this;
    }

    /** @return list<int> */
    public function ended(): array
    {
        return $this->marked('ended');
    }

    public function accepted(): int
    {
        return count($this->marked('accepted'));
    }

    private function requestsLogged(): int
    {
        $count = 0;

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);

            if (is_array($entry) && isset($entry['request'])) {
                ++$count;
            }
        }

        return $count;
    }

    private function acceptedLogged(): int
    {
        $count = 0;

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);

            if (is_array($entry) && isset($entry['accepted'])) {
                ++$count;
            }
        }

        return $count;
    }

    private function framesLogged(FrameType $type): int
    {
        $count = 0;

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true);
            $frame = is_array($entry) && is_string($entry['frame'] ?? null) ? (string) base64_decode($entry['frame'], true) : '';

            if (strlen($frame) >= 9 && ord($frame[3]) === $type->value) {
                ++$count;
            }
        }

        return $count;
    }

    /** @return list<int> */
    private function marked(string $mark): array
    {
        usleep(20_000);
        $connections = [];

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (isset($entry[$mark])) {
                $connections[] = $entry['connection'];
            }
        }

        sort($connections);

        return $connections;
    }

    /** @return list<list<Frame>> */
    public function frames(): array
    {
        usleep(20_000);
        $codec = new Frames();
        $connections = [];

        foreach (file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (isset($entry['frame'])) {
                $bytes = (string) base64_decode($entry['frame'], true);
                $offset = 0;
                $connections[$entry['connection']][] = $codec->decode($bytes, $offset, 16_777_215);
            }
        }

        ksort($connections);

        return array_values($connections);
    }

    /** @return list<list<array{stream: int, fields: list<array{string, string}>, data: string}>> */
    public function requests(): array
    {
        $all = [];

        foreach ($this->frames() as $frames) {
            $hpack = new Hpack();
            $streams = [];
            $blocks = [];

            foreach ($frames as $frame) {
                if ($frame->type === FrameType::Headers || $frame->type === FrameType::Continuation) {
                    $blocks[$frame->stream] = ($blocks[$frame->stream] ?? '') . ($frame->type === FrameType::Headers ? Frames::unpad($frame) : $frame->payload);

                    if ($frame->has(Frame::END_HEADERS)) {
                        $fields = $hpack->decode($blocks[$frame->stream]) ?? [];
                        unset($blocks[$frame->stream]);
                        $streams[$frame->stream] ??= ['stream' => $frame->stream, 'fields' => $fields, 'data' => ''];
                    }
                } elseif ($frame->type === FrameType::Data && isset($streams[$frame->stream])) {
                    $streams[$frame->stream]['data'] .= Frames::unpad($frame);
                }
            }

            $all[] = array_values($streams);
        }

        return $all;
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
