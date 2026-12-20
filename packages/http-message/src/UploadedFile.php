<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use Closure;
use Error;
use Exception;
use Override;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\Exceptions\UploadedFileMoveFailed;

final class UploadedFile implements UploadedFileInterface
{
    private const array ERRORS = [UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION];

    private bool $moved = false;

    private ?string $path = null;

    private ?StreamInterface $stream = null;

    public function __construct(
        StreamInterface|string $file,
        private readonly ?int $size = null,
        private readonly int $error = UPLOAD_ERR_OK,
        private readonly ?string $clientFilename = null,
        private readonly ?string $clientMediaType = null,
    ) {
        if (!in_array($error, self::ERRORS, true)) {
            throw new InvalidUploadedFile((string) $error, "{$error} is not an upload error code; use one of the UPLOAD_ERR_* constants.");
        }

        if (is_string($file)) {
            $this->path = $file;
        } else {
            $this->stream = $file;
        }
    }

    /** @return array{stream: ?StreamInterface, size: ?int, error: int, clientFilename: ?string, clientMediaType: ?string, moved: bool} */
    public function __serialize(): array
    {
        if ($this->path !== null) {
            throw new Exception(\sprintf("Serialization of '%s' is not allowed for a file on disk, which PHP deletes when the request ends; build the upload from a stream to serialize it", self::class));
        }

        return [
            'stream' => $this->stream,
            'size' => $this->size,
            'error' => $this->error,
            'clientFilename' => $this->clientFilename,
            'clientMediaType' => $this->clientMediaType,
            'moved' => $this->moved,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        $stream = $data['stream'] ?? null;
        $size = $data['size'] ?? null;
        $error = $data['error'] ?? null;
        $clientFilename = $data['clientFilename'] ?? null;
        $clientMediaType = $data['clientMediaType'] ?? null;
        $moved = $data['moved'] ?? null;

        if (!$stream instanceof StreamInterface || !\is_int($error) || !\is_bool($moved) || ($size !== null && !\is_int($size)) || ($clientFilename !== null && !\is_string($clientFilename)) || ($clientMediaType !== null && !\is_string($clientMediaType))) {
            throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
        }

        if (!in_array($error, self::ERRORS, true)) {
            throw new InvalidUploadedFile((string) $error, "{$error} is not an upload error code; use one of the UPLOAD_ERR_* constants.");
        }

        $this->stream = $stream;
        $this->size = $size;
        $this->error = $error;
        $this->clientFilename = $clientFilename;
        $this->clientMediaType = $clientMediaType;
        $this->moved = $moved;
    }

    #[Override]
    public function getStream(): StreamInterface
    {
        $this->available();

        if (!$this->stream instanceof StreamInterface) {
            $path = (string) $this->path;
            $this->stream = new Stream(self::attempt(null, static fn(): mixed => fopen($path, 'rb')));
        }

        return $this->stream;
    }

    #[Override]
    public function moveTo(string $targetPath): void
    {
        $this->available();

        if ($targetPath === '') {
            throw new InvalidUploadedFile('', 'moveTo() needs a target path; got an empty string.');
        }

        $path = $this->path;

        if ($path === null) {
            self::copy($this->getStream(), $targetPath);
        } else {
            $this->stream?->close();
            self::attempt($targetPath, static fn(): bool => PHP_SAPI === 'cli' ? rename($path, $targetPath) : move_uploaded_file($path, $targetPath));
        }

        $this->moved = true;
    }

    #[Override]
    public function getSize(): ?int
    {
        return $this->size;
    }

    #[Override]
    public function getError(): int
    {
        return $this->error;
    }

    #[Override]
    public function getClientFilename(): ?string
    {
        return $this->clientFilename;
    }

    #[Override]
    public function getClientMediaType(): ?string
    {
        return $this->clientMediaType;
    }

    private function available(): void
    {
        if ($this->moved) {
            throw new UploadedFileMoveFailed(null, 'it has already been moved');
        }

        if ($this->error !== UPLOAD_ERR_OK) {
            throw new UploadedFileMoveFailed(null, "the upload failed with error {$this->error}");
        }
    }

    private static function copy(StreamInterface $stream, string $targetPath): void
    {
        $target = self::attempt($targetPath, static fn(): mixed => fopen($targetPath, 'wb'));
        $complete = false;

        try {
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            while (!$stream->eof()) {
                $chunk = $stream->read(8192);

                if (self::attempt($targetPath, static fn(): int|false => fwrite($target, $chunk)) !== strlen($chunk)) {
                    throw new UploadedFileMoveFailed($targetPath, 'the target accepted only part of the file');
                }
            }

            $complete = true;
        } finally {
            fclose($target);

            if (!$complete) {
                self::discard($targetPath);
            }
        }
    }

    private static function discard(string $path): void
    {
        set_error_handler(static fn(): bool => true);

        try {
            unlink($path);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @template T
     * @param Closure(): (T|false) $call
     * @return T
     */
    private static function attempt(?string $target, Closure $call): mixed
    {
        $error = 'PHP reported a failure';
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
            throw new UploadedFileMoveFailed($target, $error);
        }

        return $result;
    }
}
