<?php

declare(strict_types=1);

namespace PsrComponents\Clock;

enum Operation: string
{
    case Sleep = 'sleep';
    case Wait = 'wait';
    case Advance = 'advance';
    case Expect = 'expect';
}
