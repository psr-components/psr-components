<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Psr\Clock\ClockInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;

/** @internal */
final class Client
{
    private const float ASIDE = 30.0;

    private bool $closed = false;

    private int $lookups = 0;

    /** @var array<string, float> */
    private array $silent = [];

    private readonly Condition $closing;

    private readonly Streams $streams;

    /** @param Closure(): Config $config */
    public function __construct(private readonly Closure $config, private readonly ClockInterface $clock, private readonly Reports $reports)
    {
        $this->closing = new Condition();
        $this->streams = new Streams($clock);
    }

    public function ask(string $name, int $type, Trace $trace): Reply
    {
        if ($this->closed) {
            throw new ResolverClosed();
        }

        $began = hrtime(true);
        $config = ($this->config)();
        $servers = $this->order($config);
        $server = '';
        $silent = true;

        for ($attempt = 0; $attempt < $config->attempts; ++$attempt) {
            foreach ($servers as [$address, $port]) {
                $server = self::label($address, $port);

                try {
                    $outcome = $this->attempt($address, $port, $name, $type, hrtime(true) + (int) ($config->timeout * 1_000_000_000.0));
                } catch (PeerUnreachable) {
                    $outcome = Trace::UNREACHABLE;
                    $this->aside($server, 'could not be reached');
                } catch (ConnectFailed|InvalidOption) {
                    $outcome = Trace::UNREACHABLE;
                } catch (Lost) {
                    $outcome = Trace::LOST;
                } catch (DescriptorLimit) {
                    $outcome = Trace::DESCRIPTORS;
                } catch (Cancelled $cancelled) {
                    $trace->add($server, Trace::CUT);

                    throw $cancelled;
                }

                if ($outcome instanceof Message) {
                    return new Reply($server, (hrtime(true) - $began) / 1_000_000_000, $outcome);
                }

                $trace->add($server, $outcome);

                if ($outcome === Trace::SILENT) {
                    $this->aside($server, 'did not answer');
                } else {
                    $silent = false;
                }
            }
        }

        $tries = $trace->tries();

        return new Reply($server, (hrtime(true) - $began) / 1_000_000_000, failure: $silent
            ? new LookupTimedOut($name, $type, (float) ($config->attempts * count($servers)) * $config->timeout, $tries)
            : new LookupFailed($name, $type, $tries));
    }

    public function close(): void
    {
        $this->closed = true;
        $this->closing->wakeAll();
        $this->streams->close();
    }

    /** @return list<array{string, int}> */
    private function order(Config $config): array
    {
        $servers = $config->servers;

        if ($config->rotate) {
            $start = $this->lookups++ % count($servers);
            $servers = [...array_slice($servers, $start), ...array_slice($servers, 0, $start)];
        }

        if ($this->silent === []) {
            return $servers;
        }

        $now = (float) $this->clock->now()->format('U.u');
        $this->silent = array_filter($this->silent, static fn(float $since): bool => $now - $since < self::ASIDE);
        $asked = [];
        $aside = [];

        foreach ($servers as $server) {
            if (isset($this->silent[self::label(...$server)])) {
                $aside[] = $server;
            } else {
                $asked[] = $server;
            }
        }

        return [...$asked, ...$aside];
    }

    private function aside(string $server, string $why): void
    {
        $now = (float) $this->clock->now()->format('U.u');
        $since = $this->silent[$server] ?? null;
        $this->silent[$server] = $now;

        if ($since === null || $now - $since >= self::ASIDE) {
            $this->reports->warning("The name server {server} {$why} and is asked after the others for {seconds} seconds.", ['server' => $server, 'seconds' => 30]);
        }
    }

    private function attempt(string $address, int $port, string $name, int $type, int $until): Message|string
    {
        $udp = Udp::connect($address, $port);

        try {
            for ($edns = true; ; $edns = false) {
                $id = random_int(0, 65_535);
                $query = Encoder::query($id, $name, $type, $edns);
                $udp->send($query, null, self::left($until));

                do {
                    $left = self::left($until);
                    $bytes = $this->closed ? null : $udp->receive(65_535, $left, $this->closing);
                    $flags = $bytes === null ? null : self::flags($bytes, $id, $name, $type);
                } while ($bytes !== null && $flags === null && $left > 0.0);

                if ($this->closed) {
                    throw new ResolverClosed();
                }

                if ($bytes === null || $flags === null) {
                    return Trace::SILENT;
                }

                if (($flags & 0x0200) !== 0) {
                    $bytes = $this->streams->exchange($address, $port, $id, $query, $until);

                    if ($bytes === null) {
                        return Trace::SILENT;
                    }

                    if (self::flags($bytes, $id, $name, $type) === null) {
                        return Trace::MALFORMED;
                    }
                }

                try {
                    $message = Decoder::message($bytes);
                } catch (Malformed) {
                    return Trace::MALFORMED;
                }

                if ($message->rcode !== 1 || !$edns) {
                    return match ($message->rcode) {
                        0, 3 => $message,
                        1 => Trace::FORMAT,
                        2 => Trace::FAILURE,
                        5 => Trace::REFUSED,
                        default => 'response code ' . $message->rcode,
                    };
                }
            }
        } finally {
            $udp->close();
        }
    }

    private static function flags(string $bytes, int $id, string $name, int $type): ?int
    {
        $peek = Decoder::peek($bytes);

        return $peek !== null && ($peek[1] & 0x8000) !== 0 && $peek[0] === $id && $peek[3] === $type && Names::same($peek[2], $name) ? $peek[1] : null;
    }

    private static function label(string $address, int $port): string
    {
        return str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";
    }

    private static function left(int $until): float
    {
        return max(0, $until - hrtime(true)) / 1_000_000_000;
    }
}
