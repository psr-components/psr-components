<?php

declare(strict_types=1);

namespace PsrComponents\Dns;

enum Type: int
{
    case A = 1;
    case Ns = 2;
    case Cname = 5;
    case Soa = 6;
    case Ptr = 12;
    case Mx = 15;
    case Txt = 16;
    case Aaaa = 28;
    case Srv = 33;
    case Naptr = 35;
    case Dname = 39;
    case Ds = 43;
    case Sshfp = 44;
    case Rrsig = 46;
    case Nsec = 47;
    case Dnskey = 48;
    case Tlsa = 52;
    case Svcb = 64;
    case Https = 65;
    case Any = 255;
    case Caa = 257;
}
