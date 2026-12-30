<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Attempts;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;
use Throwable;

final class Tcp
{
    /** @param string|array<mixed> $address */
    public static function connect(string|array $address, int $port, ?TlsClient $tls = null, float|int|null $timeout = null): Connection
    {
        if ($address === []) {
            throw new InvalidOption('address', 'takes an IP address or a list of at least one; resolve a host name to its addresses with psr-components/dns first');
        }

        return self::dial(array_map(static fn(mixed $each): Endpoint => is_string($each)
            ? Endpoint::tcp($each, $port, 'address')
            : throw new InvalidOption('address', sprintf('takes IP addresses as strings, not %s; resolve a host name to its addresses with psr-components/dns first', get_debug_type($each))), is_string($address) ? [$address] : array_values($address)), $tls, $timeout);
    }

    public static function listen(string $host, int $port, int $backlog = 4_096, bool $reusePort = false): Listener
    {
        return self::open(Endpoint::tcp($host, $port, 'host', any: true), $backlog, $reusePort);
    }

    /** @param non-empty-list<Endpoint> $to */
    private static function dial(array $to, ?TlsClient $tls, float|int|null $timeout): Connection
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): Connection => self::dial($to, $tls, $timeout));
        }

        $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout));
        $outcome = Attempts::race($strand->loop->operations(), $to, $until);

        if (!$outcome instanceof Socket) {
            throw new TimedOut((float) $timeout, 'connect', $outcome);
        }

        $connection = new Connection($outcome);

        if ($tls instanceof TlsClient) {
            try {
                $connection->handshake($strand, $tls, $until, $timeout);
            } catch (Throwable $failed) {
                $connection->close();

                throw $failed;
            }
        }

        return $connection;
    }

    private static function open(Endpoint $at, int $backlog, bool $reusePort): Listener
    {
        if ($backlog < 1) {
            throw new InvalidOption('backlog', sprintf('must be at least 1, not %d', $backlog));
        }

        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): Listener => self::open($at, $backlog, $reusePort));
        }

        $operations = $strand->loop->operations();

        return new Listener($operations->listen($at, $backlog, $reusePort), $operations);
    }
}
