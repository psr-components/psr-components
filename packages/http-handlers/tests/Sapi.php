<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers;

use PsrComponents\Http\Handlers\Tests\Fixtures\Sapi;

function headers_sent(?string &$filename = null, ?int &$line = null): bool
{
    $filename = Sapi::$sentFile;
    $line = Sapi::$sentLine;

    return Sapi::$sentFile !== null;
}

function header(string $header, bool $replace = true, int $response_code = 0): void
{
    Sapi::$calls[] = ['header', $header, $replace, $response_code];
}

/**
 * @return array<int, array<string, mixed>>
 */
function ob_get_status(bool $full_status = false): array
{
    return Sapi::$buffers;
}

function ob_end_clean(): bool
{
    $buffer = array_pop(Sapi::$buffers);
    Sapi::$calls[] = ['ob_end_clean', $buffer['name'] ?? null];

    return true;
}

function flush(): void
{
    Sapi::$calls[] = ['flush', (string) ob_get_contents()];
}
