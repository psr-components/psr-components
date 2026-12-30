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

### Testing

<code-snippet name="Testing with FakeResolver" lang="php">
use PsrComponents\Dns\Testing\FakeResolver;

$resolver = new FakeResolver();
$resolver->returns('example.com', ['192.0.2.1']);

expect(connectTo($resolver, 'example.com', 80))->not->toBeNull();
$resolver->assertResolved('example.com');
</code-snippet>

`returns()` answers `resolve()`, `records()` answers `query()` and `fails()` makes both throw what it is given. A name it was not told of is `NameNotFound` from `resolve()` and `[]` from `query()`, as with the real resolver. Names match without regard to letter case or a trailing dot. A failed `assertResolved()`, `assertQueried()` or `assertNothingAsked()` throws `Testing\AssertionFailed`, an `AssertionError`; a list of addresses that is empty or holds no IP address, or a record of the wrong type, throws `Testing\InvalidExpectation`.

### Best practices

- In tests, use `PsrComponents\Dns\Testing\FakeResolver` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\Dns\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
