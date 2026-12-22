<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Exception;
use Psr\SimpleCache\InvalidArgumentException;

final class InvalidCacheKey extends Exception implements InvalidArgumentException {}
