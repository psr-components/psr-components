# psr-components/container

**A PSR-11 autowiring container for PHP 8.5 with scopes, native lazy objects, an optional plan file, and a fake.**

An app asks for services by class, and most of them need no setup: `Container` reads constructor types and builds the graph itself. A short array covers interfaces, settings, and services that live for one request or job. In production, an optional plan file written at deploy time replaces reflection with generated code that OPcache keeps in shared memory. `Testing\FakeContainer` stands in for any PSR-11 container in an SDK's tests.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/container
```

Requires PHP 8.5 or newer. The package depends on `psr/container` and `psr/event-dispatcher`, and declares `psr/container-implementation`, so libraries that ask for "any PSR-11 container" accept it. It uses `psr/event-dispatcher` only for the interface; events are off unless you pass a dispatcher.

## Quickstart

Concrete classes resolve with no definition. Interfaces and settings take one line each:

```php
use Psr\Log\LoggerInterface;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;

$container = new Container([
    LoggerInterface::class => FileLogger::class,
    PaymentGateway::class => StripeGateway::class,
    StripeGateway::class => new Autowire(apiKey: getenv('STRIPE_KEY') ?: throw new RuntimeException('Set STRIPE_KEY')),
]);

$checkout = $container->get(Checkout::class);
```

`Checkout` asks for a `PaymentGateway` and a `LoggerInterface` in its constructor; the container builds a `StripeGateway` with the key and a `FileLogger`, and hands back the same `Checkout` on every later call. `$container->has(Checkout::class)` says whether an ID can be resolved, without building it. `getenv()` returns `false` for a variable that isn't set, so the `?: throw` stops the app at startup with a message that names the variable, rather than letting a `TypeError` surface later from inside the container.

A worker that handles many requests or jobs opens a scope for each one. Services marked `#[Scoped]` live as long as that scope:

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

## Core concepts

### Autowiring

For a class with no definition, the container reads its constructor and resolves each parameter in order:

- A parameter typed with a class or interface gets that service.
- A parameter with a default the container can't supply keeps its default, so `?LoggerInterface $logger = null` gets `null` when nothing provides a logger. A nullable parameter without a default, such as `?LoggerInterface $logger`, fails: the container never makes up a `null`.
- A `string`, `int` or other built-in parameter without a default needs a value from `Autowire`.

Class IDs ignore a leading backslash, and ignore case once the class is loaded, as PHP does: `get('\\App\\Checkout')` and `get(Checkout::class)` return the same instance. `ContainerInterface` and `Container` resolve to the container itself.

### Definitions

The constructor takes an array from ID to definition. Definitions are fixed once the container exists, and the constructor checks their shape without loading any class.

| Definition | Meaning |
| --- | --- |
| `LoggerInterface::class => FileLogger::class` | An alias: asking for the key returns the target service. |
| `Connection::class => fn (ContainerInterface $c): Connection => new Connection(getenv('DATABASE_URL') ?: throw new RuntimeException('Set DATABASE_URL'))` | A factory, called once with the container. |
| `Clock::class => new SystemClock()` | An instance, returned as given. |
| `StripeGateway::class => new Autowire(apiKey: 'sk_live_…')` | The key's class, autowired with these named arguments. |
| `PaymentGateway::class => Autowire::of(StripeGateway::class, apiKey: 'sk_live_…')` | Another class, autowired with these named arguments. |
| `new Scoped(...)`, `new Lazy(...)` | A scoped or lazy version of one of the preceding definitions. |

A key is matched exactly, so write class keys with `::class`. `verify()` reports a key that differs from its class name in case, since a dependency typed with the class never reaches it.

`new Autowire(...)` takes only constructor arguments, so a parameter named `$class` takes a value like any other: `Repository::class => new Autowire(class: User::class)`. `Autowire::of()` takes the class to build first, as `$concrete`, then the arguments, so it can't pass a constructor argument named `concrete`; define that class with a factory closure instead. `Autowire::$class` names the class to build, `null` for the key itself, and `Autowire::$arguments` holds the arguments by parameter name. Arguments are literal values. When a dependency needs configuration of its own, define that dependency with a factory or its own `Autowire`, and let autowiring pass it along.

### Shared and scoped services

A service is shared by default: the container builds it once and returns it for the life of the process. A scoped service is built once per scope instead. Mark the class `#[Scoped]`, or wrap its definition: `CurrentUser::class => new Scoped(fn (): CurrentUser => new CurrentUser())`. `Scoped::$definition` holds the wrapped definition.

`$container->scope()` returns a container that shares the root's shared services and holds its own scoped ones. Only a scope resolves scoped services. Asking the root for one throws `ScopeViolation`, and so does a shared service that depends on a scoped one, since it would keep the first request's user for every request after it. Make the dependent service scoped too, or pass the value to its methods.

A scoped service that takes the container holds its own scope, so the two form a reference cycle that PHP frees only when its cycle collector runs. A worker that needs the destructors of scoped services to run at the end of each request injects their dependencies instead of the container, or calls `gc_collect_cycles()` after it drops the scope.

Coroutine servers such as Swoole and AMPHP can resolve services from several fibers at once. When two fibers build the same shared service at the same time, each builds one, and both get the one finished first.

### Lazy services

A lazy service is a native PHP lazy object: `get()` returns it at once, and the container builds it the first time code reads or writes it. Use it for an expensive service that most requests never use, or to break a constructor cycle. Mark the class `#[Lazy]`, or wrap an autowired definition: `Report::class => new Lazy(new Autowire())`. `Lazy::$definition` holds the wrapped definition.

If the constructor throws, the first access throws `ResolutionFailed` with the original as `previous`, the object stays lazy, and the next access tries again. PHP can't make its own classes lazy, so laziness applies to autowired classes only; a factory can return a lazy object it makes itself.

### Events

Pass a PSR-14 dispatcher as the third argument, and the container dispatches `ServiceCreated` after it builds each service, with `ServiceCreated::$id` and `ServiceCreated::$class`. A lazy service counts as created when it's first used. If a listener throws, `get()` throws `ResolutionFailed` with the listener's exception as `previous`, and the container doesn't keep the service.

### The plan file

Without a plan file, the container reflects on each class the first time it builds it. A long-running worker pays that once. A PHP-FPM app pays it on every request, so for production, write the plans at deploy time:

```php
$definitions = require __DIR__ . '/config/services.php';

$report = new Container($definitions)->writePlans(__DIR__ . '/var/container.php', [
    'App\\',
    Checkout::class,
]);
```

and point the app at the file:

```php
$container = new Container($definitions, plans: __DIR__ . '/var/container.php');
```

Roots are class names, or namespace prefixes ending in a backslash. `writePlans()` walks the graph from each root without calling any factory. Every definition and every class root must resolve, or it throws `InvalidContainer` listing every problem and writes nothing. Under a namespace root, classes that aren't services are skipped: interfaces, enums, abstract classes, classes without a public constructor, and classes whose own constructor needs a `string`, `int` or other built-in value with no default. Every other class under the root must resolve, so an unbound interface, a cycle, or a scope violation is reported, not skipped. Point namespace roots at code that holds services, such as `App\\Http\\`, rather than at value objects. The returned `PlanReport` lists `PlanReport::$planned` and `PlanReport::$skipped`, which maps each skipped class to the reason.

The file is a generated PHP class with a method for each planned service, which builds the service as the container would, with the same scopes, cycle checks, errors and `ServiceCreated` events. `writePlans()` checks class and parameter names before it writes them as code and writes every other value as a literal, never as an object, and it replaces the file atomically. Lazy services, factories, and classes with an optional parameter typed with a class, such as `?LoggerInterface $logger = null`, are built from the constructor plans the file holds as well, without generated code. A definition passed to `new Container()` always wins: when a service's definition differs from the one `writePlans()` saw, the container builds it from those plans or by reflection instead.

The plan file is PHP code that every `new Container(plans: ...)` runs, so the container checks who could have written it before it includes it, as `FilesystemPool` in psr-components/cache does for its directory. The file and its directory must belong to the user PHP runs as, or to root, and neither may be writable by its group or by other users. Every directory that holds a symbolic link on the way to the file, such as the one holding a release layout's `current` link, must pass the same check, so a link planted in a shared directory can't point the container at other code, and a path through more than 40 links is refused. Every other directory the path passes through, before and after following links, must belong to the user PHP runs as or to root too, whatever its mode, and may not be writable by its group or by other users, unless it is a sticky directory, as `/tmp` usually is; then the entry below it on the path must belong to the user PHP runs as or to root. Otherwise another user, the directory's owner included, could rename a directory on the path between the check and the include. Otherwise the constructor throws `PlanFileNotReadable` and runs nothing. A path that holds a NUL byte throws `PlanFileNotReadable` as well.

The check reads owners and mode bits, not access control lists. On Linux, a POSIX ACL entry that grants write access shows in the group mode bits, so the check catches it. On macOS, an ACL added with `chmod +a` can let other users write to a directory whose mode is `0755`, and the container doesn't see it, so don't keep the plans below a directory with such an ACL.

When one user deploys and PHP-FPM runs as another, even one in the same group, the plans pass the check in any of three ways: write them as the FPM user (`sudo -u www-data php bin/deploy.php`), write them as root, such as in a deploy step that runs as root, or `chown` the file and its directory to the FPM user or to root afterward. Every directory on the path to them must belong to the FPM user or to root as well, so a tree that belongs to the deploy user, such as `/home/deploy/app`, can't hold them; keep them in a directory such as `/var/lib/app` instead, which belongs to the FPM user or root and sits below directories that belong to root. `writePlans()` creates the file with mode `0644` narrowed by the umask, so a umask of `077` gives `0600`. A relative path is resolved against the current directory, both when writing and when reading, never through `include_path`; when PHP can't tell the current directory, such as after it was removed, `writePlans()` throws `PlanFileNotWritable` and `new Container(plans: ...)` throws `PlanFileNotReadable`. Windows skips the ownership and mode checks.

Rebuild the plan file on every deploy. A class missing from the file falls back to reflection, but the file doesn't notice a constructor that changed after it was written. A plan file that version 0.11 wrote still works, without generated code, until `writePlans()` replaces it. `writePlans()` clears the file from OPcache only in the process that runs it, so a deploy script run from the CLI doesn't reach PHP-FPM. FPM picks up the new file by its timestamp, unless `opcache.validate_timestamps` is off; then reload FPM after writing it.

`$container->verify($roots)` runs the same check without writing anything, so a test can catch a broken graph before a deploy does:

```php
it('wires every service', function (): void {
    $report = new Container(require __DIR__ . '/../config/services.php')->verify(['App\\']);

    expect($report->planned)->toContain(Checkout::class);
});
```

### Plans as an autoloaded class

`new Container(plans: ...)` pays for its checks on every request: a few `stat` calls for each directory on the path, more for a path through a release link. Plans written as a class of your own skip them, and `opcache.preload` can load them before the first request. Pass the class name as the third argument of `writePlans()`, write the file where Composer's autoloader finds it, and name the class in `plansClass`:

```php
$report = new Container($definitions)->writePlans(__DIR__ . '/src/ContainerPlans.php', ['App\\'], 'App\\ContainerPlans');

$container = new Container($definitions, plansClass: App\ContainerPlans::class);
```

The trade-off is who vouches for the code. The checked plan file refuses to run if another user could have written it. A plans class is checked by nothing but your deploy, like `vendor/` and the rest of your code, as Symfony's and PHP-DI's compiled containers are: anyone who can write its file can run code in the app. Use it when the app's code directory is deployed read-only for the user PHP runs as, and keep the plan file when the plans live in a writable directory such as `var/`.

The class is generated code that calls the container's internal classes, so leave its file out of static analysis and code style checks. It declares the class unconditionally, so load it only through the autoloader or preloading, never with `plans:`. Passing both `plans` and `plansClass` throws `PlanFileNotReadable`, and so does a `plansClass` that the autoloader can't load or that `writePlans()` didn't write. A class name that isn't one, such as `App\`, makes `writePlans()` throw `PlanFileNotWritable`.

### Performance

The benchmarks build a 50-service graph from scratch, as PHP-FPM does on each request, get a request's service, and `get()` a service that's already built. For the request, psr-components and Illuminate open a scope and build a scoped `Request` that the scope keeps for its lifetime; Symfony, PHP-DI and League have no scopes, so they build a non-shared `Request` anew on each call. The plan file sits behind a release link, at `app/current/var/cache/plans.php` where `current` points to `releases/1`. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Container | Build | Request scope | `get()` of a built service |
| --- | --- | --- | --- |
| psr-components, plan file | 21 μs | 0.53 μs | 0.03 μs |
| psr-components, plans class | 13 μs | 0.53 μs | 0.03 μs |
| psr-components, runtime | 69 μs | 0.44 μs | 0.03 μs |
| Symfony, compiled | 7 μs | 0.16 μs | 0.04 μs |
| PHP-DI, compiled | 15 μs | 0.81 μs | 0.04 μs |
| PHP-DI | 107 μs | 1.19 μs | 0.04 μs |
| Illuminate | 112 μs | 1.32 μs | 0.11 μs |
| League | 202 μs | 2.93 μs | 0.80 μs |

Symfony and PHP-DI compile one container class for the whole app. `writePlans()` generates code as well, but only for the services it plans, from the same definitions that run by reflection in development, and the package's tests run every behaviour both ways. Most of the gap between the plan file and the plans class is the plan file's ownership checks. From its second scope on, the container builds a scoped service whose constructor takes only services straight from the dependencies it found the first time, with the same cycle checks, errors and events, so the runtime row leads the psr-components rows in the Request scope column: the plans build `Request` with their generated code instead. CI fails a change that makes the runtime container's `get()` of a built service take more than 1.10 times the fastest competitor's time. It reports Build and the plan rows without gating until the plans close the gap with compiled containers, and Request scope because the containers do different work in it.

## Testing

An app test swaps a service with `$container->with([...])`, which returns a new container with the overrides on top of the original definitions and none of its built services:

```php
$container = app()->with([PaymentGateway::class => new FakePaymentGateway()]);

$container->get(Checkout::class)->pay($order);
```

`with()` and `scope()` carry PHP 8.5's `#[\NoDiscard]` attribute, so PHP warns when a call throws the new container away.

An SDK that takes a PSR-11 container uses `Testing\FakeContainer`, which returns only the entries it was given and records every `get()`:

```php
use PsrComponents\Container\Testing\FakeContainer;

it('looks up the logger once', function (): void {
    $container = new FakeContainer([LoggerInterface::class => new NullLogger()]);
    $sdk = new WeatherSdk($container);

    $sdk->forecast('Oslo');
    $sdk->forecast('Bergen');

    $container->assertResolved(LoggerInterface::class, times: 1);
});
```

`FakeContainer` never autowires: an ID it wasn't given throws `NotFound`, which names the missing entry. `FakeContainer::resolved()` returns every ID passed to `get()` in order, including ones it rejected, and `FakeContainer::reset()` forgets them.

- `FakeContainer::assertResolved()` passes when the ID was resolved, `$times` times if you pass it.
- `FakeContainer::assertNotResolved()` passes when the ID was never resolved, and `FakeContainer::assertNothingResolved()` when nothing was.

A failed assertion throws `AssertionFailed`, which PHPUnit reports as a failure, with every resolved ID in the message. A passing one counts as an assertion when PHPUnit is loaded. A negative `$times` throws `InvalidExpectation`, whose `$expectation` names the argument.

## Errors

Every exception the container throws implements `Psr\Container\ContainerExceptionInterface`. The two from `FakeContainer`'s assertions, `InvalidExpectation` and `AssertionFailed`, live in `PsrComponents\Container\Testing` and report a broken test instead; the others live in `PsrComponents\Container\Exceptions`. Each carries its context in `readonly` properties and says what to do next. The package throws the exceptions in `PsrComponents\Container\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `NotFound` | `RuntimeException`, `Psr\Container\NotFoundExceptionInterface` | `get()` asks for an ID with no definition that isn't a concrete class | `NotFound::$id`, `NotFound::$reason` |
| `ResolutionFailed` | `RuntimeException`, `Psr\Container\ContainerExceptionInterface` | a service or one of its dependencies can't be built, or its constructor, its factory, or a `ServiceCreated` listener threw | `ResolutionFailed::$id`, `ResolutionFailed::$path`, `ResolutionFailed::$reason` |
| `CircularDependency` | `RuntimeException`, `Psr\Container\ContainerExceptionInterface` | services depend on each other in a loop | `CircularDependency::$cycle` |
| `ScopeViolation` | `LogicException`, `Psr\Container\ContainerExceptionInterface` | the root is asked for a scoped service, or a shared service depends on one | `ScopeViolation::$shared`, `ScopeViolation::$scoped`, `ScopeViolation::$path` |
| `InvalidDefinition` | `InvalidArgumentException`, `Psr\Container\ContainerExceptionInterface` | the constructor gets a definition it can't use | `InvalidDefinition::$id`, `InvalidDefinition::$reason` |
| `InvalidContainer` | `LogicException`, `Psr\Container\ContainerExceptionInterface` | `verify()` or `writePlans()` finds problems | `InvalidContainer::$problems` |
| `PlanFileNotReadable` | `RuntimeException`, `Psr\Container\ContainerExceptionInterface` | the plan file is missing, belongs to another user, can be written by other users, or doesn't return plans, or `plansClass` names no class that `writePlans()` wrote; [The plan file](#the-plan-file) lists the deploys that pass | `PlanFileNotReadable::$path`, `PlanFileNotReadable::$reason` |
| `PlanFileNotWritable` | `RuntimeException`, `Psr\Container\ContainerExceptionInterface` | `writePlans()` can't write to the path, or its class name isn't one | `PlanFileNotWritable::$path`, `PlanFileNotWritable::$reason` |
| `InvalidExpectation` | `InvalidArgumentException` | a `FakeContainer` assertion can never pass | `InvalidExpectation::$expectation`: `times` |
| `AssertionFailed` | `AssertionError` | a `FakeContainer` assertion failed | the message |

Paths in messages join each step with ` → `, as in `App\Checkout → App\PaymentGateway → string $apiKey`.

## Next steps

- Read the [PSR-11 specification](https://www.php-fig.org/psr/psr-11/) for the full interface contract.
- Dispatch `ServiceCreated` with [psr-components/event-dispatcher](https://github.com/psr-components/event-dispatcher).
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
