<?php

declare(strict_types=1);

namespace PsrComponents\Dns;

use Closure;
use Override;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Scope;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Exceptions\SystemUnsupported;
use PsrComponents\Dns\Internal\Arpa;
use PsrComponents\Dns\Internal\Backend;
use PsrComponents\Dns\Internal\Cache;
use PsrComponents\Dns\Internal\Client;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Hosts;
use PsrComponents\Dns\Internal\Mdns;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Order;
use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Internal\Questions;
use PsrComponents\Dns\Internal\Reports;
use PsrComponents\Dns\Internal\ResolvConf;
use PsrComponents\Dns\Internal\Resolved;
use PsrComponents\Dns\Internal\Stub;
use PsrComponents\Dns\Internal\System;
use PsrComponents\Dns\Internal\Trace;
use PsrComponents\Dns\Internal\Watched;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Aaaa;
use PsrComponents\Dns\Record\Ptr;
use ReflectionClass;
use Throwable;

final class Resolver implements ResolverInterface
{
    private const int FAMILY = 64;

    private bool $closed = false;

    private Backend $backend;

    private Order $order;

    /**
     * @param array<mixed> $servers
     * @param array<mixed> $search
     */
    public function __construct(
        array $servers,
        array $search = [],
        int $ndots = 1,
        bool $hosts = true,
        float|int $serverTimeout = 5,
        int $attempts = 2,
        bool $rotate = false,
        ?CacheInterface $cache = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        ?EventDispatcherInterface $events = null,
    ) {
        $config = Config::of($servers, $search, $ndots, $serverTimeout, $attempts, $rotate);
        $clock ??= new SystemClock();
        $listed = $hosts ? new Watched(Platform::current()->hosts, $clock, Hosts::parse(...)) : null;

        $this->initialise(self::stub(static fn(): Config => $config, $listed, $cache, $clock, new Reports($logger, $events)), $clock);
    }

    public static function system(
        float|int|null $serverTimeout = null,
        ?int $attempts = null,
        ?CacheInterface $cache = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
        ?EventDispatcherInterface $events = null,
    ): self {
        Config::bounded($serverTimeout, $attempts);
        $platform = Platform::current();

        if ($platform->family === 'Windows') {
            throw new SystemUnsupported($platform->family);
        }

        $clock ??= new SystemClock();
        $reports = new Reports($logger, $events);
        $settings = ResolvConf::watched($platform, $serverTimeout, $attempts, $clock)->get(...);
        $listed = new Watched($platform->hosts, $clock, Hosts::parse(...));
        $own = static fn(): Stub => self::stub($settings, $listed, $cache, $clock, $reports);
        $timeout = static fn(): float => $settings()->timeout;
        $backend = match (true) {
            $platform->family === 'Darwin' && file_exists($platform->mdns) => new System(new Mdns($platform->mdns, $timeout, $reports), $own, $clock, $reports),
            $platform->family === 'Linux' && file_exists($platform->resolved) => new System(new Resolved($platform->resolved, $timeout, $reports), $own, $clock, $reports),
            default => $own(),
        };
        $resolver = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
        $resolver->initialise($backend, $clock);

        return $resolver;
    }

    /** @return non-empty-list<string> */
    #[Override]
    public function resolve(string $name, float|int|null $timeout = null): array
    {
        $this->check($timeout);

        $address = Config::canonical($name);

        if ($address !== null) {
            return [$address];
        }

        $checked = Names::ascii($name);

        if (self::onion($checked)) {
            throw new NameNotFound($checked);
        }

        $asked = $checked !== '.' && str_ends_with($name, '.') ? $checked . '.' : $checked;

        return $this->bounded($timeout, $checked, 1, function (Trace $trace) use ($asked, $checked): array {
            [$four, $six] = $this->backend->addresses($asked, $trace);
            $v4 = [];
            $v6 = [];

            foreach ([...$four->records, ...$six->records] as $record) {
                if ($record instanceof A && \count($v4) < self::FAMILY) {
                    $v4[$record->address] = true;
                } elseif ($record instanceof Aaaa && \count($v6) < self::FAMILY) {
                    $v6[$record->address] = true;
                }
            }

            $ordered = $this->order->sort(array_map(strval(...), array_keys($v4 + $v6)));

            if ($ordered === []) {
                throw $four->failure ?? $six->failure ?? new NameNotFound($checked);
            }

            return $ordered;
        });
    }

    /** @return list<RecordInterface> */
    #[Override]
    public function query(string $name, Type|int $type, float|int|null $timeout = null): array
    {
        $this->check($timeout);
        $number = $type instanceof Type ? $type->value : $type;

        if ($number < 0 || $number > 65_535) {
            throw new InvalidOption('type', \sprintf('is %d, outside 0 to 65,535', $number));
        }

        $checked = Names::ascii($name);

        if (self::onion($checked)) {
            return [];
        }

        return $this->bounded($timeout, $checked, $number, function (Trace $trace) use ($checked, $number): array {
            $outcome = $this->backend->records($checked, $number, $trace);

            if ($outcome->failure instanceof Throwable) {
                throw $outcome->failure;
            }

            return $outcome->records;
        });
    }

    /** @return non-empty-list<string> */
    public function reverse(string $address, float|int|null $timeout = null): array
    {
        $this->check($timeout);
        Arpa::name($address);

        return $this->bounded($timeout, $address, 12, function (Trace $trace) use ($address): array {
            $outcome = $this->backend->names($address, $trace);

            if ($outcome->failure instanceof Throwable) {
                throw $outcome->failure;
            }

            $names = [];

            foreach ($outcome->records as $record) {
                if ($record instanceof Ptr && Names::valid($record->host) && !\in_array($record->host, $names, true)) {
                    $names[] = $record->host;
                }
            }

            if ($names === []) {
                throw new NameNotFound($address);
            }

            return $names;
        });
    }

    public function close(): void
    {
        $this->closed = true;
        $this->backend->close();
    }

    /**
     * @param Closure(): Config $settings
     * @param Watched<Hosts>|null $listed
     */
    private static function stub(Closure $settings, ?Watched $listed, ?CacheInterface $cache, ClockInterface $clock, Reports $reports): Stub
    {
        $questions = new Questions(new Client($settings, $clock, $reports), $reports, cache: new Cache($settings, $clock, $cache));

        return new Stub($settings, $listed instanceof Watched ? $listed->get(...) : null, $questions, $reports);
    }

    private function initialise(Backend $backend, ClockInterface $clock): void
    {
        $this->backend = $backend;
        $this->order = new Order($clock);
    }

    private function check(float|int|null $timeout): void
    {
        if ($this->closed) {
            throw new ResolverClosed();
        }

        if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0 || $timeout > 86_400)) {
            throw new InvalidOption('timeout', 'is not a finite number of seconds above 0 and at most 86400');
        }
    }

    /**
     * @template T
     * @param Closure(Trace): T $lookup
     * @return T
     */
    private function bounded(float|int|null $timeout, string $name, int $type, Closure $lookup): mixed
    {
        $trace = new Trace();

        if ($timeout === null) {
            return $lookup($trace);
        }

        try {
            $held = Scope::open(static function () use ($lookup, $trace): array {
                try {
                    return [$lookup($trace), null];
                } catch (TimedOut $timedOut) {
                    return [null, $timedOut];
                }
            }, timeout: $timeout);
        } catch (TimedOut) {
            throw new LookupTimedOut($name, $type, (float) $timeout, $trace->tries());
        }

        if ($held[1] instanceof TimedOut) {
            throw $held[1];
        }

        return $held[0];
    }

    private static function onion(string $name): bool
    {
        $lower = strtolower($name);

        return $lower === 'onion' || str_ends_with($lower, '.onion');
    }
}
