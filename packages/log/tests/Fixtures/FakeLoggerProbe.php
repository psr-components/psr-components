<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PsrComponents\Log\LogLevel;
use PsrComponents\Log\Testing\FakeLogger;

final class FakeLoggerProbe extends TestCase
{
    public function testPassingAssertion(): void
    {
        $logger = new FakeLogger();
        $logger->warning('Retrying');
        $logger->assertLogged(LogLevel::Warning);
    }

    public function testFailingAssertion(): void
    {
        new FakeLogger()->assertLogged(LogLevel::Warning);
    }
}
