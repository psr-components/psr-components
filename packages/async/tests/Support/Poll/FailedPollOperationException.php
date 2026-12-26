<?php

declare(strict_types=1);

namespace Io\Poll;

use Exception;

abstract class FailedPollOperationException extends Exception
{
    public const int ERROR_NONE = 0;
    public const int ERROR_SYSTEM = 101;
    public const int ERROR_NOMEM = 102;
    public const int ERROR_INVALID = 103;
    public const int ERROR_EXISTS = 104;
    public const int ERROR_NOTFOUND = 105;
    public const int ERROR_TIMEOUT = 106;
    public const int ERROR_INTERRUPTED = 107;
    public const int ERROR_PERMISSION = 108;
    public const int ERROR_TOOBIG = 109;
    public const int ERROR_AGAIN = 110;
    public const int ERROR_NOSUPPORT = 111;
}
