<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Psr\Container\ContainerInterface;
use PsrComponents\Container\Scoped;

#[Scoped]
final readonly class Profile
{
    public function __construct(public CurrentUser $user, public Timer $timer, public ContainerInterface $container) {}
}
