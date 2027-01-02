# Plans

Plans replace the reflection that `Container` does on each class with code generated at deploy time, which OPcache keeps in shared memory.

## Writing plans

```php
$report = new Container($definitions)->writePlans('/var/lib/app/container.php', [
    'App\\Http\\',
    Checkout::class,
]);

$container = new Container($definitions, plans: '/var/lib/app/container.php');
```

- A root is a class name, or a namespace prefix that ends in a backslash.
- `writePlans()` walks the graph from each root and calls no factory. `verify()` runs the same walk and writes nothing.
- When a definition or a class root fails to resolve, `writePlans()` writes nothing and throws `InvalidContainer`, which lists every problem.
- Under a namespace root, `writePlans()` skips interfaces, enums, abstract classes, classes without a public constructor, and classes whose own constructor needs a built-in value with no default. Every other class must resolve, so point a namespace root at services, not at value objects.
- `PlanReport::$planned` lists the planned classes, and `PlanReport::$skipped` maps each skipped class to the reason.
- The plans build each planned service as the container does, with the same scopes, cycle checks, errors, and events.
- `writePlans()` replaces the file atomically, with mode `0644` narrowed by the umask.
- A definition passed to `new Container()` always wins. When it differs from the one `writePlans()` saw, the container builds that service without the plans.
- The container resolves a relative path against the current directory, never through `include_path`.

## Deploying

- Write the plans again on every deploy. A class missing from them falls back to reflection, but the plans don't notice a constructor that changed.
- `writePlans()` clears the file from OPcache only in its own process. PHP-FPM picks up the new file by its timestamp. When `opcache.validate_timestamps` is off, reload FPM.

## Trust checks

Every `new Container(plans: ...)` includes the plan file as PHP code, so the container first checks who could have written it. When a check fails, it runs nothing and throws `PlanFileNotReadable`, whose `$reason` names the file or directory at fault and the fix.

- The file and its directory must belong to the user PHP runs as, or to root. Neither may be writable by its group or by other users.
- Every directory that holds a symbolic link on the path, such as a release's `current` link, must pass the same check. The container refuses a path through more than 40 links.
- Every other directory on the path, before and after following links, must belong to the user PHP runs as or to root. Its group or other users may write to it only when it is sticky, as `/tmp` usually is. Below a sticky directory, the next entry on the path must belong to the user PHP runs as or to root.
- The container refuses a path that holds a NUL byte.
- Windows skips the ownership and mode checks.

The checks read owners and mode bits, not access control lists. On Linux, a POSIX ACL that grants write access shows in the group bits, so the checks catch it. On macOS, they miss an ACL added with `chmod +a`, so don't keep plans below a directory that has one.

When one user deploys and PHP-FPM runs as another, even in the same group, do one of these:

- Write the plans as the FPM user: `sudo -u www-data php bin/deploy.php`.
- Write them as root.
- `chown` the file and its directory to the FPM user or root afterward.

Every directory on the path must pass too, so keep the plans in a directory such as `/var/lib/app`, not in a tree such as `/home/deploy/app`.

## Plans as an autoloaded class

The trust checks run on every request. Plans written as a class of your own skip them, and `opcache.preload` can load the class before the first request. Pass `writePlans()` a path where Composer's autoloader finds the class and, as the third argument, the class name. Then name the class in `plansClass`:

```php
new Container($definitions)->writePlans(__DIR__ . '/src/ContainerPlans.php', ['App\\'], 'App\\ContainerPlans');

$container = new Container($definitions, plansClass: App\ContainerPlans::class);
```

The container doesn't check a plans class. As with `vendor/` and the rest of your code, anyone who can write its file can run code in the app. Use a plans class when the code directory is read-only for the user PHP runs as. Keep the plan file when plans live in a writable directory such as `var/`.

- Leave the generated file out of static analysis and code style checks: it calls the container's internal classes.
- Load it only through the autoloader or preloading, never with `plans:`.
- Passing both `plans` and `plansClass`, or a `plansClass` that can't be loaded or that `writePlans()` didn't write, throws `PlanFileNotReadable`. A third argument that isn't a class name throws `PlanFileNotWritable`.
