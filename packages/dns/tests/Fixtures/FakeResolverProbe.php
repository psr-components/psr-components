<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PsrComponents\Dns\Testing\FakeResolver;

final class FakeResolverProbe extends TestCase
{
    public function testPassingAssertion(): void
    {
        $resolver = new FakeResolver();
        $resolver->returns('example.com', ['192.0.2.1']);
        $resolver->resolve('example.com');
        $resolver->assertResolved('example.com');
    }

    public function testFailingAssertion(): void
    {
        new FakeResolver()->assertResolved('example.com');
    }
}
