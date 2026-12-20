@verbatim
## psr-components/container

PSR-11 dependency injection container for PHP 8.5. `Container` autowires classes from their constructor types, keeps per-request services in scopes, makes services lazy with native lazy objects, and can swap reflection for plans written at deploy time.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use Psr\Log\LoggerInterface;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;

$container = new Container([
    LoggerInterface::class => FileLogger::class,
    PaymentGateway::class => StripeGateway::class,
    StripeGateway::class => new Autowire(apiKey: $config['stripe_key']),
]);

$checkout = $container->get(Checkout::class);
</code-snippet>

Concrete classes need no definition: the container reads `Checkout`'s constructor, builds what it asks for, and returns the same instance on every later call.

### Usage

- A parameter the container can't supply keeps its default, so `?LoggerInterface $logger = null` gets `null`. A nullable parameter without a default fails.
- A `string`, `int` or other built-in parameter without a default needs a value from `Autowire`.
- Definition keys match exactly, so write them with `::class`. `ContainerInterface` and `Container` resolve to the container itself.
- When two fibers build the same shared service at once, both get the one that finished first.

#### Definitions

A definition is a class name to alias, a factory closure called once with the container, an instance, or an `Autowire` with named constructor arguments, for the key's class or for another class with `Autowire::of()`.

<code-snippet name="Definitions" lang="php">
$container = new Container([
    LoggerInterface::class => FileLogger::class,
    Connection::class => fn (ContainerInterface $c): Connection => new Connection($dsn),
    ClockInterface::class => new SystemClock(),
    Mailer::class => new Autowire(from: 'shop@example.com'),
    PaymentGateway::class => Autowire::of(StripeGateway::class, apiKey: $key),
]);
</code-snippet>

#### Scopes

A class marked `#[Scoped]`, or a definition wrapped in `new Scoped(...)`, is built once per `scope()`, which a worker opens for each request or job.

<code-snippet name="Scopes" lang="php">
use PsrComponents\Container\Scoped;

#[Scoped]
final class CurrentUser
{
    public ?User $user = null;
}

foreach ($queue->jobs() as $job) {
    $scope = $container->scope();
    $scope->get(CurrentUser::class)->user = $job->user;
    $scope->get(JobRunner::class)->run($job);
}
</code-snippet>

Asking the root for a scoped service, or building a shared service that depends on one, throws `ScopeViolation`.

#### Lazy services

A class marked `#[Lazy]`, or an `Autowire` wrapped in `new Lazy(...)`, comes back as a native lazy object that the container builds on first use, which also breaks constructor cycles.

<code-snippet name="Lazy services" lang="php">
$container = new Container([Report::class => new Lazy(new Autowire(format: 'pdf'))]);
</code-snippet>

Only autowired classes can be lazy. A factory that wants laziness returns a lazy object itself.

#### Events

Pass a PSR-14 dispatcher and the container dispatches `ServiceCreated`, with `$id` and `$class`, after it builds each service.

<code-snippet name="Events" lang="php">
$container = new Container($definitions, dispatcher: $events);
</code-snippet>

#### Plans

Without plans, the container reflects on each class the first time it builds it, which PHP-FPM repeats on every request. Write plans at deploy time and point the container at them:

<code-snippet name="Plans" lang="php">
new Container($definitions)->writePlans('/var/lib/app/container.php', ['App\\']);

$container = new Container($definitions, plans: '/var/lib/app/container.php');
</code-snippet>

The container refuses a plan file that another user could have written. [Plans](https://github.com/psr-components/psr-components/blob/main/packages/container/docs/plans.md) covers the checks, deploys that pass them, OPcache, and the autoloaded plans class.

#### Checking the graph

`verify()` resolves the graph from the roots you give it without building anything, so a test catches a missing binding before a deploy does.

<code-snippet name="Checking the graph" lang="php">
$report = new Container(require 'config/services.php')->verify(['App\\']);

expect($report->planned)->toContain(Checkout::class);
</code-snippet>

It throws `InvalidContainer` listing every problem, and returns a `PlanReport` with the classes it planned and the ones it skipped.

#### Overriding services

`with()` returns a new container with your definitions on top and none of the original's built services, which suits tests.

<code-snippet name="Overriding services" lang="php">
$container = $app->with([PaymentGateway::class => new FakePaymentGateway()]);
</code-snippet>

### Testing

`FakeContainer` stands in for any PSR-11 container in a library's tests. It returns only the entries it was given and records every `get()`.

<code-snippet name="Testing with FakeContainer" lang="php">
use PsrComponents\Container\Testing\FakeContainer;

$container = new FakeContainer([LoggerInterface::class => new NullLogger()]);
$sdk = new WeatherSdk($container);

$sdk->forecast('Oslo');

$container->assertResolved(LoggerInterface::class, times: 1);
</code-snippet>

`assertResolved()`, `assertNotResolved()` and `assertNothingResolved()` throw `AssertionFailed`, a negative `times` throws `InvalidExpectation`, and `resolved()` and `reset()` read and clear the record.

### Best practices

- Type your code against `Psr\Container\ContainerInterface` rather than psr-components classes, so any PSR-11 implementation can replace this one.
- In tests, use `PsrComponents\Container\Testing\FakeContainer` instead of a mock, and check what your code did with its `assert*()` methods.
- Methods marked `#[\NoDiscard]` return a new instance and leave the original unchanged, so always use their return value.
- Catch the specific exceptions in `PsrComponents\Container\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
