<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

final class Sapi
{
    public static ?string $sentFile = null;

    public static ?int $sentLine = null;

    /** @var list<array<string, mixed>> */
    public static array $buffers = [];

    /** @var list<array{0: string, 1?: mixed, 2?: mixed, 3?: mixed}> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$sentFile = null;
        self::$sentLine = null;
        self::$buffers = [];
        self::$calls = [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function buffer(string $name, int $used, bool $removable = true): array
    {
        return ['name' => $name, 'buffer_used' => $used, 'flags' => $removable ? PHP_OUTPUT_HANDLER_STDFLAGS : PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE];
    }

    /**
     * @return list<array{0: string, 1?: mixed, 2?: mixed, 3?: mixed}>
     */
    public static function of(string $kind): array
    {
        return array_values(array_filter(self::$calls, static fn(array $call): bool => $call[0] === $kind));
    }
}
