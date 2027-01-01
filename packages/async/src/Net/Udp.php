<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Operations;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;

final class Udp
{
    public readonly string $local;

    public readonly ?string $remote;

    private ?string $to = null;

    /** @internal */
    public function __construct(private readonly Socket $socket, private readonly Operations $via, private ?Endpoint $peer = null)
    {
        $this->local = $socket->local;
        $this->remote = $socket->remote;
    }

    public static function bind(string $host, int $port, bool $reusePort = false): self
    {
        return self::open(Endpoint::udp($host, $port, 'host', any: true), $reusePort);
    }

    public static function connect(string $address, int $port): self
    {
        return self::dial(Endpoint::udp($address, $port, 'address'));
    }

    public function send(string $datagram, ?string $to = null, float|int|null $timeout = null): bool
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): bool => $this->send($datagram, $to, $timeout));
        }

        if (($to === null) !== ($this->remote !== null)) {
            throw new InvalidOption('to', $to === null
                ? 'is required on a bound socket; pass the address to send to as receiveFrom() reports it (127.0.0.1:53 or [::1]:53)'
                : 'is refused on a connected socket, which sends only to its peer; leave it out, or bind a socket to send to many peers');
        }

        if ($to !== null && $to !== $this->to) {
            $this->peer = Endpoint::peer($to);
            $this->to = $to;
        }

        $peer = $this->peer;
        $socket = $this->socket;

        if ($timeout === 0 || $timeout === 0.0) {
            return $socket->free(true) && $this->via->send($strand, $socket, $datagram, $peer, 0);
        }

        $until = self::until($timeout);

        if (!$socket->begin($strand, true, $until)) {
            return false;
        }

        try {
            return $this->via->send($strand, $socket, $datagram, $peer, $until);
        } finally {
            $socket->end(true);
        }
    }

    public function receive(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?string
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): ?string => $this->receive($limit, $timeout, $or));
        }

        if ($limit < 1 || $limit > 65_535) {
            throw new InvalidOption('limit', sprintf('must be from 1 to 65535, not %d', $limit));
        }

        $socket = $this->socket;
        $queue = $or?->waiters;

        if ($timeout === 0 || $timeout === 0.0) {
            return $socket->free(false) ? $this->via->receive($strand, $socket, $limit, 0, $queue) : null;
        }

        $until = self::until($timeout);

        if (!$socket->begin($strand, false, $until, $queue)) {
            return null;
        }

        try {
            return $this->via->receive($strand, $socket, $limit, $until, $queue);
        } finally {
            $socket->end(false);
        }
    }

    /** @return array{string, string}|null */
    public function receiveFrom(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?array
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): ?array => $this->receiveFrom($limit, $timeout, $or));
        }

        if ($limit < 1 || $limit > 65_535) {
            throw new InvalidOption('limit', sprintf('must be from 1 to 65535, not %d', $limit));
        }

        $socket = $this->socket;
        $queue = $or?->waiters;
        $until = self::until($timeout);

        if (!$socket->begin($strand, false, $until, $queue)) {
            return null;
        }

        try {
            return $this->via->receiveFrom($strand, $socket, $limit, $until, $queue);
        } finally {
            $socket->end(false);
        }
    }

    public function close(): void
    {
        $this->socket->close();
    }

    private static function until(float|int|null $timeout): ?int
    {
        return $timeout === null ? null : ($timeout === 0 || $timeout === 0.0 ? 0 : Socket::deadline(Options::nanoseconds('timeout', $timeout)));
    }

    private static function open(Endpoint $at, bool $reusePort): self
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): self => self::open($at, $reusePort));
        }

        $operations = $strand->loop->operations();

        return new self($operations->bind($at, $reusePort), $operations);
    }

    private static function dial(Endpoint $to): self
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(static fn(): self => self::dial($to));
        }

        $operations = $strand->loop->operations();
        $socket = $operations->connect($strand, $to, 0);

        return $socket instanceof Socket ? new self($socket, $operations, $to) : throw new ConnectFailed($to->port, [$to->address => 'the system did not connect the socket at once']);
    }
}
