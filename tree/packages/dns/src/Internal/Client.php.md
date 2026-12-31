[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Client.php`

# `packages/dns/src/Internal/Client.php`

**100.0%** of lines covered: 89 of 89.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Client.php) at `7d2aeea`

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
      8         use Psr\Clock\ClockInterface;
      9         use PsrComponents\Async\Condition;
     10         use PsrComponents\Async\Exceptions\Cancelled;
     11         use PsrComponents\Async\Exceptions\ConnectFailed;
     12         use PsrComponents\Async\Exceptions\DescriptorLimit;
     13         use PsrComponents\Async\Exceptions\InvalidOption;
     14         use PsrComponents\Async\Net\Udp;
     15         use PsrComponents\Dns\Exceptions\LookupFailed;
     16         use PsrComponents\Dns\Exceptions\LookupTimedOut;
     17         use PsrComponents\Dns\Exceptions\ResolverClosed;
     18
     19         /** @internal */
     20         final class Client
     21         {
     22             private const float ASIDE = 30.0;
     23
     24             private bool $closed = false;
     25
     26             private int $lookups = 0;
     27
     28             /** @var array<string, float> */
     29             private array $silent = [];
     30
     31             private readonly Condition $closing;
     32
     33             private readonly Streams $streams;
     34
     35             /** @param Closure(): Config $config */
+    36   397x      public function __construct(private readonly Closure $config, private readonly ClockInterface $clock, private readonly Reports $reports)
     37             {
+    38   397x          $this->closing = new Condition();
+    39   397x          $this->streams = new Streams($clock);
     40             }
     41
+    42   302x      public function ask(string $name, int $type, Trace $trace): Reply
     43             {
+    44   302x          if ($this->closed) {
+    45     2x              throw new ResolverClosed();
     46                 }
     47
+    48   300x          $began = hrtime(true);
+    49   300x          $config = ($this->config)();
+    50   300x          $servers = $this->order($config);
+    51   300x          $server = '';
+    52   300x          $silent = true;
     53
+    54   300x          for ($attempt = 0; $attempt < $config->attempts; ++$attempt) {
+    55   300x              foreach ($servers as [$address, $port]) {
+    56   300x                  $server = self::label($address, $port);
     57
     58                         try {
+    59   300x                      $outcome = $this->attempt($address, $port, $name, $type, hrtime(true) + (int) ($config->timeout * 1_000_000_000.0));
+    60    47x                  } catch (ConnectFailed|InvalidOption) {
+    61     8x                      $outcome = Trace::UNREACHABLE;
+    62    39x                  } catch (Lost) {
+    63     2x                      $outcome = Trace::LOST;
+    64    37x                  } catch (DescriptorLimit) {
+    65     3x                      $outcome = Trace::DESCRIPTORS;
+    66    34x                  } catch (Cancelled $cancelled) {
+    67    24x                      $trace->add($server, Trace::CUT);
     68
+    69    24x                      throw $cancelled;
     70                         }
     71
+    72   278x                  if ($outcome instanceof Message) {
+    73   224x                      return new Reply($server, (hrtime(true) - $began) / 1_000_000_000, $outcome);
     74                         }
     75
+    76    82x                  $trace->add($server, $outcome);
     77
+    78    82x                  if ($outcome === Trace::SILENT) {
+    79    18x                      $this->aside($server);
     80                         } else {
+    81    66x                      $silent = false;
     82                         }
     83                     }
     84                 }
     85
+    86    66x          $tries = $trace->tries();
     87
+    88    66x          return new Reply($server, (hrtime(true) - $began) / 1_000_000_000, failure: $silent
+    89    14x              ? new LookupTimedOut($name, $type, (float) ($config->attempts * count($servers)) * $config->timeout, $tries)
+    90    66x              : new LookupFailed($name, $type, $tries));
     91             }
     92
+    93    25x      public function close(): void
     94             {
+    95    25x          $this->closed = true;
+    96    25x          $this->closing->wakeAll();
+    97    25x          $this->streams->close();
     98             }
     99
    100             /** @return list<array{string, int}> */
+   101   300x      private function order(Config $config): array
    102             {
+   103   300x          $servers = $config->servers;
    104
+   105   300x          if ($config->rotate) {
+   106     2x              $start = $this->lookups++ % count($servers);
+   107     2x              $servers = [...array_slice($servers, $start), ...array_slice($servers, 0, $start)];
    108                 }
    109
+   110   300x          if ($this->silent === []) {
+   111   300x              return $servers;
    112                 }
    113
+   114     4x          $now = (float) $this->clock->now()->format('U.u');
+   115     4x          $this->silent = array_filter($this->silent, static fn(float $since): bool => $now - $since < self::ASIDE);
+   116     4x          $asked = [];
+   117     4x          $aside = [];
    118
+   119     4x          foreach ($servers as $server) {
+   120     4x              if (isset($this->silent[self::label(...$server)])) {
+   121     4x                  $aside[] = $server;
    122                     } else {
+   123     2x                  $asked[] = $server;
    124                     }
    125                 }
    126
+   127     4x          return [...$asked, ...$aside];
    128             }
    129
+   130    18x      private function aside(string $server): void
    131             {
+   132    18x          $now = (float) $this->clock->now()->format('U.u');
+   133    18x          $since = $this->silent[$server] ?? null;
+   134    18x          $this->silent[$server] = $now;
    135
+   136    18x          if ($since === null || $now - $since >= self::ASIDE) {
+   137    18x              $this->reports->warning('The name server {server} did not answer and is asked after the others for {seconds} seconds.', ['server' => $server, 'seconds' => 30]);
    138                 }
    139             }
    140
+   141   300x      private function attempt(string $address, int $port, string $name, int $type, int $until): Message|string
    142             {
+   143   300x          $udp = Udp::connect($address, $port);
    144
    145                 try {
+   146   296x              for ($edns = true; ; $edns = false) {
+   147   296x                  $id = random_int(0, 65_535);
+   148   296x                  $query = Encoder::query($id, $name, $type, $edns);
+   149   296x                  $udp->send($query, null, self::left($until));
    150
    151                         do {
+   152   296x                      $left = self::left($until);
+   153   296x                      $bytes = $this->closed ? null : $udp->receive(65_535, $left, $this->closing);
+   154   283x                      $flags = $bytes === null ? null : self::flags($bytes, $id, $name, $type);
+   155   283x                  } while ($bytes !== null && $flags === null && $left > 0.0);
    156
+   157   283x                  if ($this->closed) {
+   158     8x                      throw new ResolverClosed();
    159                         }
    160
+   161   275x                  if ($bytes === null || $flags === null) {
+   162    16x                      return Trace::SILENT;
    163                         }
    164
+   165   263x                  if (($flags & 0x0200) !== 0) {
+   166    39x                      $bytes = $this->streams->exchange($address, $port, $id, $query, $until);
    167
+   168    37x                      if ($bytes === null) {
+   169     2x                          return Trace::SILENT;
    170                             }
    171
+   172    37x                      if (self::flags($bytes, $id, $name, $type) === null) {
+   173     8x                          return Trace::MALFORMED;
    174                             }
    175                         }
    176
    177                         try {
+   178   253x                      $message = Decoder::message($bytes);
+   179     6x                  } catch (Malformed) {
+   180     6x                      return Trace::MALFORMED;
    181                         }
    182
+   183   249x                  if ($message->rcode !== 1 || !$edns) {
+   184   249x                      return match ($message->rcode) {
+   185   224x                          0, 3 => $message,
+   186     2x                          1 => Trace::FORMAT,
+   187    31x                          2 => Trace::FAILURE,
+   188     4x                          5 => Trace::REFUSED,
+   189   249x                          default => 'response code ' . $message->rcode,
    190                             };
    191                         }
    192                     }
    193                 } finally {
+   194   296x              $udp->close();
    195                 }
    196             }
    197
+   198   267x      private static function flags(string $bytes, int $id, string $name, int $type): ?int
    199             {
+   200   267x          $peek = Decoder::peek($bytes);
    201
+   202   267x          return $peek !== null && ($peek[1] & 0x8000) !== 0 && $peek[0] === $id && $peek[3] === $type && Names::same($peek[2], $name) ? $peek[1] : null;
    203             }
    204
+   205   300x      private static function label(string $address, int $port): string
    206             {
+   207   300x          return str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";
    208             }
    209
+   210   296x      private static function left(int $until): float
    211             {
+   212   296x          return max(0, $until - hrtime(true)) / 1_000_000_000;
    213             }
    214         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
