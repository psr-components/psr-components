[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Client.php`

# `packages/dns/src/Internal/Client.php`

**100.0%** of lines covered: 92 of 92.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/dns/src/Internal/Client.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
     14         use PsrComponents\Async\Exceptions\PeerUnreachable;
     15         use PsrComponents\Async\Net\Udp;
     16         use PsrComponents\Dns\Exceptions\LookupFailed;
     17         use PsrComponents\Dns\Exceptions\LookupTimedOut;
     18         use PsrComponents\Dns\Exceptions\ResolverClosed;
     19
     20         /** @internal */
     21         final class Client
     22         {
     23             private const float ASIDE = 30.0;
     24
     25             private bool $closed = false;
     26
     27             private int $lookups = 0;
     28
     29             /** @var array<string, float> */
     30             private array $silent = [];
     31
     32             private readonly Condition $closing;
     33
     34             private readonly Streams $streams;
     35
     36             /** @param Closure(): Config $config */
+    37   419x      public function __construct(private readonly Closure $config, private readonly ClockInterface $clock, private readonly Reports $reports)
     38             {
+    39   419x          $this->closing = new Condition();
+    40   419x          $this->streams = new Streams($clock);
     41             }
     42
+    43   324x      public function ask(string $name, int $type, Trace $trace): Reply
     44             {
+    45   324x          if ($this->closed) {
+    46     2x              throw new ResolverClosed();
     47                 }
     48
+    49   322x          $began = hrtime(true);
+    50   322x          $config = ($this->config)();
+    51   322x          $servers = $this->order($config);
+    52   322x          $server = '';
+    53   322x          $silent = true;
     54
+    55   322x          for ($attempt = 0; $attempt < $config->attempts; ++$attempt) {
+    56   322x              foreach ($servers as [$address, $port]) {
+    57   322x                  $server = self::label($address, $port);
     58
     59                         try {
+    60   322x                      $outcome = $this->attempt($address, $port, $name, $type, hrtime(true) + (int) ($config->timeout * 1_000_000_000.0));
+    61    69x                  } catch (PeerUnreachable) {
+    62    24x                      $outcome = Trace::UNREACHABLE;
+    63    24x                      $this->aside($server, 'could not be reached');
+    64    45x                  } catch (ConnectFailed|InvalidOption) {
+    65     6x                      $outcome = Trace::UNREACHABLE;
+    66    39x                  } catch (Lost) {
+    67     2x                      $outcome = Trace::LOST;
+    68    37x                  } catch (DescriptorLimit) {
+    69     3x                      $outcome = Trace::DESCRIPTORS;
+    70    34x                  } catch (Cancelled $cancelled) {
+    71    24x                      $trace->add($server, Trace::CUT);
     72
+    73    24x                      throw $cancelled;
     74                         }
     75
+    76   300x                  if ($outcome instanceof Message) {
+    77   232x                      return new Reply($server, (hrtime(true) - $began) / 1_000_000_000, $outcome);
     78                         }
     79
+    80   104x                  $trace->add($server, $outcome);
     81
+    82   104x                  if ($outcome === Trace::SILENT) {
+    83    24x                      $this->aside($server, 'did not answer');
     84                         } else {
+    85    88x                      $silent = false;
     86                         }
     87                     }
     88                 }
     89
+    90    84x          $tries = $trace->tries();
     91
+    92    84x          return new Reply($server, (hrtime(true) - $began) / 1_000_000_000, failure: $silent
+    93    16x              ? new LookupTimedOut($name, $type, (float) ($config->attempts * count($servers)) * $config->timeout, $tries)
+    94    84x              : new LookupFailed($name, $type, $tries));
     95             }
     96
+    97    25x      public function close(): void
     98             {
+    99    25x          $this->closed = true;
+   100    25x          $this->closing->wakeAll();
+   101    25x          $this->streams->close();
    102             }
    103
    104             /** @return list<array{string, int}> */
+   105   322x      private function order(Config $config): array
    106             {
+   107   322x          $servers = $config->servers;
    108
+   109   322x          if ($config->rotate) {
+   110     2x              $start = $this->lookups++ % count($servers);
+   111     2x              $servers = [...array_slice($servers, $start), ...array_slice($servers, 0, $start)];
    112                 }
    113
+   114   322x          if ($this->silent === []) {
+   115   322x              return $servers;
    116                 }
    117
+   118    14x          $now = (float) $this->clock->now()->format('U.u');
+   119    14x          $this->silent = array_filter($this->silent, static fn(float $since): bool => $now - $since < self::ASIDE);
+   120    14x          $asked = [];
+   121    14x          $aside = [];
    122
+   123    14x          foreach ($servers as $server) {
+   124    14x              if (isset($this->silent[self::label(...$server)])) {
+   125    14x                  $aside[] = $server;
    126                     } else {
+   127     6x                  $asked[] = $server;
    128                     }
    129                 }
    130
+   131    14x          return [...$asked, ...$aside];
    132             }
    133
+   134    42x      private function aside(string $server, string $why): void
    135             {
+   136    42x          $now = (float) $this->clock->now()->format('U.u');
+   137    42x          $since = $this->silent[$server] ?? null;
+   138    42x          $this->silent[$server] = $now;
    139
+   140    42x          if ($since === null || $now - $since >= self::ASIDE) {
+   141    42x              $this->reports->warning("The name server {server} {$why} and is asked after the others for {seconds} seconds.", ['server' => $server, 'seconds' => 30]);
    142                 }
    143             }
    144
+   145   322x      private function attempt(string $address, int $port, string $name, int $type, int $until): Message|string
    146             {
+   147   322x          $udp = Udp::connect($address, $port);
    148
    149                 try {
+   150   318x              for ($edns = true; ; $edns = false) {
+   151   318x                  $id = random_int(0, 65_535);
+   152   318x                  $query = Encoder::query($id, $name, $type, $edns);
+   153   318x                  $udp->send($query, null, self::left($until));
    154
    155                         do {
+   156   318x                      $left = self::left($until);
+   157   318x                      $bytes = $this->closed ? null : $udp->receive(65_535, $left, $this->closing);
+   158   301x                      $flags = $bytes === null ? null : self::flags($bytes, $id, $name, $type);
+   159   301x                  } while ($bytes !== null && $flags === null && $left > 0.0);
    160
+   161   301x                  if ($this->closed) {
+   162     8x                      throw new ResolverClosed();
    163                         }
    164
+   165   293x                  if ($bytes === null || $flags === null) {
+   166    22x                      return Trace::SILENT;
    167                         }
    168
+   169   275x                  if (($flags & 0x0200) !== 0) {
+   170    39x                      $bytes = $this->streams->exchange($address, $port, $id, $query, $until);
    171
+   172    37x                      if ($bytes === null) {
+   173     2x                          return Trace::SILENT;
    174                             }
    175
+   176    37x                      if (self::flags($bytes, $id, $name, $type) === null) {
+   177     8x                          return Trace::MALFORMED;
    178                             }
    179                         }
    180
    181                         try {
+   182   265x                      $message = Decoder::message($bytes);
+   183     6x                  } catch (Malformed) {
+   184     6x                      return Trace::MALFORMED;
    185                         }
    186
+   187   261x                  if ($message->rcode !== 1 || !$edns) {
+   188   261x                      return match ($message->rcode) {
+   189   232x                          0, 3 => $message,
+   190     2x                          1 => Trace::FORMAT,
+   191    31x                          2 => Trace::FAILURE,
+   192     8x                          5 => Trace::REFUSED,
+   193   261x                          default => 'response code ' . $message->rcode,
    194                             };
    195                         }
    196                     }
    197                 } finally {
+   198   318x              $udp->close();
    199                 }
    200             }
    201
+   202   279x      private static function flags(string $bytes, int $id, string $name, int $type): ?int
    203             {
+   204   279x          $peek = Decoder::peek($bytes);
    205
+   206   279x          return $peek !== null && ($peek[1] & 0x8000) !== 0 && $peek[0] === $id && $peek[3] === $type && Names::same($peek[2], $name) ? $peek[1] : null;
    207             }
    208
+   209   322x      private static function label(string $address, int $port): string
    210             {
+   211   322x          return str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";
    212             }
    213
+   214   318x      private static function left(int $until): float
    215             {
+   216   318x          return max(0, $until - hrtime(true)) / 1_000_000_000;
    217             }
    218         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
