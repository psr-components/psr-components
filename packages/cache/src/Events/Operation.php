<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Events;

enum Operation
{
    case Save;
    case Commit;
    case Delete;
    case Clear;
    case InvalidateTags;
}
