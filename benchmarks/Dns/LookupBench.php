<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Dns;

use Amp\Cache\NullCache;
use Amp\Dns\DnsConfig;
use Amp\Dns\DnsRecord;
use Amp\Dns\Rfc1035StubDnsResolver;
use Amp\Dns\StaticDnsConfigLoader;
use Amp\Future;
use Closure;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Scope;
use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\Type;
use React\Async;
use React\Dns\Model\Message;
use React\Dns\Resolver\Factory;
use React\Dns\Resolver\ResolverInterface;
use React\Promise;
use React\Promise\PromiseInterface;
use RuntimeException;

use function Amp\async;

#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
final class LookupBench
{
    private const int CONCURRENT = 500;

    private const string CACHED = 'example.com';

    private string $name = '';

    private string $server = '';

    private int $asked = 0;

    /** @var resource|null */
    private $process;

    private Rfc1035StubDnsResolver $amphp;

    private ResolverInterface $react;

    private ?Resolver $psr = null;

    public int $records = 0;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'amphp' => ['name' => 'amphp'];
        yield 'react' => ['name' => 'react'];
    }

    /** @return Generator<string, array{name: string}> */
    public function resolveImplementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'amphp' => ['name' => 'amphp'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        $this->name = $params['name'];

        if (PHP_OS_FAMILY === 'Linux') {
            self::pinToOneCpu();
        }

        $process = proc_open([PHP_BINARY, __DIR__ . '/server.php'], [1 => ['pipe', 'w']], $pipes);

        if ($process === false) {
            throw new RuntimeException('Cannot start the benchmark name server.');
        }

        $this->process = $process;
        $port = (int) fgets($pipes[1]);
        fclose($pipes[1]);

        if ($port === 0) {
            proc_terminate($process);
            proc_close($process);

            throw new RuntimeException('The benchmark name server did not say its port.');
        }

        $this->server = "127.0.0.1:{$port}";
    }

    public function openUncached(): void
    {
        match ($this->name) {
            'psr-components' => $this->psr = $this->psrResolver(),
            'amphp' => $this->amphp = new Rfc1035StubDnsResolver(new NullCache(), $this->amphpConfig()),
            'react' => $this->react = new Factory()->create($this->server),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    public function openCached(): void
    {
        match ($this->name) {
            'psr-components' => $this->psr = $this->psrResolver(),
            'amphp' => $this->amphp = new Rfc1035StubDnsResolver(null, $this->amphpConfig()),
            'react' => $this->react = new Factory()->createCached($this->server),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
        $this->lookUp(self::CACHED);
    }

    public function tearDown(): void
    {
        $this->psr?->close();
        $this->psr = null;

        if (\is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        $this->process = null;
    }

    #[BeforeMethods('openUncached')]
    #[ParamProviders('implementations')]
    #[Revs(200)]
    #[Iterations(10)]
    public function benchUncachedA(): void
    {
        $this->records = $this->lookUp($this->newName('n'));
    }

    #[BeforeMethods('openUncached')]
    #[ParamProviders('resolveImplementations')]
    #[Revs(200)]
    #[Iterations(10)]
    public function benchUncachedResolve(): void
    {
        $this->records = match ($this->name) {
            'psr-components' => \count($this->psr()->resolve($this->newName('r'))),
            'amphp' => \count($this->amphp->resolve($this->newName('r'))),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    #[BeforeMethods('openCached')]
    #[ParamProviders('implementations')]
    #[Revs(1000)]
    #[Iterations(10)]
    public function benchCached(): void
    {
        $this->records = $this->lookUp(self::CACHED);
    }

    #[BeforeMethods('openUncached')]
    #[ParamProviders('implementations')]
    #[Revs(1)]
    #[Iterations(10)]
    public function benchConcurrent500(): void
    {
        $names = [];

        for ($i = 0; $i < self::CONCURRENT; ++$i) {
            $names[] = $this->newName('n');
        }

        $this->records = match ($this->name) {
            'psr-components' => $this->psrConcurrent($names),
            'amphp' => $this->amphpConcurrent($names),
            'react' => $this->reactConcurrent($names),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    private function lookUp(string $name): int
    {
        return match ($this->name) {
            'psr-components' => \count($this->psr()->query($name, Type::A)),
            'amphp' => \count($this->amphp->query($name, DnsRecord::A)),
            'react' => self::reactCount($this->react->resolveAll($name, Message::TYPE_A)),
            default => throw new InvalidArgumentException("Unknown implementation \"{$this->name}\"."),
        };
    }

    /** @param list<string> $names */
    private function psrConcurrent(array $names): int
    {
        $resolver = $this->psr();

        return array_sum(Scope::all(array_map(static fn(string $name): Closure => static fn(): int => \count($resolver->query($name, Type::A)), $names)));
    }

    /** @param list<string> $names */
    private function amphpConcurrent(array $names): int
    {
        $resolver = $this->amphp;
        $futures = [];
        $count = 0;

        foreach ($names as $name) {
            $futures[] = async(static function () use ($resolver, $name, &$count): void {
                $count += \count($resolver->query($name, DnsRecord::A));
            });
        }

        Future\await($futures);

        return $count;
    }

    /** @param list<string> $names */
    private function reactConcurrent(array $names): int
    {
        $resolver = $this->react;
        $promises = [];

        foreach ($names as $name) {
            $promises[] = $resolver->resolveAll($name, Message::TYPE_A);
        }

        $count = 0;

        foreach (Async\await(Promise\all($promises)) as $found) {
            $count += \count($found);
        }

        return $count;
    }

    /** @param PromiseInterface<array<mixed>> $promise */
    private static function reactCount(PromiseInterface $promise): int
    {
        return \count(Async\await($promise));
    }

    private static function pinToOneCpu(): void
    {
        $status = @file_get_contents('/proc/self/status');

        if (!\is_string($status) || preg_match('/^Cpus_allowed_list:\s*([0-9,-]+)$/m', $status, $match) !== 1) {
            throw new RuntimeException('Cannot read the CPUs this process may run on from /proc/self/status; run the benchmark where /proc is mounted.');
        }

        $ranges = explode(',', $match[1]);
        $bounds = explode('-', end($ranges));
        $cpu = end($bounds);

        if (!ctype_digit($cpu)) {
            throw new RuntimeException("Cannot read the CPUs this process may run on from \"{$match[1]}\" in /proc/self/status.");
        }

        $process = @proc_open(['taskset', '-p', '-c', $cpu, (string) getmypid()], [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);

        if ($process === false) {
            throw new RuntimeException('Cannot start taskset to pin the benchmark to one CPU; install util-linux.');
        }

        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        $exit = proc_close($process);

        if ($exit !== 0) {
            throw new RuntimeException("taskset could not pin the benchmark to CPU {$cpu} (exit {$exit}: {$error}); install util-linux, or run the benchmark where it may set its own CPU affinity.");
        }
    }

    private function psrResolver(): Resolver
    {
        return new Resolver(servers: [$this->server], hosts: false);
    }

    private function psr(): Resolver
    {
        return $this->psr ?? throw new RuntimeException('The psr-components resolver was not opened.');
    }

    private function amphpConfig(): StaticDnsConfigLoader
    {
        return new StaticDnsConfigLoader(new DnsConfig([$this->server]));
    }

    private function newName(string $prefix): string
    {
        return $prefix . ++$this->asked . '.example.com';
    }
}
