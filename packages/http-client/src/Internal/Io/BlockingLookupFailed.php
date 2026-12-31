<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Dns\ResolverExceptionInterface;
use RuntimeException;

/**
 * @internal
 */
final class BlockingLookupFailed extends RuntimeException implements ResolverExceptionInterface
{
    public function __construct(public readonly string $name, public readonly string $reason)
    {
        parent::__construct(sprintf(
            'The name "%s" could not be looked up: %s. Check the name and this machine\'s DNS settings; to ask for records, or to look names up without this machine\'s settings, give the client a resolver with servers of its own, such as resolver: new Resolver(servers: [\'192.0.2.53\']) from psr-components/dns.',
            addcslashes($name, "\0..\37\177"),
            $reason,
        ));
    }
}
