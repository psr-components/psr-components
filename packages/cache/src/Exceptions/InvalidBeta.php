<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use InvalidArgumentException as BaseInvalidArgument;
use Psr\Cache\InvalidArgumentException;

final class InvalidBeta extends BaseInvalidArgument implements InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly float $beta,
    ) {
        parent::__construct(sprintf('The beta of %s is not allowed: pass 0 to turn early recomputation off, 1.0 for the default, or a larger number to recompute earlier.', is_nan($beta) ? 'NAN' : (string) $beta));
    }
}
