<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

enum Http3
{
    case Off;
    case Negotiate;
    case Only;
}
