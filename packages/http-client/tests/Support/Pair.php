<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Closure;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Reply;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class Pair
{
    private const int ATTEMPTS = 5;

    /** @param resource|null $udp */
    private function __construct(public readonly TestServer $tcp, public readonly ?H3Server $h3, private readonly int $port, private $udp = null) {}

    /**
     * @param Closure(int): list<list<Reply>> $tcp
     * @param list<H3Reply> $h3Replies
     */
    public static function start(Closure $tcp, array $h3Replies, bool $h2 = true, bool $trusted = true, int $handshakeDelayMs = 0, bool $stallHandshake = false, bool $blackHole = false, ?int $retryCookie = null): self
    {
        return self::attempt(static function () use ($tcp, $h3Replies, $h2, $trusted, $handshakeDelayMs, $stallHandshake, $blackHole, $retryCookie): self {
            $h3 = H3Server::start($h3Replies, trusted: $trusted, handshakeDelayMs: $handshakeDelayMs, stallHandshake: $stallHandshake, blackHole: $blackHole, retryCookie: $retryCookie);

            try {
                return new self(self::tcp($tcp, $h3->port(), $h2), $h3, $h3->port());
            } catch (RuntimeException $taken) {
                $h3->stop();

                throw $taken;
            }
        });
    }

    /** @param Closure(int): list<list<Reply>> $tcp */
    public static function silent(Closure $tcp): self
    {
        return self::attempt(static function () use ($tcp): self {
            $udp = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException(\sprintf('The silent UDP socket could not bind: %s', $message));
            $name = (string) stream_socket_get_name($udp, false);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);

            try {
                return new self(self::tcp($tcp, $port, true), null, $port, $udp);
            } catch (RuntimeException $taken) {
                fclose($udp);

                throw $taken;
            }
        });
    }

    /** @param Closure(int): list<list<Reply>> $tcp */
    public static function refused(Closure $tcp): self
    {
        $server = self::tcp($tcp, 0, true);

        return new self($server, null, $server->port());
    }

    public function port(): int
    {
        return $this->port;
    }

    public function uri(string $path = '/'): string
    {
        return 'https://' . UdpServer::HOST . ':' . $this->port . $path;
    }

    public function tls(): Tls
    {
        return new Tls(caFile: Certificates::authority()['caFile']);
    }

    public function datagrams(): int
    {
        if (!\is_resource($this->udp)) {
            return 0;
        }

        stream_set_blocking($this->udp, false);

        for ($count = 0; \is_string(stream_socket_recvfrom($this->udp, 65_535)); ++$count) {
        }

        return $count;
    }

    /** @param Closure(): self $start */
    private static function attempt(Closure $start): self
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $start();
            } catch (RuntimeException $taken) {
                if ($attempt === self::ATTEMPTS) {
                    throw $taken;
                }
            }
        }
    }

    /** @param Closure(int): list<list<Reply>> $tcp */
    private static function tcp(Closure $tcp, int $port, bool $h2): TestServer
    {
        return TestServer::start($tcp($port), tls: true, alpn: $h2 ? ['h2', 'http/1.1'] : ['http/1.1'], port: $port, ipAddress: true);
    }
}
