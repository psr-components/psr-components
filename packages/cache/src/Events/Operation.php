<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Events;

enum Operation: string
{
    case Save = 'save';
    case Commit = 'commit';
    case Delete = 'delete';
    case Clear = 'clear';
    case InvalidateTags = 'invalidateTags';
}
