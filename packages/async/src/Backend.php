<?php

declare(strict_types=1);

namespace PsrComponents\Async;

enum Backend
{
    case Extension;
    case Poll;
    case Select;
}
