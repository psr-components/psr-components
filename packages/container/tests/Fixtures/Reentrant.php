<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Psr\Container\ContainerInterface;

final class Reentrant
{
    public function __construct(ContainerInterface $container)
    {
        $container->get('nope');
    }
}
