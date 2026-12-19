<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

final class Instances
{
    /** @var array<string, object> */
    public array $items = [];

    public function __construct(public readonly bool $scope = false) {}
}
