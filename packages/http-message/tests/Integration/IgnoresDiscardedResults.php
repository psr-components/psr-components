<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

trait IgnoresDiscardedResults
{
    #[Before]
    protected function ignoreDiscardedResults(): void
    {
        $previous = null;
        $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous): bool {
            if (str_contains($message, 'should either be used or intentionally ignored')) {
                return true;
            }

            return $previous === null ? false : (bool) $previous($level, $message, $file, $line);
        });
    }

    #[After]
    protected function restoreErrorHandler(): void
    {
        restore_error_handler();
    }
}
