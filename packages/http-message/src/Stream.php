<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use Closure;
use Override;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Message\Exceptions\InvalidStream;
use PsrComponents\Http\Message\Exceptions\StreamFailed;
use Throwable;

final class Stream implements StreamInterface
{
    private const string TEMP = 'php://temp/maxmemory:2097152';

    /** @var resource|null */
    private mixed $resource = null;

    private ?string $string = null;

    private int $position = 0;

    private bool $readable = true;

    private bool $writable = true;

    private bool $seekable = true;

    private bool $sized = false;

    public function __construct(mixed $body = '')
    {
        if (is_string($body)) {
            $this->string = $body;

            return;
        }

        if (!is_resource($body) || get_resource_type($body) !== 'stream') {
            throw new InvalidStream(get_debug_type($body));
        }

        $this->adopt($body);
    }

    #[Override]
    public function __toString(): string
    {
        try {
            if ($this->seekable) {
                $this->rewind();
            }

            return $this->getContents();
        } catch (Throwable) {
            return '';
        }
    }

    #[Override]
    public function close(): void
    {
        $resource = $this->detach();

        if (is_resource($resource)) {
            fclose($resource);
        }
    }

    #[Override]
    public function detach()
    {
        $this->materialize();
        $resource = $this->resource;
        $this->resource = null;
        $this->readable = false;
        $this->writable = false;
        $this->seekable = false;

        return $resource;
    }

    #[Override]
    public function getSize(): ?int
    {
        if ($this->string !== null) {
            return strlen($this->string);
        }

        if (!$this->sized || !is_resource($this->resource)) {
            return null;
        }

        $stat = fstat($this->resource);

        return $stat === false ? null : $stat['size'];
    }

    #[Override]
    public function tell(): int
    {
        if ($this->string !== null) {
            return $this->position;
        }

        $resource = $this->usable('tell');

        return $this->attempt('tell', static fn(): int|false => ftell($resource));
    }

    #[Override]
    public function eof(): bool
    {
        if ($this->string !== null) {
            return $this->position >= strlen($this->string);
        }

        return feof($this->usable('read'));
    }

    #[Override]
    public function isSeekable(): bool
    {
        return $this->seekable && $this->open();
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if ($this->string === null) {
            $resource = $this->usable('seek');

            if (!$this->seekable) {
                throw new StreamFailed('seek', 'it is not seekable');
            }

            if ($this->attempt('seek', static fn(): int => fseek($resource, $offset, $whence)) === -1) {
                throw new StreamFailed('seek', 'PHP reported a failure');
            }

            return;
        }

        $position = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => strlen($this->string) + $offset,
            default => throw new StreamFailed('seek', 'whence must be SEEK_SET, SEEK_CUR or SEEK_END'),
        };

        if ($position < 0) {
            throw new StreamFailed('seek', 'the position would be before the start');
        }

        $this->position = $position;
    }

    #[Override]
    public function rewind(): void
    {
        $this->seek(0);
    }

    #[Override]
    public function isWritable(): bool
    {
        return $this->writable && $this->open();
    }

    #[Override]
    public function write(string $string): int
    {
        $this->materialize();
        $resource = $this->usable('write');

        if (!$this->writable) {
            throw new StreamFailed('write', 'it is not writable');
        }

        return $this->attempt('write', static fn(): int|false => fwrite($resource, $string));
    }

    #[Override]
    public function isReadable(): bool
    {
        return $this->readable && $this->open();
    }

    #[Override]
    public function read(int $length): string
    {
        if ($length < 0) {
            throw new StreamFailed('read', 'the length must not be negative');
        }

        if ($this->string !== null) {
            $chunk = substr($this->string, $this->position, $length);
            $this->position += strlen($chunk);

            return $chunk;
        }

        $resource = $this->readableResource();

        return $length === 0 ? '' : $this->attempt('read', static fn(): string|false => fread($resource, $length));
    }

    #[Override]
    public function getContents(): string
    {
        if ($this->string !== null) {
            $contents = substr($this->string, $this->position);
            $this->position = strlen($this->string);

            return $contents;
        }

        $resource = $this->readableResource();

        return $this->attempt('read', static fn(): string|false => stream_get_contents($resource));
    }

    #[Override]
    public function getMetadata(?string $key = null): mixed
    {
        $this->materialize();

        $metadata = is_resource($this->resource) ? stream_get_meta_data($this->resource) : [];

        return $key === null ? $metadata : $metadata[$key] ?? null;
    }

    /** @param resource $resource */
    private function adopt(mixed $resource): void
    {
        $metadata = stream_get_meta_data($resource);
        $mode = $metadata['mode'];
        $this->resource = $resource;
        $this->readable = str_contains($mode, 'r') || str_contains($mode, '+');
        $this->writable = strpbrk($mode, 'waxc+') !== false;
        $this->seekable = $metadata['seekable'];
        $this->sized = in_array($metadata['stream_type'], ['MEMORY', 'TEMP'], true) || (in_array($metadata['stream_type'], ['STDIO', 'user-space'], true) && self::regular($resource));
    }

    /** @param resource $resource */
    private static function regular(mixed $resource): bool
    {
        $stat = fstat($resource);

        return $stat !== false && ($stat['mode'] & 0o170000) === 0o100000;
    }

    private function open(): bool
    {
        return $this->string !== null || is_resource($this->resource);
    }

    private function materialize(): void
    {
        if ($this->string === null) {
            return;
        }

        $resource = $this->attempt('open', static fn(): mixed => fopen(self::TEMP, 'w+b'));
        fwrite($resource, $this->string);
        fseek($resource, $this->position);
        $this->string = null;
        $this->adopt($resource);
    }

    /** @return resource */
    private function usable(string $operation): mixed
    {
        if ($this->resource === null) {
            throw new StreamFailed($operation, 'it has been detached');
        }

        if (get_resource_type($this->resource) !== 'stream') {
            throw new StreamFailed($operation, 'it has been closed');
        }

        return $this->resource;
    }

    /** @return resource */
    private function readableResource(): mixed
    {
        $resource = $this->usable('read');

        if (!$this->readable) {
            throw new StreamFailed('read', 'it is not readable');
        }

        return $resource;
    }

    /**
     * @template T
     * @param Closure(): (T|false) $call
     * @return T
     */
    private function attempt(string $operation, Closure $call): mixed
    {
        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error = $message;

            return true;
        });

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        if ($result === false) {
            throw new StreamFailed($operation, $error ?? 'PHP reported a failure');
        }

        return $result;
    }
}
