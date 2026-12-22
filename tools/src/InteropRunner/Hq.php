<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use SplFileObject;

final class Hq
{
    public static int $mostOpenFiles = 0;

    public static int $mostActiveStreams = 0;

    /** @var list<array{string, string, string}> */
    private array $pending;

    /** @var array<int, array{string, string, string}> */
    private array $active = [];

    /** @var array<int, SplFileObject> */
    private array $files = [];

    /** @var array<string, ?string> */
    private array $outcomes = [];

    /** @param list<array{string, string, string}> $files */
    private function __construct(private readonly QuicConnection $quic, array $files)
    {
        $this->pending = $files;
    }

    /**
     * @param list<array{string, string, string}> $files
     * @return array<string, ?string>
     */
    public static function download(QuicConnection $quic, array $files, Deadline $deadline): array
    {
        $download = new self($quic, $files);

        try {
            Driver::until($quic, $download->advance(...), $deadline);
        } catch (Failure $failure) {
            $download->fail($failure);
        }

        return $download->outcomes;
    }

    private function advance(): bool
    {
        while ($this->pending !== [] && ($id = $this->quic->openBidirectional()) !== null) {
            [$url, $path, $target] = array_shift($this->pending);
            $this->active[$id] = [$url, 'GET ' . $path . "\r\n", $target];
        }

        self::$mostActiveStreams = max(self::$mostActiveStreams, \count($this->active));

        foreach ($this->active as $id => [$url, $request, $target]) {
            if ($request !== '') {
                $this->active[$id][1] = substr($request, $this->quic->write($id, $request, true));
            }

            $reset = $this->quic->resetReceived($id);

            $error = $reset === null ? $this->store($id, $target, $this->quic->read($id)) : \sprintf('the server reset the stream with error code 0x%x', $reset);

            if ($error === null && $this->quic->finished($id)) {
                $this->file($id, $target);
            }

            if ($error !== null || $this->quic->finished($id)) {
                unset($this->active[$id], $this->files[$id]);
                $this->outcomes[$url] = $error;
            }
        }

        return $this->pending === [] && $this->active === [];
    }

    private function store(int $id, string $target, string $data): ?string
    {
        if ($data === '') {
            return null;
        }

        $written = $this->file($id, $target)->fwrite($data);

        return $written === \strlen($data) ? null : \sprintf('wrote %d of %d bytes to %s', (int) $written, \strlen($data), $target);
    }

    private function file(int $id, string $target): SplFileObject
    {
        $file = $this->files[$id] ??= new SplFileObject($target, 'wb');
        self::$mostOpenFiles = max(self::$mostOpenFiles, \count($this->files));

        return $file;
    }

    private function fail(Failure $failure): void
    {
        foreach ($this->active as [$url]) {
            $this->outcomes[$url] = $failure->getMessage();
        }

        foreach ($this->pending as [$url]) {
            $this->outcomes[$url] = $failure->getMessage();
        }

        $this->active = [];
        $this->files = [];
        $this->pending = [];
    }
}
