# Plans

Without plans, `Container` reflects on each class the first time it builds it. Plans written at deploy time replace that reflection with generated code that OPcache keeps in shared memory.

## Writing plans

```php
$report = new Container($definitions)->writePlans('/var/lib/app/container.php', [
    'App\\Http\\',
    Checkout::class,
]);

$container = new Container($definitions, plans: '/var/lib/app/container.php');
```

Roots are class names, or namespace prefixes ending in a backslash. `writePlans()` walks the graph from each root without calling any factory. If any definition or class root fails to resolve, it throws `InvalidContainer` listing every problem and writes nothing.

Under a namespace root it skips classes that aren't services: interfaces, enums, abstract classes, classes without a public constructor, and classes whose own constructor needs a built-in value with no default. Every other class must resolve, so point namespace roots at code that holds services rather than at value objects. `PlanReport::$planned` lists the planned classes and `PlanReport::$skipped` maps each skipped class to the reason. `verify()` runs the same walk without writing.

The file is a generated PHP class that builds each planned service as the container would, with the same scopes, cycle checks, errors, and events. `writePlans()` replaces it atomically, with mode `0644` narrowed by the umask. A definition passed to `new Container()` always wins: when it differs from the one `writePlans()` saw, the container builds that service without generated code. A relative path is resolved against the current directory, never through `include_path`.

## Deploying

- Rebuild the plans on every deploy. A class missing from them falls back to reflection, but the plans don't notice a constructor that changed.
- A plan file that version 0.11 wrote throws `PlanFileNotReadable`; write it again.
- `writePlans()` clears the file from OPcache only in its own process. PHP-FPM picks up the new file by its timestamp, unless `opcache.validate_timestamps` is off; then reload FPM.

## Trust checks

The plan file is PHP code that every `new Container(plans: ...)` includes, so the container first checks who could have written it, and throws `PlanFileNotReadable` without running anything when a check fails. Its `$reason` names the file or directory at fault and the fix.

- The file and its directory must belong to the user PHP runs as, or to root, and neither may be writable by its group or by other users.
- Every directory that holds a symbolic link on the way, such as the one holding a release's `current` link, must pass the same check. A path through more than 40 links is refused.
- Every other directory on the path, before and after following links, must belong to the user PHP runs as or to root, and may not be writable by its group or others unless it is sticky, as `/tmp` usually is. Below a sticky directory, the next entry on the path must belong to the user PHP runs as or to root.
- A path holding a NUL byte is refused. Windows skips the ownership and mode checks.

The checks read owners and mode bits, not access control lists. On Linux a POSIX ACL that grants write access shows in the group bits, so it's caught. On macOS an ACL added with `chmod +a` isn't, so don't keep plans below a directory that has one.

When one user deploys and PHP-FPM runs as another, even in the same group, any of these passes:

- Write the plans as the FPM user: `sudo -u www-data php bin/deploy.php`.
- Write them as root, such as in a deploy step that runs as root.
- `chown` the file and its directory to the FPM user or root afterward.

Every directory on the path must belong to the FPM user or root too, so a tree such as `/home/deploy/app` can't hold the plans. Keep them in a directory such as `/var/lib/app` instead.

## Plans as an autoloaded class

The checks cost a few `stat` calls per directory on every request. Plans written as a class of your own skip them, and `opcache.preload` can load them before the first request. Pass a class name as the third argument of `writePlans()`, write the file where Composer's autoloader finds it, and name the class in `plansClass`:

```php
new Container($definitions)->writePlans(__DIR__ . '/src/ContainerPlans.php', ['App\\'], 'App\\ContainerPlans');

$container = new Container($definitions, plansClass: App\ContainerPlans::class);
```

Nothing checks a plans class except your deploy, as with `vendor/` and the rest of your code: anyone who can write its file can run code in the app. Use it when the code directory is read-only for the user PHP runs as, and keep the plan file when plans live in a writable directory such as `var/`.

- Leave the generated file out of static analysis and code style checks; it calls the container's internal classes.
- Load it only through the autoloader or preloading, never with `plans:`, since it declares the class unconditionally.
- Passing both `plans` and `plansClass`, or a `plansClass` that can't be loaded or that `writePlans()` didn't write, throws `PlanFileNotReadable`. A third argument that isn't a class name throws `PlanFileNotWritable`.
