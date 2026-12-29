@verbatim
## psr-components/dns

A non-blocking DNS resolver for PHP 8.5. It turns a host name into the addresses to try, answers a query for any record type and names an address, and it suspends only the task that asks, never the process.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Dns\ResolverInterface;

function connectTo(ResolverInterface $resolver, string $host, int $port)
{
    $address = $resolver->resolve($host)[0];

    return stream_socket_client(str_contains($address, ':') ? "tcp://[$address]:$port" : "tcp://$address:$port");
}
</code-snippet>

### Best practices

- Catch the specific exceptions in `PsrComponents\Dns\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
