<?php

declare(strict_types=1);

namespace PsrComponents\Tools\Monorepo;

use Override;
use Stringable;

final readonly class Violation implements Stringable
{
    public function __construct(
        public string $package,
        public string $rule,
        public string $message,
    ) {}

    #[Override]
    public function __toString(): string
    {
        return "{$this->package}: [{$this->rule}] {$this->message}";
    }
}
