<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;
use Throwable;

final class Connection
{
    public readonly string $local;

    public readonly string $remote;

    public ?TlsInfo $tls {
        get => $this->socket->tls;
    }

    /** @internal */
    public function __construct(private readonly Socket $socket)
    {
        $this->local = $socket->local;
        $this->remote = (string) $socket->remote;
    }

    public function read(int $limit = 65_536, float|int|null $timeout = null): ?string
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): ?string => $this->read($limit, $timeout));
        }

        if ($limit < 1) {
            throw new InvalidOption('limit', sprintf('must be at least 1, not %d', $limit));
        }

        $socket = $this->socket;
        $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);

        if (!$socket->begin($strand, false, $until)) {
            return null;
        }

        try {
            if ($socket->lost) {
                throw new ConnectionLost($this->remote);
            }

            return $socket->ended ? '' : $socket->via->read($strand, $socket, $limit, $until);
        } finally {
            $socket->end(false);
        }
    }

    public function write(string $bytes, float|int|null $timeout = null): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(function () use ($bytes, $timeout): void {
                $this->write($bytes, $timeout);
            });

            return;
        }

        $socket = $this->socket;
        $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);

        if (!$socket->begin($strand, true, $until)) {
            throw new TimedOut((float) $timeout, 'write');
        }

        $length = strlen($bytes);
        $offset = 0;

        try {
            if ($socket->lost || $socket->gone) {
                throw new ConnectionLost($this->remote);
            }

            if ($socket->cut) {
                throw new ConnectionLost($this->remote, cut: true);
            }

            if ($socket->owed !== '' && $bytes !== '') {
                self::refuseUnowed($socket, $bytes);
                $owed = $socket->owed;
                $handed = strlen($owed);

                while ($offset < $handed) {
                    $written = $socket->via->write($strand, $socket, $owed, $offset, $until);

                    if ($written === 0) {
                        throw new TimedOut((float) $timeout, 'write');
                    }

                    $offset += $written;
                }

                $socket->owed = '';
            }

            while ($offset < $length) {
                $written = $socket->via->write($strand, $socket, $bytes, $offset, $until);

                if ($written === 0) {
                    throw new TimedOut((float) $timeout, 'write');
                }

                $offset += $written;
            }
        } finally {
            if ($offset > 0 && $offset < $length) {
                $socket->cut = true;
            }

            $socket->narrowed = false;
            $socket->end(true);
        }
    }

    public function writeSome(string $bytes, float|int|null $timeout = null): int
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): int => $this->writeSome($bytes, $timeout));
        }

        $socket = $this->socket;
        $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null);

        if ($bytes === '' || !$socket->begin($strand, true, $until)) {
            return 0;
        }

        $length = strlen($bytes);
        $taken = 0;
        $handed = 0;

        try {
            if ($socket->lost || $socket->gone) {
                throw new ConnectionLost($this->remote);
            }

            if ($socket->cut) {
                throw new ConnectionLost($this->remote, cut: true);
            }

            $owed = $socket->owed;

            if ($owed === '') {
                $handed = min($length, Socket::CHUNK);
                $taken = $socket->via->write($strand, $socket, $bytes, 0, $until);
            } else {
                self::refuseUnowed($socket, $bytes);
                $handed = strlen($owed);
                $taken = $socket->via->write($strand, $socket, $owed, 0, $until);

                if ($taken === $handed && $taken < $length) {
                    $handed += min($length - $taken, Socket::CHUNK);

                    try {
                        $taken += $socket->via->write($strand, $socket, $bytes, $taken, 0);
                    } catch (ConnectionLost) {
                        $handed = $taken;
                    }
                }
            }

            return $taken;
        } finally {
            if ($handed > 0) {
                $socket->owed = $taken < $handed ? self::owed($socket, $bytes, $taken, $handed) : '';
                $socket->cut = false;
            }

            $socket->end(true);
        }
    }

    public function secure(TlsClient|TlsServer $tls, float|int|null $timeout = null): void
    {
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            Loop::outside(function () use ($tls, $timeout): void {
                $this->secure($tls, $timeout);
            });

            return;
        }

        $socket = $this->socket;
        $this->handshake($strand, $tls, Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout), $socket->clocked ? $strand->loop : null), $timeout);
    }

    /** @internal */
    public function handshake(Strand $strand, TlsClient|TlsServer $tls, ?int $until, float|int|null $timeout): void
    {
        $socket = $this->socket;
        $held = 0;
        $info = null;

        try {
            if ($socket->begin($strand, false, $until)) {
                $held = 1;

                if ($socket->begin($strand, true, $until)) {
                    $held = 2;

                    if ($socket->tls instanceof TlsInfo) {
                        throw new InvalidOption('tls', 'is already in effect on this connection; secure a connection once, right after it opens or when its protocol upgrades');
                    }

                    if ($socket->owed !== '') {
                        throw new InvalidOption('tls', sprintf('cannot start while the %d bytes the last writeSome() left uncounted on this connection are still owed; finish the short write first by offering the unwritten remainder, then secure the connection', strlen($socket->owed)));
                    }

                    $socket->tls = $socket->via->handshake($strand, $socket, $tls, $until);
                    $info = $socket->tls;
                }
            }
        } catch (InvalidOption|MissingExtension $refused) {
            throw $refused;
        } catch (Throwable $failed) {
            $socket->close();

            throw $failed;
        } finally {
            if ($held === 2) {
                $socket->end(true);
            }

            if ($held > 0) {
                $socket->end(false);
            }
        }

        if (!$info instanceof TlsInfo) {
            $socket->close();

            throw new TimedOut((float) $timeout, 'handshake');
        }
    }

    public function close(): void
    {
        $this->socket->close();
    }

    private static function owed(Socket $socket, string $bytes, int $taken, int $handed): string
    {
        if ($socket->narrowed) {
            $socket->narrowed = false;
            $handed = Socket::RECORD;
        }

        return $taken < $handed ? substr($bytes, $taken, min(Socket::RECORD, $handed - $taken)) : '';
    }

    private static function refuseUnowed(Socket $socket, string $bytes): void
    {
        if (!str_starts_with($bytes, $socket->owed)) {
            throw new InvalidOption('bytes', sprintf('must begin with the %d bytes the last writeSome() left uncounted on this connection, since the connection may already hold part of them; offer the unwritten remainder first, then any new bytes', strlen($socket->owed)));
        }
    }
}
