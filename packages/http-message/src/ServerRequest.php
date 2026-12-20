<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use NoDiscard;
use Override;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Exceptions\InvalidHeader;
use PsrComponents\Http\Message\Exceptions\InvalidParsedBody;
use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\Exceptions\InvalidUri;
use PsrComponents\Http\Message\Internal\Headers;
use PsrComponents\Http\Message\Internal\Message;
use PsrComponents\Http\Message\Internal\Requests;

final class ServerRequest implements ServerRequestInterface
{
    use Message;
    use Requests;

    private string $method;

    private UriInterface $uri;

    /** @var array<string, list<string>> */
    private array $headers;

    /** @var array<string, string> */
    private array $headerNames;

    private ?StreamInterface $body;

    private string $protocol;

    private ?string $target = null;

    /** @var array<array-key, mixed> */
    private array $cookies = [];

    /** @var array<array-key, mixed> */
    private array $query = [];

    /** @var array<array-key, mixed> */
    private array $files = [];

    /** @var array<array-key, mixed>|object|null */
    private array|object|null $parsedBody = null;

    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param array<array-key, mixed> $headers
     * @param array<array-key, mixed> $serverParams
     */
    public function __construct(
        string $method,
        UriInterface|string $uri,
        array $headers = [],
        StreamInterface|string $body = '',
        string $protocolVersion = '1.1',
        private array $serverParams = [],
    ) {
        $this->method = self::method($method);
        $this->uri = self::uri($uri);
        [$this->headers, $this->headerNames] = Headers::parse($headers, self::hostLine($this->uri));
        $this->body = $body === '' ? null : (is_string($body) ? new Stream($body) : $body);
        $this->protocol = self::protocol($protocolVersion);
    }

    /**
     * @param array<array-key, mixed>|null $server
     * @param array<array-key, mixed>|null $query
     * @param array<array-key, mixed>|null $body
     * @param array<array-key, mixed>|null $cookies
     * @param array<array-key, mixed>|null $files
     */
    public static function fromGlobals(?array $server = null, ?array $query = null, ?array $body = null, ?array $cookies = null, ?array $files = null): self
    {
        $server ??= $_SERVER;
        $keys = array_values(array_filter(
            array_map(strval(...), array_keys($server)),
            static fn(string $key): bool => (str_starts_with($key, 'HTTP_') || $key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') && self::holds(self::headerName($key), $server[$key]),
        ));
        $headers = array_combine(
            array_map(self::headerName(...), $keys),
            array_map(static fn(string $key): mixed => $server[$key], $keys),
        );

        $method = self::server($server, 'REQUEST_METHOD') ?? 'GET';
        $protocol = preg_match('#^HTTP/(\d(?:\.\d)?)$#D', self::server($server, 'SERVER_PROTOCOL') ?? '', $matches) === 1 ? $matches[1] : '1.1';
        $type = strtolower(trim(explode(';', self::server($server, 'CONTENT_TYPE') ?? '', 2)[0]));
        $form = $method === 'POST' && in_array($type, ['application/x-www-form-urlencoded', 'multipart/form-data'], true);

        $request = new self($method, self::requestUri($server), $headers, new Stream(fopen('php://input', 'rb')), $protocol, $server);

        $request->query = $query ?? $_GET;
        $request->cookies = $cookies ?? $_COOKIE;
        $request->parsedBody = $form ? $body ?? $_POST : null;
        $request->files = self::normalizeFiles($files ?? $_FILES);
        self::validateFiles($request->files, '');

        return $request;
    }

    /**
     * @return array{method: string, uri: UriInterface, headers: array<string, list<string>>, body: ?StreamInterface, protocol: string, target: ?string, serverParams: array<array-key, mixed>, cookies: array<array-key, mixed>, query: array<array-key, mixed>, files: array<array-key, mixed>, parsedBody: array<array-key, mixed>|object|null, attributes: array<string, mixed>}
     */
    public function __serialize(): array
    {
        return [
            'method' => $this->method,
            'uri' => $this->uri,
            'headers' => $this->headers,
            'body' => $this->body,
            'protocol' => $this->protocol,
            'target' => $this->target,
            'serverParams' => $this->serverParams,
            'cookies' => $this->cookies,
            'query' => $this->query,
            'files' => $this->files,
            'parsedBody' => $this->parsedBody,
            'attributes' => $this->attributes,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $serverParams = $data['serverParams'] ?? null;
        $cookies = $data['cookies'] ?? null;
        $query = $data['query'] ?? null;
        $files = $data['files'] ?? null;
        $attributes = $data['attributes'] ?? null;

        if (!is_array($serverParams) || !is_array($cookies) || !is_array($query) || !is_array($files) || !is_array($attributes)) {
            throw self::invalidSerialization();
        }

        $this->restoreRequest($data);
        self::validateFiles($files, '');
        $this->serverParams = $serverParams;
        $this->cookies = $cookies;
        $this->query = $query;
        $this->files = $files;
        $this->parsedBody = self::parsedBody($data['parsedBody'] ?? null);
        $this->attributes = array_combine(array_map(strval(...), array_keys($attributes)), array_values($attributes));
    }

    /** @return array<array-key, mixed> */
    #[Override]
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /** @return array<array-key, mixed> */
    #[Override]
    public function getCookieParams(): array
    {
        return $this->cookies;
    }

    /** @param array<array-key, mixed> $cookies */
    #[Override]
    #[NoDiscard]
    public function withCookieParams(array $cookies): static
    {
        $new = clone $this;
        $new->cookies = $cookies;

        return $new;
    }

    /** @return array<array-key, mixed> */
    #[Override]
    public function getQueryParams(): array
    {
        return $this->query;
    }

    /** @param array<array-key, mixed> $query */
    #[Override]
    #[NoDiscard]
    public function withQueryParams(array $query): static
    {
        $new = clone $this;
        $new->query = $query;

        return $new;
    }

    /** @return array<array-key, mixed> */
    #[Override]
    public function getUploadedFiles(): array
    {
        return $this->files;
    }

    /** @param array<array-key, mixed> $uploadedFiles */
    #[Override]
    #[NoDiscard]
    public function withUploadedFiles(array $uploadedFiles): static
    {
        self::validateFiles($uploadedFiles, '');

        $new = clone $this;
        $new->files = $uploadedFiles;

        return $new;
    }

    /** @return array<array-key, mixed>|object|null */
    #[Override]
    public function getParsedBody(): array|object|null
    {
        return $this->parsedBody;
    }

    /** @param array<array-key, mixed>|object|null $data */
    #[Override]
    #[NoDiscard]
    public function withParsedBody(mixed $data): static
    {
        $new = clone $this;
        $new->parsedBody = self::parsedBody($data);

        return $new;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    #[Override]
    public function getAttribute(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    #[Override]
    #[NoDiscard]
    public function withAttribute(string $name, mixed $value): static
    {
        $new = clone $this;
        $new->attributes = array_replace($this->attributes, [$name => $value]);

        return $new;
    }

    #[Override]
    #[NoDiscard]
    public function withoutAttribute(string $name): static
    {
        $new = clone $this;
        $new->attributes = array_diff_key($this->attributes, [$name => true]);

        return $new;
    }

    private static function headerName(string $key): string
    {
        return ucwords(strtolower(str_replace('_', '-', str_starts_with($key, 'HTTP_') ? substr($key, 5) : $key)), '-');
    }

    private static function holds(string $name, mixed $value): bool
    {
        try {
            Headers::values($name, $value);
        } catch (InvalidHeader) {
            return false;
        }

        return true;
    }

    /** @param array<array-key, mixed> $server */
    private static function server(array $server, string $key): ?string
    {
        return isset($server[$key]) && is_string($server[$key]) ? $server[$key] : null;
    }

    /** @param array<array-key, mixed> $server */
    private static function requestUri(array $server): UriInterface
    {
        $https = self::server($server, 'HTTPS');
        $uri = new Uri()->withScheme($https !== null && $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http');
        $host = self::server($server, 'HTTP_HOST');
        $name = self::server($server, 'SERVER_NAME');
        $authority = null;

        if ($host !== null && preg_match('/^(\[[^\]]*\]|[^:\[\]]*)(?::(\d+))?$/D', $host, $matches) === 1) {
            $authority = self::authority($uri, $matches[1], $matches[2] ?? null);
        }

        if (!$authority instanceof \Psr\Http\Message\UriInterface && $name !== null) {
            $authority = self::authority($uri, $name, self::server($server, 'SERVER_PORT'));
        }

        $uri = $authority ?? $uri;

        $requestUri = self::server($server, 'REQUEST_URI');

        if ($requestUri === null) {
            return $uri->withQuery(self::server($server, 'QUERY_STRING') ?? '');
        }

        $parts = explode('?', (string) preg_replace('#^[a-z][a-z0-9+.\-]*://[^/?]*#i', '', $requestUri), 2);

        return $uri->withPath($parts[0])->withQuery($parts[1] ?? '');
    }

    private static function authority(UriInterface $uri, string $host, ?string $port): ?UriInterface
    {
        try {
            return $uri->withHost($host)->withPort($port === null || $port === '' ? null : (int) $port);
        } catch (InvalidUri) {
            return null;
        }
    }

    /**
     * @param array<array-key, mixed> $files
     * @return array<array-key, mixed>
     */
    private static function normalizeFiles(array $files): array
    {
        return array_map(static fn(mixed $spec): mixed => is_array($spec) && isset($spec['tmp_name']) ? self::upload($spec) : $spec, $files);
    }

    /**
     * @param array<array-key, mixed> $spec
     * @return UploadedFile|array<array-key, mixed>
     */
    private static function upload(array $spec): UploadedFile|array
    {
        if (!is_array($spec['tmp_name'])) {
            $size = self::field($spec, 'size');

            return new UploadedFile(
                self::field($spec, 'tmp_name') ?? '',
                $size === null ? null : (int) $size,
                (int) (self::field($spec, 'error') ?? throw new InvalidUploadedFile('error', 'An uploaded file entry needs an "error" field, as $_FILES has; pass UPLOAD_ERR_OK for a successful upload.')),
                self::field($spec, 'name'),
                self::field($spec, 'type'),
            );
        }

        $tree = [];

        foreach (array_keys($spec['tmp_name']) as $key) {
            $tree[$key] = self::upload(array_map(static fn(mixed $field): mixed => is_array($field) ? $field[$key] ?? null : null, $spec));
        }

        return $tree;
    }

    /** @return array<array-key, mixed>|object|null */
    private static function parsedBody(mixed $data): array|object|null
    {
        if ($data !== null && !is_array($data) && !is_object($data)) {
            throw new InvalidParsedBody(get_debug_type($data));
        }

        return $data;
    }

    /** @param array<array-key, mixed> $spec */
    private static function field(array $spec, string $key): ?string
    {
        return isset($spec[$key]) && is_scalar($spec[$key]) ? (string) $spec[$key] : null;
    }

    /** @param array<array-key, mixed> $files */
    private static function validateFiles(array $files, string $path): void
    {
        foreach (array_keys($files) as $key) {
            self::validateFile($files[$key], $path === '' ? (string) $key : "{$path}.{$key}");
        }
    }

    private static function validateFile(mixed $file, string $at): void
    {
        if (is_array($file)) {
            self::validateFiles($file, $at);
        } elseif (!$file instanceof UploadedFileInterface) {
            throw new InvalidUploadedFile(get_debug_type($file), 'Uploaded files must be a tree of UploadedFileInterface; got ' . get_debug_type($file) . " at \"{$at}\".");
        }
    }
}
