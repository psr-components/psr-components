<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use RuntimeException;

final class ScriptedPeer
{
    /** @var resource|null */
    public $context;

    public private(set) int $written = 0;

    /** @var array<string, self> */
    private static array $connecting = [];

    private static int $opened = 0;

    private string $incoming = '';

    private int $offset = 0;

    private string $held = '';

    private int $gate = 0;

    private ?self $peer = null;

    /** @return array{resource, self} */
    public static function connect(string $replies, string $held = '', int $gate = 0): array
    {
        if (!\in_array('scripted', stream_get_wrappers(), true)) {
            stream_wrapper_register('scripted', self::class);
        }

        $peer = new self();
        $peer->incoming = $replies;
        $peer->held = $held;
        $peer->gate = $gate;
        $key = (string) ++self::$opened;
        self::$connecting[$key] = $peer;

        try {
            $stream = fopen('scripted://' . $key, 'r+') ?: throw new RuntimeException('The scripted peer did not open.');
            stream_set_chunk_size($stream, 65_536);
        } finally {
            unset(self::$connecting[$key]);
        }

        return [$stream, $peer];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->peer = self::$connecting[substr($path, \strlen('scripted://'))] ?? null;

        return $this->peer instanceof self;
    }

    public function stream_read(int $count): string
    {
        $peer = $this->peer();
        $chunk = substr($peer->incoming, $peer->offset, $count);
        $peer->offset += \strlen($chunk);

        return $chunk;
    }

    public function stream_write(string $data): int
    {
        $peer = $this->peer();
        $peer->written += \strlen($data);

        if ($peer->held !== '' && $peer->written >= $peer->gate) {
            $peer->incoming .= $peer->held;
            $peer->held = '';
        }

        return \strlen($data);
    }

    public function stream_eof(): bool
    {
        $peer = $this->peer();

        return $peer->offset >= \strlen($peer->incoming) && $peer->held === '';
    }

    public function stream_set_option(int $option, int $first, ?int $second): bool
    {
        return false;
    }

    public function stream_close(): void {}

    private function peer(): self
    {
        return $this->peer ?? throw new RuntimeException('The scripted peer is not open.');
    }
}
