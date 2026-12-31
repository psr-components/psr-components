<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Psr\Http\Message\UriInterface;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Exceptions\TlsFailed;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Async\Scope;
use PsrComponents\Dns\ResolverExceptionInterface;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Http\Client\Internal\TlsClients;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final readonly class Dial
{
    private const string NON_ASCII = '/%[89a-f][0-9a-f]|[^\x00-\x7F]/i';

    private const string NUMBER = '/\A(?:[0-9]+|0[xX][0-9A-Fa-f]*)\z/';

    private const string ZONE = '/\A[A-Za-z0-9._-]{1,32}\z/';

    /** @param non-empty-list<string>|null $literal */
    private function __construct(
        public string $host,
        public int $port,
        public Deadline $deadline,
        private bool $secure,
        private float $connectTimeout,
        private bool $byRequest,
        private ?array $literal,
    ) {}

    /** @param list<string> $alpn */
    public static function tcp(UriInterface $uri, Tls $tls, array $alpn, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline): Connection
    {
        $dial = self::to($uri, $connectTimeout, $deadline);
        $client = $dial->client($tls, $alpn);

        return $dial->connect($dial->addresses($resolver), $client);
    }

    public static function to(UriInterface $uri, float $connectTimeout, Deadline $deadline): self
    {
        $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
        $secure = strtolower($uri->getScheme()) === 'https';
        $port = $uri->getPort() ?? ($secure ? 443 : 80);
        $bare = trim($uri->getHost(), '[]');

        if ($port < 1 || $port > 65_535) {
            throw new Failure(NetworkFailure::Connect, sprintf('cannot connect to %s on port %d: a port must be between 1 and 65535', $bare, $port));
        }

        $address = self::address($bare);

        if (!$address) {
            self::refuse($bare);
        }

        return new self($bare, $port, $connectDeadline, $secure, $connectTimeout, $connectDeadline === $deadline, $address ? [$bare] : null);
    }

    /** @param list<string> $alpn */
    public function client(Tls $tls, array $alpn): ?TlsClient
    {
        return $this->secure ? TlsClients::of($tls, $this->host, $alpn) : null;
    }

    /** @return non-empty-list<string> */
    public function addresses(ResolverInterface $resolver): array
    {
        if ($this->literal !== null) {
            return $this->literal;
        }

        $left = $this->deadline->remaining();

        if ($left <= 0.0) {
            throw new Failure(NetworkFailure::Resolve, sprintf('%s was not resolved: %s', $this->host, $this->noTime()));
        }

        $host = $this->host;

        try {
            $answer = Scope::open(static fn(): array => $resolver->resolve($host), timeout: $left);
        } catch (ResolverExceptionInterface $error) {
            throw new Failure(NetworkFailure::Resolve, sprintf('cannot resolve %s: %s', $host, $error->getMessage()), previous: $error);
        } catch (TimedOut $error) {
            throw new Failure(NetworkFailure::Resolve, sprintf('%s did not resolve %s, or check that the resolver answers', $host, $this->within($left)), previous: $error);
        }

        $addresses = array_values(array_filter($answer, self::address(...)));

        if ($addresses === []) {
            throw new Failure(NetworkFailure::Resolve, sprintf('%s resolved to no IP address the client can connect to: the resolver returned %s. Check that the resolver answers IP addresses for it', $host, json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)));
        }

        return $addresses;
    }

    /** @param non-empty-list<string> $addresses */
    private function left(array $addresses): float
    {
        $left = $this->deadline->remaining();

        if ($left <= 0.0) {
            throw new Failure(NetworkFailure::Connect, sprintf('no connection to %s on port %d (%s) was tried: %s', $this->host, $this->port, implode(', ', $addresses), $this->noTime()));
        }

        return $left;
    }

    /** @param non-empty-list<string> $addresses */
    public function ensureTimeLeft(array $addresses): void
    {
        $this->left($addresses);
    }

    /** @param non-empty-list<string> $addresses */
    public function connect(array $addresses, ?TlsClient $client): Connection
    {
        $left = $this->left($addresses);
        $host = $this->host;
        $port = $this->port;

        try {
            return Tcp::connect($addresses, $port, $client, timeout: $left);
        } catch (ConnectFailed $error) {
            throw new Failure(NetworkFailure::Connect, sprintf('cannot connect to %s on port %d (%s). Check that a server listens there and that the address is reachable', $host, $port, self::answers($error->answers)), previous: $error);
        } catch (TimedOut $error) {
            throw $error->operation === 'handshake'
                ? new Failure(NetworkFailure::Tls, sprintf('the TLS handshake with %s did not finish %s, or check that the server speaks TLS on port %d', $host, $this->within($left), $port), previous: $error)
                : new Failure(NetworkFailure::Connect, sprintf('the connection to %s on port %d did not open %s, or check that the address is reachable and that no firewall drops the connection (%s)', $host, $port, $this->within($left), self::answers($error->answers)), previous: $error);
        } catch (DescriptorLimit $error) {
            throw new Failure(NetworkFailure::Connect, sprintf('the socket has descriptor %d or higher, which is beyond what stream_select() can watch. PHP 8.6 lifts this limit; on PHP 8.5, keep fewer files and sockets open', $error->limit), previous: $error);
        } catch (TlsFailed $error) {
            throw new Failure(NetworkFailure::Tls, $error->legacy
                ? sprintf('the TLS handshake with %s failed (%s). The server ended it with a handshake failure, so it may offer only older TLS 1.2 suites: upgrade the server if you can, or pass tls: new Tls(legacy: true)', $host, $error->reason)
                : sprintf("the TLS handshake with %s failed (%s). Check that the server's certificate is for %s and signed by an authority the client trusts (pass caFile or caPath to Tls for a private one), and that the server speaks TLS 1.2 or 1.3", $host, $error->reason, $host), previous: $error);
        }
    }

    private static function refuse(string $bare): void
    {
        if (preg_match(self::NON_ASCII, $bare) === 1) {
            throw new Failure(NetworkFailure::Resolve, sprintf('%s is not an ASCII host name: convert an international domain name to its ASCII form with idn_to_ascii() first', $bare));
        }

        if (str_contains($bare, ':')) {
            throw new Failure(NetworkFailure::Resolve, sprintf('%s is neither a host name nor an IP address the client can connect to; an IPv6 zone, after the %%, is 1 to 32 letters, digits, dots, hyphens and underscores', $bare));
        }

        $name = str_ends_with($bare, '.') ? substr($bare, 0, -1) : $bare;
        $dot = strrpos($name, '.');

        if (preg_match(self::NUMBER, $dot === false ? $name : substr($name, $dot + 1)) === 1) {
            $full = self::ipv4($name);

            throw new Failure(NetworkFailure::Resolve, $full === null
                ? sprintf('%s ends in a number, so some systems read it as an IPv4 address and others as a name: write an IPv4 address in full as four decimal numbers, or use a name whose last label is not a number', $bare)
                : sprintf('%s is the IPv4 address %s written in a form that systems read differently: write it in full, as %s', $bare, $full, $full));
        }
    }

    public static function address(string $text): bool
    {
        if (str_contains($text, "\0")) {
            return false;
        }

        $cut = strpos($text, '%');

        if ($cut !== false) {
            return self::ipv6(substr($text, 0, $cut)) && preg_match(self::ZONE, substr($text, $cut + 1)) === 1;
        }

        return str_contains($text, ':') ? self::ipv6($text) : self::canonical($text);
    }

    private static function ipv6(string $text): bool
    {
        return strlen((string) inet_pton($text)) === 16 && (!str_contains($text, '.') || self::canonical(substr($text, (int) strrpos($text, ':') + 1)));
    }

    private static function canonical(string $text): bool
    {
        $packed = inet_pton($text);

        return $packed !== false && strlen($packed) === 4 && inet_ntop($packed) === $text;
    }

    private static function ipv4(string $name): ?string
    {
        $labels = explode('.', $name);
        $count = count($labels);

        if ($count > 4) {
            return null;
        }

        $value = 0;

        foreach ($labels as $position => $label) {
            if (preg_match('/\A(?:0[xX]0*([0-9A-Fa-f]{0,8})|0+([0-7]{1,11})|([1-9][0-9]{0,9})|(0))\z/', $label, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                return null;
            }

            $number = match (true) {
                $match[1] !== null => (int) hexdec('0' . $match[1]),
                $match[2] !== null => (int) octdec($match[2]),
                $match[3] !== null => (int) $match[3],
                default => 0,
            };
            $last = $position === $count - 1;

            if ($number >= ($last ? 256 ** (5 - $count) : 256)) {
                return null;
            }

            $value += $last ? $number : $number << (24 - 8 * $position);
        }

        return long2ip($value);
    }

    /** @param array<string, ?string> $answers */
    private static function answers(array $answers): string
    {
        $tried = [];

        foreach ($answers as $address => $answer) {
            $tried[] = $address . ': ' . ($answer ?? 'no answer yet');
        }

        return implode('; ', $tried);
    }

    private function within(float $left): string
    {
        return $this->byRequest
            ? sprintf("within the %s seconds the request's timeout left for it. Raise the request's timeout", round($left, 3))
            : sprintf('within %s seconds. Raise connectTimeout', $this->connectTimeout);
    }

    private function noTime(): string
    {
        return $this->byRequest
            ? "the request's timeout left no time for it. Raise the request's timeout"
            : sprintf("connectTimeout's %s seconds left no time for it. Raise connectTimeout", $this->connectTimeout);
    }
}
