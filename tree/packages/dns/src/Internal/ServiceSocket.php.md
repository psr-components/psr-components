[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `ServiceSocket.php`

# `packages/dns/src/Internal/ServiceSocket.php`

**100.0%** of lines covered: 27 of 27.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/ServiceSocket.php) at `ffb040d`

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
      5         namespace PsrComponents\Dns\Internal;
      6
      7         use Closure;
      8         use PsrComponents\Async\Exceptions\Cancelled;
      9         use PsrComponents\Async\Exceptions\ConnectFailed;
     10         use PsrComponents\Async\Exceptions\ConnectionLost;
     11         use PsrComponents\Async\Exceptions\DescriptorLimit;
     12         use PsrComponents\Async\Exceptions\InvalidOption;
     13         use PsrComponents\Async\Exceptions\SocketClosed;
     14         use PsrComponents\Async\Exceptions\TimedOut;
     15         use PsrComponents\Async\Net\Connection;
     16         use PsrComponents\Async\Net\Unix;
     17         use PsrComponents\Async\Semaphore;
     18         use PsrComponents\Dns\Exceptions\ResolverClosed;
     19         use PsrComponents\Dns\Record\Aaaa;
     20         use PsrComponents\Dns\RecordInterface;
     21
     22         /** @internal */
     23         final class ServiceSocket
     24         {
     25             private bool $closed = false;
     26
     27             /** @var array<int, Connection> */
     28             private array $open = [];
     29
     30             private readonly Semaphore $permits;
     31
     32             /** @param Closure(): float $serverTimeout */
+    33   334x      public function __construct(private readonly string $service, private readonly string $path, private readonly Closure $serverTimeout, int $limit)
     34             {
+    35   334x          $this->permits = new Semaphore($limit);
     36             }
     37
     38             /**
     39              * @template T
     40              *
     41              * @param Closure(Connection, int): T $read
     42              *
     43              * @return array{T, float, float}
     44              */
+    45   333x      public function exchange(string $request, Closure $read, Trace $trace): array
     46             {
+    47   333x          return $this->permits->hold(fn(): array => $this->turn($request, $read, $trace));
     48             }
     49
+    50    14x      public function close(): void
     51             {
+    52    14x          $this->closed = true;
     53
+    54    14x          foreach ($this->open as $connection) {
+    55    10x              $connection->close();
     56                 }
     57
+    58    14x          $this->open = [];
     59             }
     60
+    61    84x      public static function zone(RecordInterface $record, int $index): RecordInterface
     62             {
+    63    84x          return $record instanceof Aaaa ? new Aaaa($record->name, 28, $record->ttl, $record->data, Config::zoned($record->data, $index)) : $record;
     64             }
     65
     66             /**
     67              * @template T
     68              *
     69              * @param Closure(Connection, int): T $read
     70              *
     71              * @return array{T, float, float}
     72              */
+    73   333x      private function turn(string $request, Closure $read, Trace $trace): array
     74             {
+    75   333x          if ($this->closed) {
+    76     8x              throw new ResolverClosed();
     77                 }
     78
+    79   333x          $began = hrtime(true);
+    80   333x          $seconds = ($this->serverTimeout)();
+    81   333x          $until = $began + (int) ($seconds * 1_000_000_000.0);
     82
     83                 try {
+    84   333x              $connection = Unix::connect($this->path, 0);
+    85   323x              $line = spl_object_id($connection);
+    86   323x              $this->open[$line] = $connection;
     87
     88                     try {
+    89   323x                  $connection->write($request, 0);
+    90   323x                  $result = $read($connection, $until);
     91                     } finally {
+    92   323x                  unset($this->open[$line]);
+    93   323x                  $connection->close();
     94                     }
+    95   148x          } catch (ConnectFailed|ConnectionLost|SocketClosed|DescriptorLimit|InvalidOption|TimedOut $failed) {
+    96    20x              if ($this->closed) {
+    97    10x                  throw new ResolverClosed();
     98                     }
     99
+   100    10x              throw new Unusable($this->service, \sprintf('its socket at %s failed: %s', Text::shown($this->path), Text::shown($failed->getMessage())));
+   101   128x          } catch (Cancelled $cancelled) {
+   102    96x              $trace->add($this->path, Trace::CUT);
    103
+   104    96x              throw $cancelled;
    105                 }
    106
+   107   269x          return [$result, $seconds, (hrtime(true) - $began) / 1_000_000_000];
    108             }
    109         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
