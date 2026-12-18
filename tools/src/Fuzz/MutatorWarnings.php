<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Fuzz;

use Closure;

final class MutatorWarnings
{
    private ?Closure $previous = null;

    public static function ignore(): true
    {
        $warnings = new self();
        $previous = set_error_handler($warnings->handle(...));
        $warnings->previous = $previous === null ? null : $previous(...);

        return true;
    }

    private function handle(int $level, string $message, string $file, int $line): bool
    {
        if (str_ends_with($file, '/php-fuzzer/src/Mutation/Mutator.php')) {
            return true;
        }

        return $this->previous instanceof Closure && (bool) ($this->previous)($level, $message, $file, $line);
    }
}
