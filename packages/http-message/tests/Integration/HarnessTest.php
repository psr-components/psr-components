<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Http\Psr7Test\BaseTest;
use PsrComponents\Http\Message\Uri;

final class HarnessTest extends BaseTest
{
    public function testBuildsOurUri(): void
    {
        self::assertInstanceOf(Uri::class, $this->buildUri('/'));
    }
}
