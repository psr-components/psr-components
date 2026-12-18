<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client;

enum Http2
{
    case Negotiate;
    case Off;
    case PriorKnowledge;
}
