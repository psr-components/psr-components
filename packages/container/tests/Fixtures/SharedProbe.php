<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Psr\Container\ContainerInterface;

final readonly class SharedProbe
{
    public function __construct(public ContainerInterface $container) {}
}
