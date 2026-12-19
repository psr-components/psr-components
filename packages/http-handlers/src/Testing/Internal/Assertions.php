<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Testing\Internal;

use PHPUnit\Framework\Assert;
use PsrComponents\Http\Handlers\Testing\AssertionFailed;

/**
 * @internal
 */
final class Assertions
{
    public static function pass(): void
    {
        if (class_exists(Assert::class)) {
            Assert::assertThat(true, Assert::isTrue());
        }
    }

    public static function fail(string $message): never
    {
        throw new AssertionFailed($message);
    }
}
