<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use Error;
use NoDiscard;
use Override;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Exceptions\InvalidUri;
use Uri\Rfc3986\Uri as Rfc3986;

final class Uri implements UriInterface
{
    private const string IDN = 'convert an international domain name to its ASCII form with idn_to_ascii() first';

    private const string NON_ASCII = '/%[89a-f][0-9a-f]|[^\x00-\x7F]/i';

    private const string PLAIN = "/^[A-Za-z0-9\-._~:\/?@!$&'()*+,;=]*+(?:#[A-Za-z0-9\-._~:\/?@!$&'()*+,;=]*+)?$/D";

    private const string FAST = "`^([A-Za-z][A-Za-z0-9+.\\-]*+)://(?:((?:[A-Za-z0-9\\-._~!$&'()*+,;=:]++|%[0-9A-Fa-f]{2})*+)@)?([A-Za-z0-9\\-._~!$&'()*+,;=]++)(?::([0-9]{1,5}))?(/(?:[A-Za-z0-9\\-._~!$&'()*+,;=:@/]++|%[0-9A-Fa-f]{2})*+)?(?:\\?((?:[A-Za-z0-9\\-._~!$&'()*+,;=:@/?]++|%[0-9A-Fa-f]{2})*+))?(?:\\#((?:[A-Za-z0-9\\-._~!$&'()*+,;=:@/?]++|%[0-9A-Fa-f]{2})*+))?$`D";

    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443];

    private string $scheme;

    private string $userInfo;

    private string $host;

    private ?int $port;

    private string $path;

    private string $query;

    private string $fragment;

    public function __construct(string $uri = '')
    {
        if (preg_match(self::FAST, $uri, $matches) === 1) {
            $this->scheme = strtolower($matches[1]);
            $this->userInfo = $matches[2];
            $this->host = strtolower($matches[3]);
            $this->port = ($matches[4] ?? '') === '' ? null : self::port((int) $matches[4]);
            $this->path = $matches[5] ?? '';
            $this->query = $matches[6] ?? '';
            $this->fragment = $matches[7] ?? '';

            return;
        }

        $this->parse($uri);
    }

    /**
     * @return array{scheme: string, userInfo: string, host: string, port: ?int, path: string, query: string, fragment: string}
     */
    public function __serialize(): array
    {
        return [
            'scheme' => $this->scheme,
            'userInfo' => $this->userInfo,
            'host' => $this->host,
            'port' => $this->port,
            'path' => $this->path,
            'query' => $this->query,
            'fragment' => $this->fragment,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $scheme = $data['scheme'] ?? null;
        $userInfo = $data['userInfo'] ?? null;
        $host = $data['host'] ?? null;
        $port = $data['port'] ?? null;
        $path = $data['path'] ?? null;
        $query = $data['query'] ?? null;
        $fragment = $data['fragment'] ?? null;

        if (!is_string($scheme) || !is_string($userInfo) || !is_string($host) || !array_key_exists('port', $data) || ($port !== null && !is_int($port)) || !is_string($path) || !is_string($query) || !is_string($fragment)) {
            throw new Error(sprintf('Invalid serialization data for %s object', self::class));
        }

        $uri = new self()->withScheme($scheme)->withHost($host)->withPort($port)->withPath($path)->withQuery($query)->withFragment($fragment);
        $this->scheme = $uri->scheme;
        $this->userInfo = self::encode($userInfo, ':');
        $this->host = $uri->host;
        $this->port = $uri->port;
        $this->path = $uri->path;
        $this->query = $uri->query;
        $this->fragment = $uri->fragment;
    }

    #[Override]
    public function getScheme(): string
    {
        return $this->scheme;
    }

    #[Override]
    public function getAuthority(): string
    {
        if ($this->host === '') {
            return '';
        }

        $port = $this->getPort();

        return ($this->userInfo === '' ? '' : $this->userInfo . '@') . $this->host . ($port === null ? '' : ':' . $port);
    }

    #[Override]
    public function getUserInfo(): string
    {
        return $this->userInfo;
    }

    #[Override]
    public function getHost(): string
    {
        return $this->host;
    }

    #[Override]
    public function getPort(): ?int
    {
        return $this->port === (self::DEFAULT_PORTS[$this->scheme] ?? null) ? null : $this->port;
    }

    #[Override]
    public function getPath(): string
    {
        return str_starts_with($this->path, '//') ? '/' . ltrim($this->path, '/') : $this->path;
    }

    #[Override]
    public function getQuery(): string
    {
        return $this->query;
    }

    #[Override]
    public function getFragment(): string
    {
        return $this->fragment;
    }

    #[Override]
    #[NoDiscard]
    public function withScheme(string $scheme): static
    {
        if ($scheme !== '' && preg_match('/^[a-z][a-z0-9+.\-]*$/iD', $scheme) !== 1) {
            throw new InvalidUri($scheme, 'scheme', 'use a letter followed by letters, digits, "+", "-" or "."');
        }

        $new = clone $this;
        $new->scheme = strtolower($scheme);

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withUserInfo(string $user, ?string $password = null): static
    {
        $userInfo = $user === '' ? '' : self::encode($user, '');

        if ($userInfo !== '' && $password !== null && $password !== '') {
            $userInfo .= ':' . self::encode($password, ':');
        }

        $new = clone $this;
        $new->userInfo = $userInfo;

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withHost(string $host): static
    {
        $host = strtolower($host);
        $parsed = $host === '' ? null : Rfc3986::parse('//' . $host);

        if (preg_match(self::NON_ASCII, $host) === 1) {
            throw new InvalidUri($host, 'host', self::IDN);
        }

        if (str_contains($host, '%')) {
            throw new InvalidUri($host, 'host', 'use a registered name, an IPv4 address or a bracketed IPv6 address');
        }

        if ($host !== '' && ($parsed?->getRawHost() !== $host || $parsed->getRawPath() !== '' || $parsed->getPort() !== null || $parsed->getRawUserInfo() !== null)) {
            throw new InvalidUri($host, 'host', 'use a registered name, an IPv4 address or a bracketed IPv6 address');
        }

        $new = clone $this;
        $new->host = $host;

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withPort(?int $port): static
    {
        $new = clone $this;
        $new->port = self::port($port);

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withPath(string $path): static
    {
        $new = clone $this;
        $new->path = self::encode($path, ':@\/');

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withQuery(string $query): static
    {
        $new = clone $this;
        $new->query = self::encode($query, ':@\/?');

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withFragment(string $fragment): static
    {
        $new = clone $this;
        $new->fragment = self::encode($fragment, ':@\/?');

        return $new;
    }

    #[Override]
    public function __toString(): string
    {
        $authority = $this->getAuthority();
        $hasAuthority = $authority !== '' || ($this->scheme === 'file' && str_starts_with($this->path, '/'));
        $path = $this->path;

        if ($hasAuthority && $path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        } elseif (!$hasAuthority && str_starts_with($path, '//')) {
            $path = '/' . ltrim($path, '/');
        } elseif (!$hasAuthority && $this->scheme === '' && str_contains(explode('/', $path, 2)[0], ':')) {
            $path = './' . $path;
        }

        return ($this->scheme === '' ? '' : $this->scheme . ':')
            . ($hasAuthority ? '//' . $authority : '')
            . $path
            . ($this->query === '' ? '' : '?' . $this->query)
            . ($this->fragment === '' ? '' : '#' . $this->fragment);
    }

    private function parse(string $uri): void
    {
        $parsed = Rfc3986::parse(preg_match(self::PLAIN, $uri) === 1 ? $uri : self::escape($uri));

        if (!$parsed instanceof Rfc3986) {
            throw new InvalidUri($uri);
        }

        $rawHost = $parsed->getRawHost();
        $host = strtolower($rawHost ?? '');

        if (str_contains($host, '%')) {
            throw preg_match(self::NON_ASCII, $host) === 1 ? new InvalidUri($host, 'host', self::IDN) : new InvalidUri($uri);
        }

        $this->scheme = strtolower($parsed->getRawScheme() ?? '');

        if ($host === '' && $rawHost !== null && isset(self::DEFAULT_PORTS[$this->scheme])) {
            throw new InvalidUri($uri);
        }

        $this->userInfo = $parsed->getRawUserInfo() ?? '';
        $this->host = $host;
        $this->port = self::port($parsed->getPort());
        $this->path = $parsed->getRawPath();
        $this->query = $parsed->getRawQuery() ?? '';
        $this->fragment = $parsed->getRawFragment() ?? '';
    }

    private static function port(?int $port): ?int
    {
        if ($port !== null && ($port < 0 || $port > 65535)) {
            throw new InvalidUri((string) $port, 'port', 'use a number from 0 to 65535');
        }

        return $port;
    }

    private static function escape(string $uri): string
    {
        preg_match('#^(?:[A-Za-z][A-Za-z0-9+.\-]*:)?(?://[^/?\#]*)?#', $uri, $matches);
        $head = $matches[0] ?? '';
        $rest = substr($uri, strlen($head));
        $hash = strpos($rest, '#');
        $head = self::encode($head, ':\/\[\]@');

        if ($hash === false) {
            return $head . self::encode($rest, ':@\/?');
        }

        return $head . self::encode(substr($rest, 0, $hash), ':@\/?') . '#' . self::encode(substr($rest, $hash + 1), ':@\/?');
    }

    private static function encode(string $value, string $allowed): string
    {
        return (string) preg_replace_callback(
            '/[^A-Za-z0-9\-._~!$&\'()*+,;=%' . $allowed . ']++|%(?![A-Fa-f0-9]{2})/',
            static fn(array $match): string => rawurlencode($match[0]),
            $value,
        );
    }
}
