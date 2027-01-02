[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [dns](../README.md) / [src](README.md) / `Resolver.php`

# `packages/dns/src/Resolver.php`

**100.0%** of lines covered: 95 of 95.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/dns/src/Resolver.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | added | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Dns;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\Clock\ClockInterface;
     10         use Psr\EventDispatcher\EventDispatcherInterface;
     11         use Psr\Log\LoggerInterface;
     12         use Psr\SimpleCache\CacheInterface;
     13         use PsrComponents\Async\Exceptions\TimedOut;
     14         use PsrComponents\Async\Scope;
     15         use PsrComponents\Clock\SystemClock;
     16         use PsrComponents\Dns\Exceptions\InvalidOption;
     17         use PsrComponents\Dns\Exceptions\LookupTimedOut;
     18         use PsrComponents\Dns\Exceptions\NameNotFound;
     19         use PsrComponents\Dns\Exceptions\ResolverClosed;
     20         use PsrComponents\Dns\Exceptions\SystemUnsupported;
     21         use PsrComponents\Dns\Internal\Arpa;
     22         use PsrComponents\Dns\Internal\Backend;
     23         use PsrComponents\Dns\Internal\Cache;
     24         use PsrComponents\Dns\Internal\Client;
     25         use PsrComponents\Dns\Internal\Config;
     26         use PsrComponents\Dns\Internal\Hosts;
     27         use PsrComponents\Dns\Internal\Mdns;
     28         use PsrComponents\Dns\Internal\Names;
     29         use PsrComponents\Dns\Internal\Order;
     30         use PsrComponents\Dns\Internal\Platform;
     31         use PsrComponents\Dns\Internal\Questions;
     32         use PsrComponents\Dns\Internal\Reports;
     33         use PsrComponents\Dns\Internal\ResolvConf;
     34         use PsrComponents\Dns\Internal\Resolved;
     35         use PsrComponents\Dns\Internal\Stub;
     36         use PsrComponents\Dns\Internal\System;
     37         use PsrComponents\Dns\Internal\Trace;
     38         use PsrComponents\Dns\Internal\Watched;
     39         use PsrComponents\Dns\Record\A;
     40         use PsrComponents\Dns\Record\Aaaa;
     41         use PsrComponents\Dns\Record\Ptr;
     42         use ReflectionClass;
     43         use Throwable;
     44
     45         final class Resolver implements ResolverInterface
     46         {
     47             private const int FAMILY = 64;
     48
     49             private bool $closed = false;
     50
     51             private Backend $backend;
     52
     53             private Order $order;
     54
     55             /**
     56              * @param array<mixed> $servers
     57              * @param array<mixed> $search
     58              */
+    59   192x      public function __construct(
     60                 array $servers,
     61                 array $search = [],
     62                 int $ndots = 1,
     63                 bool $hosts = true,
     64                 float|int $serverTimeout = 5,
     65                 int $attempts = 2,
     66                 bool $rotate = false,
     67                 ?CacheInterface $cache = null,
     68                 ?ClockInterface $clock = null,
     69                 ?LoggerInterface $logger = null,
     70                 ?EventDispatcherInterface $events = null,
     71             ) {
+    72   192x          $config = Config::of($servers, $search, $ndots, $serverTimeout, $attempts, $rotate);
+    73   182x          $clock ??= new SystemClock();
+    74   182x          $listed = $hosts ? new Watched(Platform::current()->hosts, $clock, Hosts::parse(...)) : null;
     75
+    76   182x          $this->initialise(self::stub(static fn(): Config => $config, $listed, $cache, $clock, new Reports($logger, $events)), $clock);
     77             }
     78
+    79    92x      public static function system(
     80                 float|int|null $serverTimeout = null,
     81                 ?int $attempts = null,
     82                 ?CacheInterface $cache = null,
     83                 ?ClockInterface $clock = null,
     84                 ?LoggerInterface $logger = null,
     85                 ?EventDispatcherInterface $events = null,
     86             ): self {
+    87    67x          Config::bounded($serverTimeout, $attempts);
+    88    61x          $platform = Platform::current();
     89
+    90    61x          if ($platform->family === 'Windows') {
+    91     1x              throw new SystemUnsupported($platform->family);
     92                 }
     93
+    94    60x          $clock ??= new SystemClock();
+    95    60x          $reports = new Reports($logger, $events);
+    96    60x          $settings = ResolvConf::watched($platform, $serverTimeout, $attempts, $clock)->get(...);
+    97    60x          $listed = new Watched($platform->hosts, $clock, Hosts::parse(...));
+    98    60x          $own = static fn(): Stub => self::stub($settings, $listed, $cache, $clock, $reports);
+    99    92x          $timeout = static fn(): float => $settings()->timeout;
+   100    60x          $backend = match (true) {
+   101    60x              $platform->family === 'Darwin' && file_exists($platform->mdns) => new System(new Mdns($platform->mdns, $timeout, $reports), $own, $clock, $reports),
+   102    41x              $platform->family === 'Linux' && file_exists($platform->resolved) => new System(new Resolved($platform->resolved, $timeout, $reports), $own, $clock, $reports),
+   103    14x              default => $own(),
    104                 };
+   105    60x          $resolver = new ReflectionClass(self::class)->newInstanceWithoutConstructor();
+   106    60x          $resolver->initialise($backend, $clock);
    107
+   108    60x          return $resolver;
    109             }
    110
    111             /** @return non-empty-list<string> */
    112             #[Override]
+   113   163x      public function resolve(string $name, float|int|null $timeout = null): array
    114             {
+   115   163x          $this->check($timeout);
    116
+   117   158x          $address = Config::canonical($name);
    118
+   119   158x          if ($address !== null) {
+   120    16x              return [$address];
    121                 }
    122
+   123   144x          $checked = Names::ascii($name);
    124
+   125   134x          if (self::onion($checked)) {
+   126     6x              throw new NameNotFound($checked);
    127                 }
    128
+   129   130x          $asked = $checked !== '.' && str_ends_with($name, '.') ? $checked . '.' : $checked;
    130
+   131   130x          return $this->bounded($timeout, $checked, 1, function (Trace $trace) use ($asked, $checked): array {
+   132   130x              [$four, $six] = $this->backend->addresses($asked, $trace);
+   133   118x              $v4 = [];
+   134   118x              $v6 = [];
    135
+   136   118x              foreach ([...$four->records, ...$six->records] as $record) {
+   137   100x                  if ($record instanceof A && \count($v4) < self::FAMILY) {
+   138    95x                      $v4[$record->address] = true;
+   139    74x                  } elseif ($record instanceof Aaaa && \count($v6) < self::FAMILY) {
+   140    74x                      $v6[$record->address] = true;
    141                         }
    142                     }
    143
+   144   118x              $ordered = $this->order->sort(array_map(strval(...), array_keys($v4 + $v6)));
    145
+   146   118x              if ($ordered === []) {
+   147    18x                  throw $four->failure ?? $six->failure ?? new NameNotFound($checked);
    148                     }
    149
+   150   100x              return $ordered;
+   151   130x          });
    152             }
    153
    154             /** @return list<RecordInterface> */
    155             #[Override]
+   156   114x      public function query(string $name, Type|int $type, float|int|null $timeout = null): array
    157             {
+   158   114x          $this->check($timeout);
+   159   111x          $number = $type instanceof Type ? $type->value : $type;
    160
+   161   111x          if ($number < 0 || $number > 65_535) {
+   162     4x              throw new InvalidOption('type', \sprintf('is %d, outside 0 to 65,535', $number));
    163                 }
    164
+   165   107x          $checked = Names::ascii($name);
    166
+   167   103x          if (self::onion($checked)) {
+   168     4x              return [];
    169                 }
    170
+   171    99x          return $this->bounded($timeout, $checked, $number, function (Trace $trace) use ($checked, $number): array {
+   172    99x              $outcome = $this->backend->records($checked, $number, $trace);
    173
+   174    93x              if ($outcome->failure instanceof Throwable) {
+   175    45x                  throw $outcome->failure;
    176                     }
    177
+   178    52x              return $outcome->records;
+   179    99x          });
    180             }
    181
    182             /** @return non-empty-list<string> */
+   183    31x      public function reverse(string $address, float|int|null $timeout = null): array
    184             {
+   185    31x          $this->check($timeout);
+   186    29x          Arpa::name($address);
    187
+   188    26x          return $this->bounded($timeout, $address, 12, function (Trace $trace) use ($address): array {
+   189    26x              $outcome = $this->backend->names($address, $trace);
    190
+   191    24x              if ($outcome->failure instanceof Throwable) {
+   192     2x                  throw $outcome->failure;
    193                     }
    194
+   195    22x              $names = [];
    196
+   197    22x              foreach ($outcome->records as $record) {
+   198    20x                  if ($record instanceof Ptr && Names::valid($record->host) && !\in_array($record->host, $names, true)) {
+   199    20x                      $names[] = $record->host;
    200                         }
    201                     }
    202
+   203    22x              if ($names === []) {
+   204     4x                  throw new NameNotFound($address);
    205                     }
    206
+   207    20x              return $names;
+   208    26x          });
    209             }
    210
+   211    11x      public function close(): void
    212             {
+   213    11x          $this->closed = true;
+   214    11x          $this->backend->close();
    215             }
    216
    217             /**
    218              * @param Closure(): Config $settings
    219              * @param Watched<Hosts>|null $listed
    220              */
+   221   206x      private static function stub(Closure $settings, ?Watched $listed, ?CacheInterface $cache, ClockInterface $clock, Reports $reports): Stub
    222             {
+   223   206x          $questions = new Questions(new Client($settings, $clock, $reports), $reports, cache: new Cache($settings, $clock, $cache));
    224
+   225   206x          return new Stub($settings, $listed instanceof Watched ? $listed->get(...) : null, $questions, $reports);
    226             }
    227
+   228   242x      private function initialise(Backend $backend, ClockInterface $clock): void
    229             {
+   230   242x          $this->backend = $backend;
+   231   242x          $this->order = new Order($clock);
    232             }
    233
+   234   267x      private function check(float|int|null $timeout): void
    235             {
+   236   267x          if ($this->closed) {
+   237     9x              throw new ResolverClosed();
    238                 }
    239
+   240   262x          if ($timeout !== null && (!is_finite($timeout) || $timeout <= 0 || $timeout > 86_400)) {
+   241     5x              throw new InvalidOption('timeout', 'is not a finite number of seconds above 0 and at most 86400');
    242                 }
    243             }
    244
    245             /**
    246              * @template T
    247              * @param Closure(Trace): T $lookup
    248              * @return T
    249              */
+   250   216x      private function bounded(float|int|null $timeout, string $name, int $type, Closure $lookup): mixed
    251             {
+   252   216x          $trace = new Trace();
    253
+   254   216x          if ($timeout === null) {
+   255   204x              return $lookup($trace);
    256                 }
    257
    258                 try {
+   259    14x              $held = Scope::open(static function () use ($lookup, $trace): array {
    260                         try {
+   261    14x                      return [$lookup($trace), null];
+   262    12x                  } catch (TimedOut $timedOut) {
+   263     2x                      return [null, $timedOut];
    264                         }
+   265    14x              }, timeout: $timeout);
+   266    10x          } catch (TimedOut) {
+   267     6x              throw new LookupTimedOut($name, $type, (float) $timeout, $trace->tries());
    268                 }
    269
+   270     4x          if ($held[1] instanceof TimedOut) {
+   271     2x              throw $held[1];
    272                 }
    273
+   274     2x          return $held[0];
    275             }
    276
+   277   212x      private static function onion(string $name): bool
    278             {
+   279   212x          $lower = strtolower($name);
    280
+   281   212x          return $lower === 'onion' || str_ends_with($lower, '.onion');
    282             }
    283         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
