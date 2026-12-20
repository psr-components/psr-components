<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Container;

use Closure;
use DI\ContainerBuilder as PhpDiBuilder;
use Generator;
use Illuminate\Container\Container as Illuminate;
use InvalidArgumentException;
use League\Container\Container as League;
use League\Container\ReflectionContainer;
use LogicException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use Psr\Container\ContainerInterface;
use PsrComponents\Benchmarks\Container\Graph\C49;
use PsrComponents\Benchmarks\Container\Graph\Request;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;
use PsrComponents\Container\Scoped;
use Symfony\Component\DependencyInjection\ContainerBuilder as SymfonyBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class ContainerBench
{
    private ContainerInterface $shared;

    /** @var Closure(): ContainerInterface */
    private Closure $fresh;

    /** @var Closure(): mixed */
    private Closure $request;

    private static ?string $directory = null;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        foreach (['psr-components', 'psr-components-plans', 'psr-components-plans-class', 'symfony', 'php-di', 'php-di-compiled', 'illuminate', 'league'] as $name) {
            yield $name => ['name' => $name];
        }
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $directory = self::directory();

        $this->fresh = match ($params['name']) {
            'psr-components' => static fn(): ContainerInterface => new Container([Request::class => new Scoped(new Autowire())]),
            'psr-components-plans' => self::planned($directory),
            'psr-components-plans-class' => self::plansClass($directory),
            'symfony' => self::symfony($directory),
            'php-di' => static fn(): ContainerInterface => new \DI\Container([Request::class => \DI\factory(static fn(C49 $graph): Request => new Request($graph))]),
            'php-di-compiled' => self::phpDi($directory),
            'illuminate' => self::illuminate(...),
            'league' => self::league(...),
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };

        $this->shared = ($this->fresh)();
        $this->shared->get(C49::class);
        $this->request = self::request($params['name'], $this->shared);
    }

    public function benchGetShared(): void
    {
        $this->shared->get(C49::class);
    }

    public function benchBuildGraph(): void
    {
        ($this->fresh)()->get(C49::class);
    }

    public function benchRequestScope(): void
    {
        ($this->request)();
    }

    private static function directory(): string
    {
        if (self::$directory !== null) {
            return self::$directory;
        }

        $directory = sys_get_temp_dir() . '/psr-components-bench-container-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o700, true);
        register_shutdown_function(static fn() => self::remove($directory));

        return self::$directory = $directory;
    }

    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        $entries = scandir($path);

        foreach ($entries === false ? [] : array_diff($entries, ['.', '..']) as $entry) {
            self::remove($path . '/' . $entry);
        }

        rmdir($path);
    }

    /** @return list<string> */
    private static function classes(): array
    {
        return array_map(static fn(int $i): string => 'PsrComponents\\Benchmarks\\Container\\Graph\\C' . $i, range(0, 49));
    }

    /** @return Closure(): ContainerInterface */
    private static function planned(string $directory): Closure
    {
        $definitions = [Request::class => new Scoped(new Autowire())];
        $path = $directory . '/app/current/var/cache/plans.php';

        if (!is_file($path)) {
            mkdir($directory . '/app/releases/1/var/cache', 0o755, true);
            symlink('releases/1', $directory . '/app/current');
            new Container($definitions)->writePlans($path, [C49::class]);
            touch($path, time() - 60);
        }

        return static fn(): ContainerInterface => new Container($definitions, $path);
    }

    /** @return Closure(): ContainerInterface */
    private static function plansClass(string $directory): Closure
    {
        $definitions = [Request::class => new Scoped(new Autowire())];
        $class = 'PsrComponents\\Benchmarks\\Container\\Compiled\\ContainerPlans';

        if (!class_exists($class)) {
            $path = $directory . '/ContainerPlans.php';
            new Container($definitions)->writePlans($path, [C49::class], $class);
            touch($path, time() - 60);
            require_once $path;
        }

        return static fn(): ContainerInterface => new Container($definitions, plansClass: $class);
    }

    /** @return Closure(): ContainerInterface */
    private static function symfony(string $directory): Closure
    {
        $class = 'PsrComponents\\Benchmarks\\Container\\Compiled\\SymfonyContainer';

        if (!class_exists($class)) {
            $builder = new SymfonyBuilder();

            foreach (self::classes() as $service) {
                $builder->register($service, $service)->setAutowired(true)->setPublic(true);
            }

            $builder->register(Request::class, Request::class)->setAutowired(true)->setPublic(true)->setShared(false);
            $builder->compile();
            $file = $directory . '/symfony.php';
            $code = new PhpDumper($builder)->dump(['class' => 'SymfonyContainer', 'namespace' => 'PsrComponents\\Benchmarks\\Container\\Compiled']);
            file_put_contents($file, \is_string($code) ? $code : throw new LogicException('The Symfony dumper returned more than one file.'));
            require_once $file;
        }

        return self::generated($class);
    }

    /** @return Closure(): ContainerInterface */
    private static function phpDi(string $directory): Closure
    {
        $class = 'PsrComponentsBenchPhpDiContainer';

        if (!class_exists($class)) {
            $builder = new PhpDiBuilder();
            $builder->addDefinitions([...array_fill_keys(self::classes(), \DI\autowire()), Request::class => \DI\factory(static fn(C49 $graph): Request => new Request($graph))]);
            $builder->enableCompilation($directory, $class);
            $builder->build();
        }

        return self::generated($class);
    }

    /** @return Closure(): ContainerInterface */
    private static function generated(string $class): Closure
    {
        return static function () use ($class): ContainerInterface {
            $container = new $class();

            return $container instanceof ContainerInterface ? $container : throw new LogicException("{$class} is not a PSR-11 container.");
        };
    }

    private static function illuminate(): ContainerInterface
    {
        $container = new Illuminate();

        foreach (self::classes() as $service) {
            $container->singleton($service);
        }

        $container->scoped(Request::class);

        return $container;
    }

    private static function league(): ContainerInterface
    {
        $container = new League();
        $container->delegate(new ReflectionContainer(true));
        $container->add(Request::class)->addArgument(C49::class);

        return $container;
    }

    /** @return Closure(): mixed */
    private static function request(string $name, ContainerInterface $container): Closure
    {
        return match (true) {
            $container instanceof Container => static fn(): mixed => $container->scope()->get(Request::class),
            $container instanceof Illuminate => static function () use ($container): mixed {
                $container->forgetScopedInstances();

                return $container->make(Request::class);
            },
            $container instanceof \DI\Container => static fn(): mixed => $container->make(Request::class),
            default => static fn(): mixed => $container->get(Request::class),
        };
    }
}
