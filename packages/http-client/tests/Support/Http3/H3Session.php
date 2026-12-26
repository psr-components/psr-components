<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Http3;

use Closure;
use PsrComponents\Async\Runtime;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Http3\Session;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Task;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Factory\HttpFactory;
use RuntimeException;
use Throwable;

final class H3Session
{
    /**
     * @param list<array{string, string}> $fields
     * @param (Closure(int, list<array{string, string}>): BodySink)|null $sinkFor
     * @return array{int, list<array{string, string}>, string}|Throwable
     */
    public static function send(Session $session, array $fields, string $body = '', bool $head = false, float $timeout = 5, ?Closure $sinkFor = null): array|Throwable
    {
        $chunks = $body === '' ? [] : str_split($body, 65_536);

        try {
            [$status, $headers, $sink] = $session->send($fields, static function () use (&$chunks): ?string {
                return array_shift($chunks);
            }, $head, Deadline::in($timeout), $sinkFor ?? self::sink());

            return [$status, $headers, (string) $sink->finish()];
        } catch (Throwable $error) {
            return $error;
        }
    }

    /** @return Closure(int, list<array{string, string}>): BodySink */
    public static function sink(?int $limit = null): Closure
    {
        return static fn(): BodySink => BodySink::open(new HttpFactory(), $limit, null, null);
    }

    /** @return list<array{string, string}> */
    public static function post(H3Server $server, string $path = '/upload'): array
    {
        return [[':method', 'POST'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', $path]];
    }

    /** @return list<array{string, string}> */
    public static function head(H3Server $server): array
    {
        return [[':method', 'HEAD'], [':scheme', 'https'], [':authority', '127.0.0.1:' . $server->port()], [':path', '/']];
    }

    public static function goaway(int $id): string
    {
        return Frames::encode(FrameType::GOAWAY, VarInt::encode($id));
    }

    public static function settingsOfSize(int $payload): string
    {
        $wide = $payload % 3;
        $settings = '';

        for ($identifier = 0x40, $count = intdiv($payload - 4 * $wide, 3); $count > 0; --$count, ++$identifier) {
            $settings .= VarInt::encode($identifier) . "\x00";
        }

        for (; $wide > 0; --$wide, ++$identifier) {
            $settings .= VarInt::encode($identifier) . "\x40\x00";
        }

        return Frames::encode(FrameType::SETTINGS, $settings);
    }

    /** @return list<array{string, string}> */
    public static function sectionOfSize(int $payload): array
    {
        $encoder = new Encoder();
        $length = $payload;

        for ($round = 0; $round < 8; ++$round) {
            $fields = [[':status', '200'], ['x-pad', str_repeat('{', $length)]];
            $size = \strlen($encoder->encode($fields));

            if ($size === $payload) {
                return $fields;
            }

            $length -= $size - $payload;
        }

        throw new RuntimeException(\sprintf('No field section encodes to %d bytes.', $payload));
    }

    /**
     * @param list<Closure(): mixed> $work
     * @return list<mixed>
     */
    public static function concurrently(array $work): array
    {
        if (Runtime::running()) {
            return array_values(Tasks::all($work));
        }

        $loop = Loop::running();
        $tasks = array_map($loop->spawn(...), $work);

        while (array_filter($tasks, static fn(Task $task): bool => !$task->done) !== []) {
            $loop->sleep(0.01);
        }

        return array_map(static fn(Task $task): mixed => $task->result, $tasks);
    }

    /**
     * @template T
     * @param Closure(): T $probe
     * @param Closure(T): bool $done
     * @return T
     */
    public static function eventually(Closure $probe, Closure $done): mixed
    {
        for ($tries = 0; $tries < 100; ++$tries) {
            $value = $probe();

            if ($done($value)) {
                return $value;
            }
        }

        return $probe();
    }

    /**
     * @template T
     * @param Closure(): T $probe
     * @param Closure(T): bool $done
     * @return T
     */
    public static function settled(Closure $probe, Closure $done, int $probes = 10): mixed
    {
        $value = self::eventually($probe, $done);

        for (; $probes > 0; --$probes) {
            $value = $probe();
        }

        return $value;
    }
}
