<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Override;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Unix;
use PsrComponents\Async\Semaphore;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;

/** @internal */
final class Mdns implements Backend
{
    private const string SERVICE = 'mDNSResponder';

    private const int NEGATIVES = 0x1000;

    private const int MORE = 0x1;

    private const int HEADER = 28;

    private const int LONGEST = 66_000;

    private const int REPLIES = 4_096;

    private const int ADD = 0x2;

    private const int ANY = 255;

    private bool $closed = false;

    /** @var array<int, Connection> */
    private array $open = [];

    private readonly Semaphore $permits;

    /** @param Closure(): float $serverTimeout */
    public function __construct(private readonly string $path, private readonly Closure $serverTimeout, private readonly Reports $reports, int $limit = 32)
    {
        $this->permits = new Semaphore($limit);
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
        return $this->request(8, pack('NN', self::NEGATIVES, 0) . $name . "\0" . pack('nn', $type, 1), 68, self::bare($name), [$type], $trace)[0];
    }

    #[Override]
    public function names(string $address, Trace $trace): Outcome
    {
        return $this->records(Arpa::name($address), 12, $trace);
    }

    #[Override]
    public function close(): void
    {
        $this->closed = true;

        foreach ($this->open as $connection) {
            $connection->close();
        }

        $this->open = [];
    }

    /**
     * @param non-empty-list<int> $types
     *
     * @return non-empty-list<Outcome>
     */
    private function request(int $operation, string $body, int $answer, string $name, array $types, Trace $trace): array
    {
        return $this->permits->hold(fn(): array => $this->ask($operation, $body, $answer, $name, $types, $trace));
    }

    /**
     * @param non-empty-list<int> $types
     *
     * @return non-empty-list<Outcome>
     */
    private function ask(int $operation, string $body, int $answer, string $name, array $types, Trace $trace): array
    {
        if ($this->closed) {
            throw new ResolverClosed();
        }

        $began = hrtime(true);
        $seconds = ($this->serverTimeout)();
        $until = $began + (int) ($seconds * 1_000_000_000.0);

        try {
            $connection = Unix::connect($this->path, 0);
            $line = spl_object_id($connection);
            $this->open[$line] = $connection;

            try {
                $connection->write(pack('NNNN', 1, \strlen($body), 0, $operation) . str_repeat("\0", 8) . pack('N', 0) . $body, 0);
                $replies = $this->read($connection, $answer, $types, $until, $trace);
            } finally {
                unset($this->open[$line]);
                $connection->close();
            }
        } catch (ConnectFailed|ConnectionLost|SocketClosed|DescriptorLimit|InvalidOption|TimedOut $failed) {
            if ($this->closed) {
                throw new ResolverClosed();
            }

            throw new Unusable(self::SERVICE, \sprintf('its socket at %s failed: %s', $this->path, $failed->getMessage()));
        } catch (Cancelled $cancelled) {
            $trace->add($this->path, Trace::CUT);

            throw $cancelled;
        }

        $elapsed = (hrtime(true) - $began) / 1_000_000_000;

        if (\count($replies) < \count($types)) {
            $trace->add($this->path, Trace::SILENT);
        }

        $outcomes = [];

        foreach ($types as $type) {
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
        $buffer = '';
        $taken = false;

        while (true) {
            $left = $until - hrtime(true);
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
        }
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

    /** @return array{int, int, int, string, int, int, string, int} */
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
            str_ends_with($owner, '.') ? substr($owner, 0, -1) : $owner,
            self::short($body, $nul + 1),
            self::short($body, $nul + 3),
            substr($body, $nul + 7, $length),
            self::long($body, $nul + 7 + $length),
        ];
    }

    private static function record(string $owner, int $type, int $ttl, string $rdata, int $index): RecordInterface
    {
        $record = Records::from($owner, $type, $ttl > 0x7FFF_FFFF ? 0 : $ttl, $rdata);

        if ($record instanceof Aaaa && $index > 0 && \ord($rdata[0]) === 0xFE && (\ord($rdata[1]) & 0xC0) === 0x80) {
            return new Aaaa($record->name, 28, $record->ttl, $record->data, $record->address . '%' . $index);
        }

        return $record;
    }

    /**
     * @param list<RecordInterface> $records
     *
     * @return list<RecordInterface>
     */
    private static function withdraw(array $records, string $owner, int $type, string $rdata): array
    {
        return array_values(array_filter($records, static fn(RecordInterface $record): bool => $record->name !== $owner || $record->type !== $type || $record->data !== $rdata));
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
