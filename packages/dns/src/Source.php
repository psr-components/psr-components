<?php

declare(strict_types=1);

namespace PsrComponents\Dns;

enum Source: string
{
    case Cache = 'cache';
    case Hosts = 'hosts';
    case System = 'system';
    case Server = 'server';
}
