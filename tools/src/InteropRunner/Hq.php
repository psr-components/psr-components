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
    /** @var list<array{string, string, string}> */
    private array $pending;

    /** @var array<int, array{string, string, SplFileObject}> */
    private array $active = [];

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
            $this->active[$id] = [$url, 'GET ' . $path . "\r\n", new SplFileObject($target, 'wb')];
        }

        foreach ($this->active as $id => [$url, $request, $file]) {
            if ($request !== '') {
                $this->active[$id][1] = substr($request, $this->quic->write($id, $request, true));
            }

            $reset = $this->quic->resetReceived($id);

            if ($reset === null) {
                $file->fwrite($this->quic->read($id));
            }

            if ($reset !== null || $this->quic->finished($id)) {
                unset($this->active[$id]);
                $this->outcomes[$url] = $reset === null ? null : \sprintf('the server reset the stream with error code 0x%x', $reset);
            }
        }

        return $this->pending === [] && $this->active === [];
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
        $this->pending = [];
    }
}
