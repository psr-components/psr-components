# psr-components/container

PSR-11 dependency injection container for PHP 8.5. `Container` autowires classes from their constructor types, keeps per-request services in scopes, makes services lazy with native lazy objects, and can swap reflection for plans written at deploy time. Its `get()` of a built service is faster than Symfony's, PHP-DI's, Illuminate's and League's, and it builds a graph faster than uncompiled PHP-DI, Illuminate and League ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#container)).

## Installation

```bash
composer require psr-components/container
```

## Quickstart

```php
use Psr\Log\LoggerInterface;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;

$container = new Container([
    LoggerInterface::class => FileLogger::class,
    PaymentGateway::class => StripeGateway::class,
    StripeGateway::class => new Autowire(apiKey: $config['stripe_key']),
]);

$checkout = $container->get(Checkout::class);
```

Concrete classes need no definition: the container reads `Checkout`'s constructor, builds what it asks for, and returns the same instance on every later call.

## Usage

- A parameter the container can't supply keeps its default, so `?LoggerInterface $logger = null` gets `null`. A nullable parameter without a default fails.
- A `string`, `int` or other built-in parameter without a default needs a value from `Autowire`.
- Definition keys match exactly, so write them with `::class`. `ContainerInterface` and `Container` resolve to the container itself.
- When two fibers build the same shared service at once, both get the one that finished first.

### Definitions

A definition is a class name to alias, a factory closure called once with the container, an instance, or an `Autowire` with named constructor arguments, for the key's class or for another class with `Autowire::of()`.

```php
$container = new Container([
    LoggerInterface::class => FileLogger::class,
    Connection::class => fn (ContainerInterface $c): Connection => new Connection($dsn),
    ClockInterface::class => new SystemClock(),
    Mailer::class => new Autowire(from: 'shop@example.com'),
    PaymentGateway::class => Autowire::of(StripeGateway::class, apiKey: $key),
]);
```

### Scopes

A class marked `#[Scoped]`, or a definition wrapped in `new Scoped(...)`, is built once per `scope()`, which a worker opens for each request or job.

```php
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
```

Asking the root for a scoped service, or building a shared service that depends on one, throws `ScopeViolation`.

### Lazy services

A class marked `#[Lazy]`, or an `Autowire` wrapped in `new Lazy(...)`, comes back as a native lazy object that the container builds on first use, which also breaks constructor cycles.

```php
$container = new Container([Report::class => new Lazy(new Autowire(format: 'pdf'))]);
```

Only autowired classes can be lazy. A factory that wants laziness returns a lazy object itself.

### Events

Pass a PSR-14 dispatcher and the container dispatches `ServiceCreated`, with `$id` and `$class`, after it builds each service.

```php
$container = new Container($definitions, dispatcher: $events);
```

### Plans

Without plans, the container reflects on each class the first time it builds it, which PHP-FPM repeats on every request. Write plans at deploy time and point the container at them:

```php
new Container($definitions)->writePlans('/var/lib/app/container.php', ['App\\']);

$container = new Container($definitions, plans: '/var/lib/app/container.php');
```

The container refuses a plan file that another user could have written. [Plans](docs/plans.md) covers the checks, deploys that pass them, OPcache, and the autoloaded plans class.

### Checking the graph

`verify()` resolves the graph from the roots you give it without building anything, so a test catches a missing binding before a deploy does.

```php
$report = new Container(require 'config/services.php')->verify(['App\\']);

expect($report->planned)->toContain(Checkout::class);
```

It throws `InvalidContainer` listing every problem, and returns a `PlanReport` with the classes it planned and the ones it skipped.

### Overriding services

`with()` returns a new container with your definitions on top and none of the original's built services, which suits tests.

```php
$container = $app->with([PaymentGateway::class => new FakePaymentGateway()]);
```

## Testing

`FakeContainer` stands in for any PSR-11 container in a library's tests. It returns only the entries it was given and records every `get()`.

```php
use PsrComponents\Container\Testing\FakeContainer;

$container = new FakeContainer([LoggerInterface::class => new NullLogger()]);
$sdk = new WeatherSdk($container);

$sdk->forecast('Oslo');

$container->assertResolved(LoggerInterface::class, times: 1);
```

`assertResolved()`, `assertNotResolved()` and `assertNothingResolved()` throw `AssertionFailed`, a negative `times` throws `InvalidExpectation`, and `resolved()` and `reset()` read and clear the record.

## Errors

| Exception             | Thrown when                                                                                |
| --------------------- | ------------------------------------------------------------------------------------------ |
| `NotFound`            | an ID has no definition and isn't a concrete class                                         |
| `ResolutionFailed`    | a service can't be built, or its constructor, factory or a `ServiceCreated` listener threw |
| `CircularDependency`  | services depend on each other in a loop                                                    |
| `ScopeViolation`      | the root gets a scoped service, or a shared service depends on one                         |
| `InvalidDefinition`   | the constructor gets a definition it can't use                                             |
| `InvalidContainer`    | `verify()` or `writePlans()` finds problems                                                |
| `PlanFileNotReadable` | the plan file or plans class is missing, untrusted or not written by `writePlans()`        |
| `PlanFileNotWritable` | `writePlans()` can't write the file, or the class name isn't one                           |

All implement `Psr\Container\ContainerExceptionInterface`, and `NotFound` implements `NotFoundExceptionInterface`. `ScopeViolation` and `InvalidContainer` extend `LogicException`, `InvalidDefinition` extends `InvalidArgumentException`, and the rest extend `RuntimeException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/container/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
