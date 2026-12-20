<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use NoDiscard;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Message\Exceptions\InvalidReasonPhrase;
use PsrComponents\Http\Message\Exceptions\InvalidStatusCode;
use PsrComponents\Http\Message\Internal\Headers;
use PsrComponents\Http\Message\Internal\Message;

final class Response implements ResponseInterface
{
    use Message;

    private const array PHRASES = [
        100 => 'Continue', 101 => 'Switching Protocols', 102 => 'Processing', 103 => 'Early Hints',
        200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information', 204 => 'No Content',
        205 => 'Reset Content', 206 => 'Partial Content', 207 => 'Multi-Status', 208 => 'Already Reported', 226 => 'IM Used',
        300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
        305 => 'Use Proxy', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
        400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found',
        405 => 'Method Not Allowed', 406 => 'Not Acceptable', 407 => 'Proxy Authentication Required', 408 => 'Request Timeout',
        409 => 'Conflict', 410 => 'Gone', 411 => 'Length Required', 412 => 'Precondition Failed', 413 => 'Content Too Large',
        414 => 'URI Too Long', 415 => 'Unsupported Media Type', 416 => 'Range Not Satisfiable', 417 => 'Expectation Failed',
        418 => "I'm a teapot", 421 => 'Misdirected Request', 422 => 'Unprocessable Content', 423 => 'Locked',
        424 => 'Failed Dependency', 425 => 'Too Early', 426 => 'Upgrade Required', 428 => 'Precondition Required',
        429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large', 451 => 'Unavailable For Legal Reasons',
        500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway', 503 => 'Service Unavailable',
        504 => 'Gateway Timeout', 505 => 'HTTP Version Not Supported', 506 => 'Variant Also Negotiates',
        507 => 'Insufficient Storage', 508 => 'Loop Detected', 510 => 'Not Extended', 511 => 'Network Authentication Required',
    ];

    private int $status;

    private string $reason;

    /** @var array<string, list<string>> */
    private array $headers;

    /** @var array<string, string> */
    private array $headerNames;

    private ?StreamInterface $body;

    private string $protocol;

    /** @param array<array-key, mixed> $headers */
    public function __construct(
        int $status = 200,
        array $headers = [],
        StreamInterface|string $body = '',
        string $protocolVersion = '1.1',
        string $reason = '',
    ) {
        if ($reason === '' && isset(self::PHRASES[$status])) {
            $this->status = $status;
            $this->reason = self::PHRASES[$status];
        } else {
            $this->status = self::status($status);
            $this->reason = self::reason($status, $reason);
        }

        if ($headers === []) {
            $this->headers = [];
            $this->headerNames = [];
        } else {
            [$this->headers, $this->headerNames] = Headers::parse($headers);
        }

        $this->body = $body === '' ? null : (is_string($body) ? new Stream($body) : $body);
        $this->protocol = $protocolVersion === '1.1' ? '1.1' : self::protocol($protocolVersion);
    }

    /**
     * @return array{status: int, reason: string, headers: array<string, list<string>>, body: ?StreamInterface, protocol: string}
     */
    public function __serialize(): array
    {
        return [
            'status' => $this->status,
            'reason' => $this->reason,
            'headers' => $this->headers,
            'body' => $this->body,
            'protocol' => $this->protocol,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $status = $data['status'] ?? null;
        $reason = $data['reason'] ?? null;

        if (!is_int($status) || !is_string($reason)) {
            throw self::invalidSerialization();
        }

        $this->status = self::status($status);
        $this->reason = self::reason($status, $reason);
        $this->restoreMessage($data);
    }

    #[Override]
    public function getStatusCode(): int
    {
        return $this->status;
    }

    #[Override]
    #[NoDiscard]
    public function withStatus(int $code, string $reasonPhrase = ''): static
    {
        $new = clone $this;

        if ($reasonPhrase === '' && isset(self::PHRASES[$code])) {
            $new->status = $code;
            $new->reason = self::PHRASES[$code];

            return $new;
        }

        $new->status = self::status($code);
        $new->reason = self::reason($code, $reasonPhrase);

        return $new;
    }

    #[Override]
    public function getReasonPhrase(): string
    {
        return $this->reason;
    }

    private static function status(int $status): int
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidStatusCode($status);
        }

        return $status;
    }

    private static function reason(int $status, string $reason): string
    {
        if ($reason === '') {
            return self::PHRASES[$status] ?? '';
        }

        if (preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*$/D', $reason) !== 1) {
            throw new InvalidReasonPhrase($reason);
        }

        return $reason;
    }
}
