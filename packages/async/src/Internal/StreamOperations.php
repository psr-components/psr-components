<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;
use Override;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Async\Net\TlsServer;
use SensitiveParameterValue;

/** @internal */
final readonly class StreamOperations implements Operations
{
    private const string UNANSWERED = 'refused or unreachable';

    private const string UNKNOWN = 'the system reported an error on the socket, and which one is not known on the first receive of a socket or without ext-sockets';

    private const int FIRST_PAUSE = 1_000_000;

    private const int LONGEST_PAUSE = 50_000_000;

    private const int UNPACED_TRIES = 128;

    private const int LONGEST_BACKOFF = 63;

    /** @var Closure(): bool */
    private Closure $quiet;

    public function __construct(private string $family = PHP_OS_FAMILY, private int $patience = ClientHello::PATIENCE, private bool $exclusive = PHP_VERSION_ID < 80_600)
    {
        $this->quiet = static fn(): bool => true;
    }

    /** @param resource $stream */
    public function adopt(mixed $stream, ?string $path = null): Socket
    {
        $socket = $this->own($stream, (string) stream_socket_get_name($stream, true));

        if ($path !== null) {
            $socket->path = $path;
            $socket->maker = (int) getmypid();
            $socket->made = self::entry($path);
        }

        return $socket;
    }

    #[Override]
    public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
    {
        PollDriver::shed();
        $uri = $to->uri();
        $context = stream_context_create($to->kind === Kind::Tcp ? ['socket' => ['tcp_nodelay' => true]] : []);
        [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_client($uri, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context));

        if (!is_resource($stream)) {
            throw new ConnectFailed($to->port, [$to->address => self::reason($warnings, self::UNANSWERED)]);
        }

        $dialing = new Socket($this, $stream, '', $to->label);

        try {
            $peer = $until === 0 ? stream_socket_get_name($stream, true) : false;

            for (;;) {
                if ($peer !== false) {
                    $dialing->stream = null;

                    return $this->own($stream, $peer);
                }

                if (!$this->wait($strand, $dialing, true, $until)) {
                    return null;
                }

                $peer = stream_socket_get_name($stream, true);

                if ($peer === false && ($until === null || hrtime(true) < $until)) {
                    throw new ConnectFailed($to->port, [$to->address => $this->unanswered($stream)]);
                }
            }
        } finally {
            $dialing->close();
        }
    }

    #[Override]
    public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
    {
        PollDriver::shed();
        $file = $at->kind === Kind::Unix ? self::file($at->address) : null;

        if ($file !== null && self::entry($file) !== null) {
            throw new ListenFailed($at->label, 'a file is already there; remove it if no server uses it, or choose another path');
        }

        $options = ['backlog' => $backlog];

        if ($at->kind === Kind::Tcp) {
            $options['tcp_nodelay'] = true;

            if (str_contains($at->address, ':')) {
                $options['ipv6_v6only'] = true;
            }
        }

        if ($reusePort) {
            $options['so_reuseport'] = true;
        }

        $uri = $at->uri();
        $context = stream_context_create(['socket' => $options]);
        [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context));

        if (!is_resource($stream)) {
            throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
        }

        return $this->adopt($stream, $file);
    }

    #[Override]
    public function bind(Endpoint $at, bool $reusePort): Socket
    {
        PollDriver::shed();

        if (!$reusePort && $this->exclusive && !Extensions::missing('sockets')) {
            return $this->own(self::alone($at), null);
        }

        $options = ['so_reuseaddr' => false];

        if (str_contains($at->address, ':')) {
            $options['ipv6_v6only'] = true;
        }

        if ($reusePort) {
            $options['so_reuseport'] = true;
        }

        $uri = $at->uri();
        $context = stream_context_create(['socket' => $options]);
        [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND, $context));

        if (!is_resource($stream)) {
            throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
        }

        return $this->own($stream, null);
    }

    #[Override]
    public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool
    {
        /** @var resource $stream */
        $stream = $socket->stream;
        $imported = $socket->imported;
        $address = $to instanceof Endpoint && $socket->remote === null ? $to->label : '';
        $fulls = 0;
        $unstamped = null;

        for (;;) {
            if ($imported instanceof \Socket) {
                set_error_handler($this->quiet);

                try {
                    $sent = socket_send($imported, $datagram, strlen($datagram), 0);
                } finally {
                    restore_error_handler();
                }

                if ($sent !== false) {
                    return true;
                }

                $error = socket_last_error($imported);
                $warning = socket_strerror($error);
                $long = $error === SOCKET_EMSGSIZE;
                $full = $error === SOCKET_EWOULDBLOCK || $error === SOCKET_ENOBUFS;
            } else {
                Warnings::start();

                try {
                    $sent = stream_socket_sendto($stream, $datagram, 0, $address);
                } finally {
                    $caught = Warnings::stop();
                }

                if (is_int($sent) && $sent >= 0) {
                    return true;
                }

                $warning = trim((string) preg_replace('/\A\w+\(\): /', '', array_pop($caught) ?? ''));
                $long = Warnings::tooLong($warning);
                $full = Warnings::full($warning);
            }

            if ($long) {
                if ($unstamped !== null) {
                    $socket->reportedIn = $unstamped;

                    throw new InvalidOption('datagram', sprintf('is %d bytes, more than this socket sends in one datagram (%s); send smaller datagrams', strlen($datagram), $warning));
                }

                $unstamped = $socket->reportedIn;
                $socket->reportedIn = Loop::$polls;

                continue;
            }

            if (!$full) {
                $socket->reportedIn = Loop::$polls;

                if ($to instanceof Endpoint) {
                    throw new PeerUnreachable($to->address, $to->port ?? 0, $warning);
                }

                throw self::unreachable($socket, $warning);
            }

            if (!self::pause($strand, $socket, $fulls, $until)) {
                return false;
            }

            if (!$this->wait($strand, $socket, true, $until, blocked: $fulls === 0)) {
                return false;
            }

            ++$fulls;
        }
    }

    #[Override]
    public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?string
    {
        if ($socket->remote === null) {
            return $this->receiveFrom($strand, $socket, $limit, $until, $or)[0] ?? null;
        }

        $imported = $socket->imported;

        if ($imported === null) {
            if ($socket->received) {
                /** @var resource $stream */
                $stream = $socket->stream;
                $imported = Extensions::missing('sockets') ? false : socket_import_stream($stream);
                $socket->imported = $imported;
            } else {
                $socket->received = true;
            }
        }

        $told = $until === 0 ? false : self::heed($strand, $socket, $until, $or);

        if ($told === null) {
            return null;
        }

        if (!$imported instanceof \Socket) {
            /** @var resource $stream */
            $stream = $socket->stream;

            for (;;) {
                $stale = $told && $socket->reportedIn >= $strand->polled;
                $readable = $told && !$stale ? true : $strand->loop->readable($stream);

                if ($readable !== false) {
                    $datagram = @stream_socket_recvfrom($stream, $limit);

                    if ($datagram !== false) {
                        return $datagram;
                    }

                    if ($readable === true && (!$told || $stale || $strand->loop->flagged($stream) !== false)) {
                        throw self::unreachable($socket, self::UNKNOWN);
                    }
                }

                if (!$told) {
                    return null;
                }

                $told = self::heed($strand, $socket, $until, $or, true);

                if ($told === null) {
                    return null;
                }
            }
        }

        for (;;) {
            set_error_handler($this->quiet);

            try {
                $length = socket_recv($imported, $datagram, $limit, 0);
            } finally {
                restore_error_handler();
            }

            if ($length !== false) {
                return self::text($datagram);
            }

            $error = socket_last_error($imported);

            if ($error !== SOCKET_EWOULDBLOCK) {
                throw self::unreachable($socket, socket_strerror($error));
            }

            if ($until === 0 || !$this->wait($strand, $socket, false, $until, $or, true)) {
                return null;
            }
        }
    }

    #[Override]
    public function receiveFrom(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array
    {
        $remote = $socket->remote;

        if ($remote !== null) {
            $datagram = $this->receive($strand, $socket, $limit, $until, $or);

            return $datagram === null ? null : [$datagram, $remote];
        }

        /** @var resource $stream */
        $stream = $socket->stream;

        if (self::heed($strand, $socket, $until, $or) === null) {
            return null;
        }

        for (;;) {
            $datagram = @stream_socket_recvfrom($stream, $limit, 0, $from);

            if ($datagram !== false) {
                return [$datagram, self::text($from)];
            }

            if (!$this->wait($strand, $socket, false, $until, $or, true)) {
                return null;
            }
        }
    }

    #[Override]
    public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    {
        if ($until === 0) {
            return $this->take($listener);
        }

        /** @var resource $stream */
        $stream = $listener->stream;
        $run = 0;

        for (;;) {
            if ($run === 0 && !$this->wait($strand, $listener, false, $until)) {
                return null;
            }

            $accepted = $this->take($listener);

            if ($accepted instanceof Socket) {
                return $accepted;
            }

            $readable = $strand->loop->ready($stream, false, 0);
            self::ensureOpen($listener);

            $run = $readable ? $run + 1 : 0;

            if ($run > 0 && !self::pause($strand, $listener, $run - self::UNPACED_TRIES, $until)) {
                return null;
            }
        }
    }

    #[Override]
    public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    {
        /** @var resource $stream */
        $stream = $socket->stream;

        $secured = $socket->tls instanceof TlsInfo;
        $waited = $socket->waitsFirst > 0 && $until !== 0 && ($until === null || $until > hrtime(true));

        if ($waited) {
            --$socket->waitsFirst;
            $this->wait($strand, $socket, false, $until);
        }

        for (;;) {
            if ($secured) {
                Warnings::start();

                try {
                    $bytes = fread($stream, $limit);
                } finally {
                    $caught = Warnings::stop();
                }
            } else {
                $caught = [];
                $bytes = @fread($stream, $limit);
            }

            if ($bytes === false || ($bytes === '' && $caught !== [])) {
                $socket->lost = true;

                throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
            }

            if ($bytes !== '') {
                if (!$waited) {
                    $socket->waitsFirst = 0;
                    $socket->backoff = 0;
                } elseif (strlen($bytes) === $limit) {
                    $socket->waitsFirst = 0;
                }

                return $bytes;
            }

            if ((stream_get_meta_data($stream) + ['eof' => true])['eof']) {
                $socket->ended = true;

                return '';
            }

            if (!$this->wait($strand, $socket, false, $until, blocked: true)) {
                return null;
            }

            if (!$waited) {
                $socket->backoff = min(self::LONGEST_BACKOFF, $socket->backoff * 2 + 1);
                $socket->waitsFirst = $socket->backoff;
            }

            $waited = true;
        }
    }

    #[Override]
    public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    {
        /** @var resource $stream */
        $stream = $socket->stream;
        $chunk = $offset === 0 && strlen($bytes) <= Socket::CHUNK ? $bytes : substr($bytes, $offset, Socket::CHUNK);
        $taken = false;
        $run = 0;

        try {
            for (;;) {
                Warnings::start();

                try {
                    $written = fwrite($stream, $chunk);
                } finally {
                    $caught = Warnings::stop();
                }

                if ($written === false || ($written === 0 && $caught !== [])) {
                    $socket->gone = true;

                    throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
                }

                if ($written > 0) {
                    $taken = false;

                    return $written;
                }

                if ($taken) {
                    $writable = $strand->loop->ready($stream, true, 0);
                    self::ensureOpen($socket);

                    if ($writable) {
                        if (!self::pause($strand, $socket, ++$run - self::UNPACED_TRIES, $until)) {
                            return 0;
                        }

                        continue;
                    }

                    $run = 0;
                }

                $taken = $socket->tls instanceof TlsInfo;

                if (!$this->wait($strand, $socket, true, $until, blocked: true)) {
                    return 0;
                }

                if ($taken && $offset === 0 && strlen($chunk) > Socket::RECORD) {
                    $chunk = substr($chunk, 0, Socket::RECORD);
                    $socket->narrowed = true;
                }
            }
        } finally {
            if ($taken) {
                $socket->cut = true;
            }
        }
    }

    #[Override]
    public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string
    {
        /** @var resource $stream */
        $stream = $socket->stream;
        $step = 0;

        for (;;) {
            Warnings::start();

            try {
                $bytes = stream_socket_recvfrom($stream, ClientHello::LONGEST, STREAM_PEEK);
            } finally {
                Warnings::stop();
            }

            if ($bytes === false) {
                if (stream_socket_get_name($stream, true) === false) {
                    $socket->lost = true;

                    throw new ConnectionLost((string) $socket->remote);
                }

                if (!$this->wait($strand, $socket, false, $until)) {
                    return null;
                }

                continue;
            }

            if ($bytes === '' || strlen($bytes) >= $length) {
                return $bytes;
            }

            if (!self::pause($strand, $socket, ++$step, $until)) {
                return null;
            }
        }
    }

    #[Override]
    public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    {
        /** @var resource $stream */
        $stream = $socket->stream;

        if (!str_starts_with(stream_get_meta_data($stream)['stream_type'], 'tcp_socket')) {
            throw new InvalidOption('tls', 'runs over TCP only, and this connection is not a TCP connection; PHP cannot run TLS over a Unix socket');
        }

        if (Extensions::missing('openssl')) {
            throw new MissingExtension('openssl');
        }

        $remote = (string) $socket->remote;

        if ($tls instanceof TlsClient) {
            $host = trim(substr($remote, 0, (int) strrpos($remote, ':')), '[]');
            $address = inet_pton($host) === false ? null : $host;
            $policy = TlsPolicy::client($tls, $address);
            $shared = stream_context_get_options($stream);
            TlsPolicy::refuseInherited($policy, is_array($shared['ssl'] ?? null) ? array_keys($shared['ssl']) : []);
            $methods = TlsPolicy::CLIENT;
            $sealed = null;
            $peer = (string) ($tls->name ?? $address);
            $unread = false;
        } else {
            try {
                $hello = $this->hello($strand, $socket, $until);
            } catch (ConnectionLost) {
                throw new TlsFailed($remote, 'the client reset the connection before it sent its hello');
            }

            if ($hello === false) {
                if ($until !== null && ($until === 0 || hrtime(true) >= $until)) {
                    return null;
                }

                $hello = null;
            }

            if ($hello instanceof ClientHello && $tls->alpn !== [] && $hello->protocols !== [] && array_intersect($tls->alpn, $hello->protocols) === []) {
                throw new TlsFailed($remote, sprintf('the client offered only %s and this server speaks only %s, so it closed the connection before the handshake; add a protocol both sides speak', Quote::names($hello->protocols), Quote::names($tls->alpn)));
            }

            $certificate = $tls->choose($hello?->name);
            $policy = TlsPolicy::server($tls, $certificate);
            $methods = TlsPolicy::SERVER;
            $sealed = $certificate->passphrase;
            $peer = '';
            $unread = !$hello instanceof ClientHello && $tls->alpn !== [];
        }

        $again = false;

        for (;;) {
            Warnings::start();

            try {
                stream_context_set_options($stream, ['ssl' => $sealed instanceof SensitiveParameterValue ? $policy + ['passphrase' => $sealed->getValue() ?? ''] : $policy]);
                $done = stream_socket_enable_crypto($stream, true, $methods);
            } finally {
                $warnings = Warnings::stop();
            }

            if ($done === true) {
                $crypto = self::crypto($stream);
                $alpn = $crypto['alpn_protocol'] ?? null;

                if ($unread && $alpn === null) {
                    throw new TlsFailed($remote, sprintf("the client's hello could not be read and no protocol was agreed, so this server closed the connection rather than serve a client that may not speak %s; the client must offer one of them", Quote::names($tls->alpn)));
                }

                return new TlsInfo((string) ($crypto['protocol'] ?? ''), (string) ($crypto['cipher_name'] ?? ''), $alpn === null ? null : (string) $alpn);
            }

            if ($done === false) {
                $legacy = $tls instanceof TlsClient && !$tls->legacy && array_any($warnings, Warnings::handshakeFailure(...));

                throw new TlsFailed($remote, self::refusal($warnings, $tls, $peer, $legacy), $legacy);
            }

            if ($until === 0) {
                return null;
            }

            $writable = $strand->loop->ready($stream, true, 0);
            self::ensureOpen($socket);

            if ($writable && !$again) {
                $again = true;

                continue;
            }

            $again = false;

            if (!$this->wait($strand, $socket, !$writable, $until, blocked: true)) {
                return null;
            }
        }
    }

    #[Override]
    public function close(Socket $socket): void
    {
        $socket->imported = null;
        $stream = $socket->stream;
        $file = self::mine($socket);

        if (is_resource($stream)) {
            if ($socket->tls instanceof TlsInfo) {
                Unread::drain($stream);
            }

            fclose($stream);
        }

        if ($file !== null) {
            Warnings::collect(static fn(): bool => unlink($file));
        }
    }

    private static function mine(Socket $socket): ?string
    {
        $path = $socket->path;

        return $path !== null && $socket->made !== null && $socket->maker === getmypid() && self::entry($path) === $socket->made ? $path : null;
    }

    private static function file(string $path): string
    {
        $here = getcwd();

        return str_starts_with($path, '/') ? $path : ($here === false ? '.' : $here) . '/' . $path;
    }

    private static function entry(string $file): ?string
    {
        clearstatcache(true, $file);
        Warnings::start();

        try {
            $entry = lstat($file);
        } finally {
            Warnings::stop();
        }

        return $entry === false ? null : sprintf('%d:%d', $entry['dev'], $entry['ino']);
    }

    /** @return resource */
    private static function alone(Endpoint $at): mixed
    {
        Warnings::start();

        try {
            $made = self::made($at);
        } finally {
            Warnings::stop();
        }

        return is_string($made) ? throw new ListenFailed($at->label, $made) : $made;
    }

    /** @return resource|string */
    private static function made(Endpoint $at): mixed
    {
        $six = str_contains($at->address, ':');
        $socket = socket_create($six ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
        $stream = $socket instanceof \Socket
            && (!$six || socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 1))
            && socket_bind($socket, $at->address, $at->port ?? 0)
            && socket_set_nonblock($socket)
                ? socket_export_stream($socket)
                : false;

        if (is_resource($stream)) {
            return $stream;
        }

        $error = $socket instanceof \Socket ? socket_last_error($socket) : socket_last_error();

        if ($socket instanceof \Socket) {
            socket_close($socket);
        }

        return socket_strerror($error);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @param resource $stream */
    private function own(mixed $stream, ?string $remote): Socket
    {
        stream_set_blocking($stream, false);
        stream_set_read_buffer($stream, 0);

        return new Socket($this, $stream, (string) stream_socket_get_name($stream, false), $remote);
    }

    private function take(Socket $listener): ?Socket
    {
        PollDriver::shed();
        /** @var resource $stream */
        $stream = $listener->stream;
        Warnings::start();

        try {
            $accepted = stream_socket_accept($stream, 0);
        } finally {
            $caught = Warnings::stop();
        }

        if ($accepted !== false) {
            return $this->adopt($accepted);
        }

        $warning = array_pop($caught) ?? '';

        if (Warnings::exhausted($warning)) {
            throw new ListenFailed($listener->local, $warning, accepting: true);
        }

        return null;
    }

    private function hello(Strand $strand, Socket $socket, ?int $until): ClientHello|false|null
    {
        if ($this->peek($strand, $socket, 1, $until) === null) {
            return false;
        }

        $patience = Loop::after(hrtime(true), $this->patience);
        $looking = $until === null ? $patience : min($until, $patience);
        $length = 5;

        for (;;) {
            $bytes = $this->peek($strand, $socket, $length, $looking);

            if ($bytes === null) {
                return false;
            }

            $span = ClientHello::span($bytes);

            if ($span === null || strlen($bytes) < $length) {
                return null;
            }

            if (strlen($bytes) >= $span) {
                return ClientHello::read(substr($bytes, 0, $span));
            }

            $length = $span;
        }
    }

    /**
     * @param resource $stream
     * @return array<string, int|string>
     */
    private static function crypto(mixed $stream): array
    {
        return stream_get_meta_data($stream)['crypto'] ?? [];
    }

    /** @param list<string> $warnings */
    private static function refusal(array $warnings, TlsClient|TlsServer $tls, string $peer, bool $legacy): string
    {
        $reason = $warnings === [] ? 'the peer ended the connection' : implode('; ', array_map(static fn(string $warning): string => (string) preg_replace(['/\Astream_socket_enable_crypto\(\): /', '/\s+/'], ['', ' '], self::line($warning)), $warnings));

        if ($legacy || $tls instanceof TlsServer || !$tls->verify) {
            return $reason;
        }

        return $tls->name === null
            ? sprintf('%s; with no name given, the certificate had to name the address connected to, %s: pass the host name to TlsClient if the certificate is for a name', $reason, $peer)
            : sprintf('%s; the certificate had to be valid for %s', $reason, $peer);
    }

    private static function line(string $warning): string
    {
        return Quote::text((string) preg_replace('/\s*\n(?=error:)/', ' ', $warning));
    }

    /** @param list<string> $warnings */
    private static function reason(array $warnings, string $otherwise): string
    {
        return preg_match('/\(([^()]+)\)\z/', (string) array_pop($warnings), $match) === 1 ? $match[1] : $otherwise;
    }

    /** @param resource $stream */
    private function unanswered(mixed $stream): string
    {
        if ($this->family !== 'Linux') {
            return self::UNANSWERED;
        }

        [, $caught] = Warnings::collect(static fn(): int|false => fwrite($stream, "\0"));

        return preg_match('/errno=\d+ (.+)\z/', (string) array_pop($caught), $match) === 1 ? $match[1] : self::UNANSWERED;
    }

    private static function heed(Strand $strand, Socket $socket, ?int $until, ?Queue $or, bool $blocked = false): ?bool
    {
        /** @var resource $stream */
        $stream = $socket->stream;

        if ($until === null) {
            $told = $strand->loop->ready($stream, false, null, $or, $blocked);
        } elseif ($until !== 0 && ($left = $until - hrtime(true)) > 0) {
            $told = $strand->loop->ready($stream, false, $left, $or, $blocked);
        } else {
            return false;
        }

        if ($socket->closed) {
            throw new SocketClosed();
        }

        return $told || !$or instanceof Queue ? $told : null;
    }

    private static function unreachable(Socket $socket, string $reason): PeerUnreachable
    {
        $peer = (string) $socket->remote;
        $cut = (int) strrpos($peer, ':');

        return new PeerUnreachable(trim(substr($peer, 0, $cut), '[]'), (int) substr($peer, $cut + 1), $reason);
    }

    private function wait(Strand $strand, Socket $socket, bool $write, ?int $until, ?Queue $or = null, bool $blocked = false): bool
    {
        /** @var resource $stream */
        $stream = $socket->stream;

        if ($until === null) {
            $ready = $strand->loop->ready($stream, $write, null, $or, $blocked);
        } elseif (($left = $until - hrtime(true)) > 0) {
            $ready = $strand->loop->ready($stream, $write, $left, $or, $blocked);
        } else {
            return false;
        }

        if ($socket->closed) {
            throw new SocketClosed();
        }

        return $ready || !$or instanceof Queue;
    }

    private static function pause(Strand $strand, Socket $socket, int $step, ?int $until): bool
    {
        $left = $until === null ? null : $until - hrtime(true);

        if ($left !== null && $left <= 0) {
            return false;
        }

        if ($step < 1) {
            return true;
        }

        $pause = min(self::FIRST_PAUSE << min($step - 1, 16), self::LONGEST_PAUSE);
        $strand->loop->park(null, min($pause, $left ?? $pause));
        self::ensureOpen($socket);

        return true;
    }

    private static function ensureOpen(Socket $socket): void
    {
        if ($socket->closed) {
            throw new SocketClosed();
        }
    }
}
