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
use PsrComponents\Async\Scope;
use PsrComponents\Async\Semaphore;
use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Ptr;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;

/** @internal */
final class Resolved implements Backend
{
    private const string SERVICE = 'systemd-resolved';

    private const string INTERFACE = 'io.systemd.Resolve.';

    private const int LONGEST = 1_048_576;

    private const int DEPTH = 16;

    private const int ENTRIES = 4_096;

    private const int SHOWN = 200;

    public bool $records = true;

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
        $bare = self::bare($name);
        $outcomes = Scope::all([
            fn(): Outcome => $this->call('ResolveHostname', ['name' => $name, 'family' => 2], $bare, 1, $trace),
            fn(): Outcome => $this->call('ResolveHostname', ['name' => $name, 'family' => 10], $bare, 28, $trace),
        ]);

        return [$outcomes[0], $outcomes[1]];
    }

    #[Override]
    public function records(string $name, int $type, Trace $trace): Outcome
    {
        try {
            return $this->call('ResolveRecord', ['name' => $name, 'type' => $type], self::bare($name), $type, $trace);
        } catch (Unusable $unusable) {
            if ($unusable->method) {
                $this->records = false;
            }

            throw $unusable;
        }
    }

    #[Override]
    public function names(string $address, Trace $trace): Outcome
    {
        $arpa = Arpa::name($address);
        $packed = (string) Config::packed($address);
        $bytes = \strlen($packed) === 4 ? $packed : substr($packed, 0, 16);

        return $this->call('ResolveAddress', ['family' => \strlen($bytes) === 4 ? 2 : 10, 'address' => array_map(\ord(...), str_split($bytes))], $arpa, 12, $trace);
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

    /** @param array<string, string|int|list<int>> $parameters */
    private function call(string $method, array $parameters, string $name, int $type, Trace $caller): Outcome
    {
        $trace = new Trace();
        $caller->link($trace);

        return $this->permits->hold(fn(): Outcome => $this->ask($method, $parameters, $name, $type, $trace));
    }

    /** @param array<string, string|int|list<int>> $parameters */
    private function ask(string $method, array $parameters, string $name, int $type, Trace $trace): Outcome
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
                $connection->write(json_encode(['method' => self::INTERFACE . $method, 'parameters' => $parameters], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\0", 0);
                $reply = $this->read($connection, $until);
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

        if ($reply === null) {
            $trace->add($this->path, Trace::SILENT);
            $outcome = new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: new LookupTimedOut($name, $type, $seconds, $trace->tries()));
        } else {
            $outcome = $this->outcome($method, $reply, $name, $type, $seconds, $elapsed, $trace);
        }

        $this->reports->question($outcome);

        return $outcome;
    }

    private function read(Connection $connection, int $until): ?string
    {
        $buffer = '';

        while (true) {
            $left = $until - hrtime(true);
            $bytes = $left > 0 ? $connection->read(min(65_536, self::LONGEST + 1 - \strlen($buffer)), $left / 1_000_000_000) : null;

            if ($bytes === null) {
                return null;
            }

            if ($bytes === '') {
                throw new Unusable(self::SERVICE, 'it ended the connection before the reply was done');
            }

            $end = strpos($bytes, "\0");

            if ($end !== false) {
                return $buffer . substr($bytes, 0, $end);
            }

            $buffer .= $bytes;

            if (\strlen($buffer) > self::LONGEST) {
                throw new Unusable(self::SERVICE, \sprintf('a reply is longer than %d bytes', self::LONGEST));
            }
        }
    }

    private function outcome(string $method, string $reply, string $name, int $type, float $seconds, float $elapsed, Trace $trace): Outcome
    {
        $shape = static fn(): Unusable => new Unusable(self::SERVICE, \sprintf('a reply to %s is not of the shape the method returns: %s', $method, self::shown($reply)));
        $decoded = self::object(json_decode($reply, true, self::DEPTH, JSON_BIGINT_AS_STRING))
            ?? throw new Unusable(self::SERVICE, \sprintf('a reply is not a JSON object of fewer than %d levels: %s', self::DEPTH, self::shown($reply)));

        if (\array_key_exists('error', $decoded)) {
            $error = self::text($decoded['error'], $shape);

            if (preg_match('/\A[A-Za-z][A-Za-z0-9-]*(?:\.[A-Za-z0-9-]+)+\z/', $error) !== 1 || \strlen($error) > 255) {
                throw $shape();
            }

            if ($error === 'org.varlink.service.MethodNotFound') {
                throw new Unusable(self::SERVICE, \sprintf('it has no method %s%s', self::INTERFACE, $method), true);
            }

            if (!str_starts_with($error, self::INTERFACE)) {
                throw new Unusable(self::SERVICE, \sprintf('it answered %s with the error %s: %s', $method, $error, self::shown($reply)));
            }

            $outcome = $error;

            if ($error === self::INTERFACE . 'DNSError') {
                $rcode = self::rcode((self::object($decoded['parameters'] ?? null) ?? throw $shape())['rcode'] ?? null, $shape);

                if ($rcode === 3) {
                    return new Outcome($name, $type, Source::System, $this->path, $elapsed, exists: false);
                }

                $outcome = \sprintf('%s (rcode %d)', $error, $rcode);
            }

            if ($error === self::INTERFACE . 'NoSuchResourceRecord') {
                return new Outcome($name, $type, Source::System, $this->path, $elapsed, exists: true);
            }

            $trace->add($this->path, $outcome);

            $failure = $error === self::INTERFACE . 'QueryTimedOut' ? new LookupTimedOut($name, $type, $seconds, $trace->tries()) : new LookupFailed($name, $type, $trace->tries());

            return new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: $failure);
        }

        $parameters = self::object($decoded['parameters'] ?? null) ?? throw $shape();
        $records = match ($method) {
            'ResolveHostname' => self::hosts($parameters, $type, $shape),
            'ResolveAddress' => self::pointers($parameters, $name, $shape),
            default => self::decoded($parameters, $type, $shape),
        };

        if ($records === null) {
            $trace->add($this->path, Trace::MALFORMED);

            return new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: new LookupFailed($name, $type, $trace->tries()));
        }

        return new Outcome($name, $type, Source::System, $this->path, $elapsed, $records, true);
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @param Closure(): Unusable $shape
     *
     * @return list<RecordInterface>|null
     */
    private static function hosts(array $parameters, int $type, Closure $shape): ?array
    {
        $family = $type === 1 ? 2 : 10;
        $found = array_map(static function (mixed $entry) use ($family, $shape): array {
            $object = self::object($entry) ?? throw $shape();

            if (($object['family'] ?? null) !== $family) {
                throw $shape();
            }

            return [self::bytes($object['address'] ?? null, $family === 2 ? 4 : 16, $shape), self::index($object['ifindex'] ?? null, $shape)];
        }, self::entries($parameters['addresses'] ?? null, $shape));
        $owner = self::canonical(self::text($parameters['name'] ?? null, $shape));

        if ($owner === null) {
            return null;
        }

        return array_map(static fn(array $address): RecordInterface => $type === 1
            ? new A($owner, 1, 0, $address[0], (string) inet_ntop($address[0]))
            : new Aaaa($owner, 28, 0, $address[0], self::zoned($address[0], $address[1])), $found);
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @param Closure(): Unusable $shape
     *
     * @return list<RecordInterface>
     */
    private static function pointers(array $parameters, string $arpa, Closure $shape): array
    {
        $hosts = array_map(static function (mixed $entry) use ($shape): string {
            $object = self::object($entry) ?? throw $shape();
            self::index($object['ifindex'] ?? null, $shape);

            return self::text($object['name'] ?? null, $shape);
        }, self::entries($parameters['names'] ?? null, $shape));
        $records = [];

        foreach ($hosts as $host) {
            $name = self::canonical($host);

            if ($name !== null) {
                $records[] = new Ptr($arpa, 12, 0, Names::wire($name), $name);
            }
        }

        return $records;
    }

    /**
     * @param array<array-key, mixed> $parameters
     * @param Closure(): Unusable $shape
     *
     * @return list<RecordInterface>|null
     */
    private static function decoded(array $parameters, int $type, Closure $shape): ?array
    {
        $raws = array_map(static function (mixed $entry) use ($shape): string {
            $object = self::object($entry) ?? throw $shape();
            $raw = base64_decode(self::text($object['raw'] ?? null, $shape), true);

            return $raw === false ? throw $shape() : $raw;
        }, self::entries($parameters['rrs'] ?? null, $shape));
        $records = [];

        try {
            foreach ($raws as $raw) {
                $record = Decoder::record($raw);

                if ($type === 255 || $record->type === $type) {
                    $records[] = $record;
                }
            }
        } catch (Malformed) {
            return null;
        }

        return $records;
    }

    /** @return array<array-key, mixed>|null */
    private static function object(mixed $value): ?array
    {
        return \is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }

    /**
     * @param Closure(): Unusable $shape
     *
     * @return list<mixed>
     */
    private static function entries(mixed $value, Closure $shape): array
    {
        return \is_array($value) && array_is_list($value) && \count($value) <= self::ENTRIES ? $value : throw $shape();
    }

    /** @param Closure(): Unusable $shape */
    private static function text(mixed $value, Closure $shape): string
    {
        return \is_string($value) ? $value : throw $shape();
    }

    /** @param Closure(): Unusable $shape */
    private static function index(mixed $value, Closure $shape): int
    {
        return match (true) {
            $value === null => 0,
            \is_int($value) => $value,
            default => throw $shape(),
        };
    }

    /** @param Closure(): Unusable $shape */
    private static function rcode(mixed $value, Closure $shape): int
    {
        return \is_int($value) && $value >= 0 && $value <= 4_095 ? $value : throw $shape();
    }

    /** @param Closure(): Unusable $shape */
    private static function bytes(mixed $value, int $size, Closure $shape): string
    {
        $bytes = self::entries($value, $shape);

        if (\count($bytes) !== $size) {
            throw $shape();
        }

        return implode('', array_map(static fn(mixed $byte): string => \is_int($byte) && $byte >= 0 && $byte <= 255 ? \chr($byte) : throw $shape(), $bytes));
    }

    private static function canonical(string $text): ?string
    {
        $escapes = strspn(strrev(substr($text, 0, -1)), '\\');
        $bare = $text !== '.' && str_ends_with($text, '.') && $escapes % 2 === 0 ? substr($text, 0, -1) : $text;

        try {
            return Names::read(Names::wire($bare), 0)[0];
        } catch (InvalidName) {
            return null;
        }
    }

    private static function zoned(string $packed, int $index): string
    {
        $text = (string) inet_ntop($packed);

        return $index > 0 && \ord($packed[0]) === 0xFE && (\ord($packed[1]) & 0xC0) === 0x80 ? $text . '%' . $index : $text;
    }

    private static function shown(string $reply): string
    {
        $shown = addcslashes(substr($reply, 0, self::SHOWN), "\0..\37\177..\377");

        return \strlen($reply) > self::SHOWN ? \sprintf('%s (%d bytes in all)', $shown, \strlen($reply)) : $shown;
    }

    private static function bare(string $name): string
    {
        return $name !== '.' && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    }
}
