<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Override;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;

/** @internal */
final readonly class Mdns implements Backend
{
    private const string SERVICE = 'mDNSResponder';

    private const int NEGATIVES = 0x1000;

    private const int MORE = 0x1;

    private const int HEADER = 28;

    private const int LONGEST = 66_000;

    private const int REPLIES = 4_096;

    private const int DATA = 1_048_576;

    private const int ADD = 0x2;

    private const int ANY = 255;

    private ServiceSocket $socket;

    /** @param Closure(): float $serverTimeout */
    public function __construct(private string $path, Closure $serverTimeout, private Reports $reports, int $limit = 32)
    {
        $this->socket = new ServiceSocket(self::SERVICE, $path, $serverTimeout, $limit);
    }

    #[Override]
    public function addresses(string $name, Trace $trace): array
    {
        $outcomes = $this->request(15, pack('NNN', self::NEGATIVES, 0, 3) . $name . "\0", 72, self::bare($name), [1, 28], $trace);

        return [$outcomes[0], $outcomes[1]];
    }

    #[Override]
    public function records(string $name, int $type, Trace $trace): Outcome
    {
        $bare = self::bare($name);

        return $this->request(8, pack('NN', self::NEGATIVES, 0) . ($bare === '.' ? '.' : $bare . '.') . "\0" . pack('nn', $type, 1), 68, $bare, [$type], $trace)[0];
    }

    #[Override]
    public function names(string $address, Trace $trace): Outcome
    {
        return $this->records(Arpa::name($address), 12, $trace);
    }

    #[Override]
    public function close(): void
    {
        $this->socket->close();
    }

    /**
     * @param non-empty-list<int> $types
     *
     * @return non-empty-list<Outcome>
     */
    private function request(int $operation, string $body, int $answer, string $name, array $types, Trace $trace): array
    {
        [$replies, $seconds, $elapsed] = $this->socket->exchange(
            pack('NNNN', 1, \strlen($body), 0, $operation) . str_repeat("\0", 8) . pack('N', 0) . $body,
            fn(Connection $connection, int $until): array => $this->read($connection, $answer, $types, $until, $trace),
            $trace,
        );

        $released = self::released($replies, $types);

        if (!$released && \count($replies) < \count($types)) {
            $trace->add($this->path, Trace::SILENT);
        }

        $outcomes = [];

        foreach ($released ? [1] : $types as $type) {
            $reply = $replies[$type] ?? null;
            $records = $reply === null || $reply['broken'] ? [] : $reply['records'];
            $failure = match (true) {
                $reply === null => new LookupTimedOut($name, $type, $seconds, $trace->tries()),
                $reply['broken'] || ($records === [] && $reply['error'] !== null) => new LookupFailed($name, $type, $trace->tries()),
                default => null,
            };
            $outcome = new Outcome($name, $type, Source::System, $this->path, $elapsed, $records, $records === [] ? null : true, $failure);
            $this->reports->question($outcome);
            $outcomes[] = $outcome;
        }

        if ($released) {
            $outcomes[] = new Outcome($name, 28, null);
        }

        return $outcomes;
    }

    /**
     * @param non-empty-list<int> $types
     *
     * @return array<int, array{records: list<RecordInterface>, error: ?string, broken: bool}>
     */
    private function read(Connection $connection, int $answer, array $types, int $until, Trace $trace): array
    {
        $replies = [];
        $kept = 0;
        $data = 0;
        $buffer = '';
        $taken = false;
        $end = $until;

        while (true) {
            $left = $end - hrtime(true);
            $bytes = $left > 0 ? $connection->read(65_536, $left / 1_000_000_000) : null;

            if ($bytes === null) {
                return $replies;
            }

            if ($bytes === '') {
                throw new Unusable(self::SERVICE, 'it ended the connection before the request was done');
            }

            $buffer .= $bytes;
            $at = 0;
            $length = \strlen($buffer);

            if (!$taken) {
                if ($length < 4) {
                    continue;
                }

                $code = self::signed(self::long($buffer, 0));

                if ($code !== 0) {
                    throw new Unusable(self::SERVICE, \sprintf('it refused the request with error %d', $code));
                }

                $taken = true;
                $at = 4;
            }

            while ($length - $at >= self::HEADER) {
                $size = self::header($buffer, $at, $answer);

                if ($length - $at - self::HEADER < $size) {
                    break;
                }

                [$flags, $index, $error, $owner, $type, $class, $rdata, $ttl] = self::reply(substr($buffer, $at + self::HEADER, $size));
                $at += self::HEADER + $size;

                $family = $types === [self::ANY] ? self::ANY : $type;

                if ($class === 1 && \in_array($family, $types, true)) {
                    if (++$kept > self::REPLIES) {
                        throw new Unusable(self::SERVICE, 'more replies than any answer holds');
                    }

                    $data += \strlen($rdata);

                    if ($data > self::DATA) {
                        throw new Unusable(self::SERVICE, 'more record data than any answer holds');
                    }

                    $replies[$family] ??= ['records' => [], 'error' => null, 'broken' => false];

                    if ($error === 0 && ($flags & self::ADD) === 0) {
                        $replies[$family]['records'] = self::withdraw($replies[$family]['records'], $owner, $type, $rdata);
                    } elseif ($error === 0) {
                        try {
                            $replies[$family]['records'][] = self::record($owner, $type, $ttl, $rdata, $index);
                        } catch (Malformed) {
                            if (!$replies[$family]['broken']) {
                                $trace->add($this->path, Trace::MALFORMED);
                            }

                            $replies[$family]['broken'] = true;
                        }
                    } elseif ($error !== -65554 && $error !== -65538) {
                        $replies[$family]['error'] ??= \sprintf('error %d', $error);
                        $trace->add($this->path, \sprintf('error %d', $error));
                    }
                }

                if (($flags & self::MORE) === 0 && \count($replies) === \count($types)) {
                    return $replies;
                }
            }

            $buffer = substr($buffer, $at);
            $end = self::released($replies, $types) ? min($end, hrtime(true) + (int) (Families::DELAY * 1_000_000_000.0)) : $until;
        }
    }

    /**
     * @param array<int, array{records: list<RecordInterface>, error: ?string, broken: bool}> $replies
     * @param non-empty-list<int> $types
     */
    private static function released(array $replies, array $types): bool
    {
        return !isset($replies[28]) && $types === [1, 28] && isset($replies[1]) && !$replies[1]['broken'] && $replies[1]['records'] !== [];
    }

    private static function header(string $buffer, int $at, int $answer): int
    {
        $version = self::long($buffer, $at);
        $size = self::long($buffer, $at + 4);

        if ($version !== 1) {
            throw new Unusable(self::SERVICE, \sprintf('a reply has version %d, not 1', $version));
        }

        if (self::long($buffer, $at + 12) !== $answer) {
            throw new Unusable(self::SERVICE, 'a reply has another operation than the request it answers');
        }

        if ($size > self::LONGEST) {
            throw new Unusable(self::SERVICE, \sprintf('a reply is %d bytes long, over %d', $size, self::LONGEST));
        }

        return $size;
    }

    /** @return array{int, int, int, ?string, int, int, string, int} */
    private static function reply(string $body): array
    {
        $end = \strlen($body);
        $nul = $end < 12 ? false : strpos($body, "\0", 12);
        $length = $nul === false || $nul + 7 > $end ? null : self::short($body, $nul + 5);

        if ($nul === false || $length === null || $nul + 7 + $length + 4 > $end) {
            throw new Unusable(self::SERVICE, 'a reply does not hold what its lengths say');
        }

        $owner = substr($body, 12, $nul - 12);

        return [
            self::long($body, 0),
            self::signed(self::long($body, 4)),
            self::signed(self::long($body, 8)),
            Names::canonical($owner),
            self::short($body, $nul + 1),
            self::short($body, $nul + 3),
            substr($body, $nul + 7, $length),
            self::long($body, $nul + 7 + $length),
        ];
    }

    private static function record(?string $owner, int $type, int $ttl, string $rdata, int $index): RecordInterface
    {
        if ($owner === null) {
            throw new Malformed('a reply is owned by no name');
        }

        return ServiceSocket::zone(Records::from($owner, $type, $ttl > 0x7FFF_FFFF ? 0 : $ttl, $rdata), $index);
    }

    /**
     * @param list<RecordInterface> $records
     *
     * @return list<RecordInterface>
     */
    private static function withdraw(array $records, ?string $owner, int $type, string $rdata): array
    {
        return array_values(array_filter($records, static fn(RecordInterface $record): bool => $owner === null || !Names::same($record->name, $owner) || $record->type !== $type || $record->data !== $rdata));
    }

    private static function bare(string $name): string
    {
        return $name !== '.' && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    }

    private static function short(string $bytes, int $offset): int
    {
        return (\ord($bytes[$offset]) << 8) | \ord($bytes[$offset + 1]);
    }

    private static function long(string $bytes, int $offset): int
    {
        return (self::short($bytes, $offset) << 16) | self::short($bytes, $offset + 2);
    }

    private static function signed(int $value): int
    {
        return $value > 0x7FFF_FFFF ? $value - 0x1_0000_0000 : $value;
    }
}
