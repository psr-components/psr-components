<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Async\Condition;
use PsrComponents\Async\Semaphore;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Record\Cname;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;

/** @internal */
final class Questions
{
    private const int STEPS = 8;

    private bool $closed = false;

    private readonly Semaphore $permits;

    /** @var array<string, Condition> */
    private array $flights = [];

    /** @var array<int, Trace> */
    private array $traces = [];

    /** @var array<int, int> */
    private array $tasks = [];

    /** @var array<int, bool> */
    private array $led = [];

    /** @var array<int, Outcome> */
    private array $outcomes = [];

    public function __construct(private readonly Client $client, private readonly Reports $reports, int $limit = 32, private readonly ?Cache $cache = null)
    {
        $this->permits = new Semaphore($limit);
    }

    public function ask(string $name, int $type, Trace $trace): Outcome
    {
        $cached = $this->closed ? null : $this->cache?->get($name, $type);

        if ($cached instanceof Outcome) {
            $this->reports->question($cached);

            return $cached;
        }

        $key = $type . ' ' . strtolower($name);
        $flight = $this->flights[$key] ??= $this->start();
        $line = spl_object_id($flight);
        ++$this->tasks[$line];
        $trace->link($this->traces[$line]);

        try {
            while (true) {
                $outcome = $this->outcomes[$line] ?? null;

                if ($outcome instanceof Outcome) {
                    return $outcome;
                }

                if ($this->closed) {
                    throw new ResolverClosed();
                }

                if (!$this->led[$line]) {
                    return $this->lead($key, $flight, $name, $type);
                }

                $flight->wait();
            }
        } finally {
            $this->leave($key, $flight);
        }
    }

    public function close(): void
    {
        $this->closed = true;
        $this->client->close();

        foreach ($this->flights as $flight) {
            $flight->wakeAll();
        }
    }

    private function start(): Condition
    {
        $flight = new Condition();
        $line = spl_object_id($flight);
        $this->traces[$line] = new Trace();
        $this->tasks[$line] = 0;
        $this->led[$line] = false;

        return $flight;
    }

    private function lead(string $key, Condition $flight, string $name, int $type): Outcome
    {
        $line = spl_object_id($flight);
        $this->led[$line] = true;
        $outcome = null;

        try {
            $outcome = $this->follow($name, $type, $this->traces[$line]);
        } finally {
            if (!$outcome instanceof Outcome) {
                $this->led[$line] = false;
            }
        }

        $this->outcomes[$line] = $outcome;
        unset($this->flights[$key]);
        $flight->wakeAll();
        $this->cache?->put($outcome);
        $this->reports->question($outcome);

        return $outcome;
    }

    private function leave(string $key, Condition $flight): void
    {
        $line = spl_object_id($flight);

        if (--$this->tasks[$line] > 0) {
            if (!$this->led[$line] && !isset($this->outcomes[$line])) {
                $flight->wake();
            }

            return;
        }

        if (($this->flights[$key] ?? null) === $flight) {
            unset($this->flights[$key]);
        }

        unset($this->traces[$line], $this->tasks[$line], $this->led[$line], $this->outcomes[$line]);
    }

    private function follow(string $name, int $type, Trace $trace): Outcome
    {
        $asked = $name;
        $seen = [strtolower($name) => true];
        $steps = 0;
        $chain = [];

        while (true) {
            $reply = $this->permits->hold(fn(): Reply => $this->client->ask($asked, $type, $trace));
            $message = $reply->message;

            if (!$message instanceof Message) {
                return new Outcome($name, $type, Source::Server, $reply->server, $reply->seconds, failure: $reply->failure, ttl: Lifetime::of(null, $reply->failure, []));
            }

            if ($type === 5 || $type === 255) {
                $records = self::owned($message->answers, $asked, $type === 5 ? 5 : null);
                $ttl = Lifetime::of($message, null, $records);

                return new Outcome($name, $type, Source::Server, $reply->server, $reply->seconds, self::capped($records, $ttl), $message->rcode !== 3, ttl: $ttl);
            }

            $at = $asked;
            $records = self::owned($message->answers, $at, $type);

            while ($records === [] && ($alias = self::alias($message->answers, $at)) instanceof Cname) {
                if (++$steps > self::STEPS) {
                    return self::failed($name, $type, $reply->server, $reply->seconds, $trace, Trace::CHAIN);
                }

                $at = $alias->target;

                if (isset($seen[strtolower($at)])) {
                    return self::failed($name, $type, $reply->server, $reply->seconds, $trace, Trace::LOOP);
                }

                $seen[strtolower($at)] = true;
                $chain[] = $alias;
                $records = self::owned($message->answers, $at, $type);
            }

            if ($records !== [] || $at === $asked || $message->rcode !== 0 || self::zone($message->authority, $at)) {
                $ttl = Lifetime::of($message, null, [...$chain, ...$records]);

                return new Outcome($name, $type, Source::Server, $reply->server, $reply->seconds, self::capped($records, $ttl), $message->rcode !== 3, ttl: $ttl);
            }

            $asked = $at;
        }
    }

    /**
     * @param list<RecordInterface> $answers
     * @return list<RecordInterface>
     */
    private static function owned(array $answers, string $name, ?int $type): array
    {
        $owned = [];

        foreach ($answers as $record) {
            if (($type === null || $record->type === $type) && Names::same($record->name, $name)) {
                $owned[] = $record;
            }
        }

        return $owned;
    }

    /**
     * @param list<RecordInterface> $records
     * @return list<RecordInterface>
     */
    private static function capped(array $records, int $ttl): array
    {
        foreach ($records as $at => $record) {
            if ($record->ttl > $ttl) {
                $records[$at] = Records::from($record->name, $record->type, $ttl, $record->data);
            }
        }

        return $records;
    }

    /** @param list<RecordInterface> $answers */
    private static function alias(array $answers, string $name): ?Cname
    {
        foreach ($answers as $record) {
            if ($record instanceof Cname && Names::same($record->name, $name)) {
                return $record;
            }
        }

        return null;
    }

    /** @param list<RecordInterface> $authority */
    private static function zone(array $authority, string $name): bool
    {
        return array_any($authority, static fn(RecordInterface $record): bool => $record->type === 6 && ($record->name === '.' || Names::same($record->name, $name) || str_ends_with(strtolower($name), '.' . strtolower($record->name))));
    }

    private static function failed(string $name, int $type, string $server, float $seconds, Trace $trace, string $outcome): Outcome
    {
        $trace->add($server, $outcome);
        $failure = new LookupFailed($name, $type, $trace->tries());

        return new Outcome($name, $type, Source::Server, $server, $seconds, failure: $failure, ttl: Lifetime::of(null, $failure, []));
    }
}
