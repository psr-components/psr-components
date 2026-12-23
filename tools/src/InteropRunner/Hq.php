<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Closure;
use LogicException;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use RuntimeException;
use SplFileObject;

final class Hq
{
    private const int LOCAL_ERROR = 0;

    public static int $mostOpenFiles = 0;

    public static int $mostActiveStreams = 0;

    /** @var list<array{string, string, string}> */
    private array $pending;

    /** @var array<int, array{string, string, string}> */
    private array $active = [];

    /** @var array<int, SplFileObject> */
    private array $files = [];

    /**
     * @param list<array{string, string, string}> $files
     * @param Closure(string, ?string): void $settle
     */
    private function __construct(private readonly QuicConnection $quic, array $files, private readonly Closure $settle)
    {
        $this->pending = $files;
    }

    /**
     * @param list<array{string, string, string}> $files
     * @param Closure(string, ?string): void $settle
     */
    public static function download(QuicConnection $quic, array $files, Deadline $deadline, Closure $settle): void
    {
        $download = new self($quic, $files, $settle);

        try {
            Driver::until($quic, $download->advance(...), $deadline);
        } catch (Failure $failure) {
            $download->fail($failure);
        }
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

            $error = $this->receive($id, $target);

            if ($error !== null || $this->quic->finished($id)) {
                unset($this->active[$id], $this->files[$id]);
                ($this->settle)($url, $error);
            }
        }

        return $this->pending === [] && $this->active === [];
    }

    private function receive(int $id, string $target): ?string
    {
        $reset = $this->quic->resetReceived($id);

        if ($reset !== null) {
            return \sprintf('the server reset the stream with error code 0x%x', $reset);
        }

        try {
            $data = $this->quic->read($id);

            if ($data !== '') {
                $written = $this->file($id, $target)->fwrite($data);

                if ($written !== \strlen($data)) {
                    throw new RuntimeException(\sprintf('wrote %d of %d bytes to %s', (int) $written, \strlen($data), $target));
                }
            }

            if ($this->quic->finished($id)) {
                $this->file($id, $target);
            }
        } catch (RuntimeException|LogicException $error) {
            if (!$this->quic->finished($id)) {
                $this->quic->stop($id, self::LOCAL_ERROR);
            }

            return $error->getMessage();
        }

        return null;
    }

    private function file(int $id, string $target): SplFileObject
    {
        $file = $this->files[$id] ??= new SplFileObject($target, 'wb');
        self::$mostOpenFiles = max(self::$mostOpenFiles, \count($this->files));

        return $file;
    }

    private function fail(Failure $failure): void
    {
        $unsettled = [...array_values($this->active), ...$this->pending];
        $this->active = [];
        $this->files = [];
        $this->pending = [];

        foreach ($unsettled as [$url]) {
            ($this->settle)($url, $failure->getMessage());
        }
    }
}
