[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Questions.php`

# `packages/dns/src/Internal/Questions.php`

**100.0%** of lines covered: 95 of 95.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Questions.php) at `7d2aeea`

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
      7         use PsrComponents\Async\Condition;
      8         use PsrComponents\Async\Semaphore;
      9         use PsrComponents\Dns\Exceptions\LookupFailed;
     10         use PsrComponents\Dns\Exceptions\ResolverClosed;
     11         use PsrComponents\Dns\Record\Cname;
     12         use PsrComponents\Dns\RecordInterface;
     13         use PsrComponents\Dns\Source;
     14
     15         /** @internal */
     16         final class Questions
     17         {
     18             private const int STEPS = 8;
     19
     20             private bool $closed = false;
     21
     22             private readonly Semaphore $permits;
     23
     24             /** @var array<string, Condition> */
     25             private array $flights = [];
     26
     27             /** @var array<int, Trace> */
     28             private array $traces = [];
     29
     30             /** @var array<int, int> */
     31             private array $tasks = [];
     32
     33             /** @var array<int, bool> */
     34             private array $led = [];
     35
     36             /** @var array<int, Outcome> */
     37             private array $outcomes = [];
     38
+    39   322x      public function __construct(private readonly Client $client, private readonly Reports $reports, int $limit = 32, private readonly ?Cache $cache = null)
     40             {
+    41   322x          $this->permits = new Semaphore($limit);
     42             }
     43
+    44   231x      public function ask(string $name, int $type, Trace $trace): Outcome
     45             {
+    46   231x          $cached = $this->closed ? null : $this->cache?->get($name, $type);
     47
+    48   231x          if ($cached instanceof Outcome) {
+    49    40x              $this->reports->question($cached);
     50
+    51    40x              return $cached;
     52                 }
     53
+    54   231x          $key = $type . ' ' . strtolower($name);
+    55   231x          $flight = $this->flights[$key] ??= $this->start();
+    56   231x          $line = spl_object_id($flight);
+    57   231x          ++$this->tasks[$line];
+    58   231x          $trace->link($this->traces[$line]);
     59
     60                 try {
+    61   231x              while (true) {
+    62   231x                  $outcome = $this->outcomes[$line] ?? null;
     63
+    64   231x                  if ($outcome instanceof Outcome) {
+    65    12x                      return $outcome;
     66                         }
     67
+    68   231x                  if ($this->closed) {
+    69     8x                      throw new ResolverClosed();
     70                         }
     71
+    72   227x                  if (!$this->led[$line]) {
+    73   227x                      return $this->lead($key, $flight, $name, $type);
     74                         }
     75
+    76    20x                  $flight->wait();
     77                     }
     78                 } finally {
+    79   231x              $this->leave($key, $flight);
     80                 }
     81             }
     82
+    83    19x      public function close(): void
     84             {
+    85    19x          $this->closed = true;
+    86    19x          $this->client->close();
     87
+    88    19x          foreach ($this->flights as $flight) {
+    89     6x              $flight->wakeAll();
     90                 }
     91             }
     92
+    93   231x      private function start(): Condition
     94             {
+    95   231x          $flight = new Condition();
+    96   231x          $line = spl_object_id($flight);
+    97   231x          $this->traces[$line] = new Trace();
+    98   231x          $this->tasks[$line] = 0;
+    99   231x          $this->led[$line] = false;
    100
+   101   231x          return $flight;
    102             }
    103
+   104   227x      private function lead(string $key, Condition $flight, string $name, int $type): Outcome
    105             {
+   106   227x          $line = spl_object_id($flight);
+   107   227x          $this->led[$line] = true;
+   108   227x          $outcome = null;
    109
    110                 try {
+   111   227x              $outcome = $this->follow($name, $type, $this->traces[$line]);
    112                 } finally {
+   113   227x              if (!$outcome instanceof Outcome) {
+   114    28x                  $this->led[$line] = false;
    115                     }
    116                 }
    117
+   118   211x          $this->outcomes[$line] = $outcome;
+   119   211x          unset($this->flights[$key]);
+   120   211x          $flight->wakeAll();
+   121   211x          $this->cache?->put($outcome);
+   122   207x          $this->reports->question($outcome);
    123
+   124   205x          return $outcome;
    125             }
    126
+   127   231x      private function leave(string $key, Condition $flight): void
    128             {
+   129   231x          $line = spl_object_id($flight);
    130
+   131   231x          if (--$this->tasks[$line] > 0) {
+   132    20x              if (!$this->led[$line] && !isset($this->outcomes[$line])) {
+   133     8x                  $flight->wake();
    134                     }
    135
+   136    20x              return;
    137                 }
    138
+   139   231x          if (($this->flights[$key] ?? null) === $flight) {
+   140    30x              unset($this->flights[$key]);
    141                 }
    142
+   143   231x          unset($this->traces[$line], $this->tasks[$line], $this->led[$line], $this->outcomes[$line]);
    144             }
    145
+   146   227x      private function follow(string $name, int $type, Trace $trace): Outcome
    147             {
+   148   227x          $asked = $name;
+   149   227x          $seen = [strtolower($name) => true];
+   150   227x          $steps = 0;
+   151   227x          $chain = [];
    152
+   153   227x          while (true) {
+   154   227x              $reply = $this->permits->hold(fn(): Reply => $this->client->ask($asked, $type, $trace));
+   155   211x              $message = $reply->message;
    156
+   157   211x              if (!$message instanceof Message) {
+   158    35x                  return new Outcome($name, $type, Source::Server, $reply->server, $reply->seconds, failure: $reply->failure, ttl: Lifetime::of(null, $reply->failure, []));
    159                     }
    160
+   161   186x              if ($type === 5 || $type === 255) {
+   162     8x                  $records = self::owned($message->answers, $asked, $type === 5 ? 5 : null);
+   163     8x                  $ttl = Lifetime::of($message, null, $records);
    164
+   165     8x                  return new Outcome($name, $type, Source::Server, $reply->server, $reply->seconds, self::capped($records, $ttl), $message->rcode !== 3, ttl: $ttl);
    166                     }
    167
+   168   178x              $at = $asked;
+   169   178x              $records = self::owned($message->answers, $at, $type);
    170
+   171   178x              while ($records === [] && ($alias = self::alias($message->answers, $at)) instanceof Cname) {
+   172    32x                  if (++$steps > self::STEPS) {
+   173     4x                      return self::failed($name, $type, $reply->server, $reply->seconds, $trace, Trace::CHAIN);
    174                         }
    175
+   176    32x                  $at = $alias->target;
    177
+   178    32x                  if (isset($seen[strtolower($at)])) {
+   179     4x                      return self::failed($name, $type, $reply->server, $reply->seconds, $trace, Trace::LOOP);
    180                         }
    181
+   182    30x                  $seen[strtolower($at)] = true;
+   183    30x                  $chain[] = $alias;
+   184    30x                  $records = self::owned($message->answers, $at, $type);
    185                     }
    186
+   187   174x              if ($records !== [] || $at === $asked || $message->rcode !== 0 || self::zone($message->authority, $at)) {
+   188   168x                  $ttl = Lifetime::of($message, null, [...$chain, ...$records]);
    189
+   190   168x                  return new Outcome($name, $type, Source::Server, $reply->server, $reply->seconds, self::capped($records, $ttl), $message->rcode !== 3, ttl: $ttl);
    191                     }
    192
+   193    14x              $asked = $at;
    194                 }
    195             }
    196
    197             /**
    198              * @param list<RecordInterface> $answers
    199              * @return list<RecordInterface>
    200              */
+   201   186x      private static function owned(array $answers, string $name, ?int $type): array
    202             {
+   203   186x          $owned = [];
    204
+   205   186x          foreach ($answers as $record) {
+   206   152x              if (($type === null || $record->type === $type) && Names::same($record->name, $name)) {
+   207   132x                  $owned[] = $record;
    208                     }
    209                 }
    210
+   211   186x          return $owned;
    212             }
    213
    214             /**
    215              * @param list<RecordInterface> $records
    216              * @return list<RecordInterface>
    217              */
+   218   176x      private static function capped(array $records, int $ttl): array
    219             {
+   220   176x          foreach ($records as $at => $record) {
+   221   132x              if ($record->ttl > $ttl) {
+   222    10x                  $records[$at] = Records::from($record->name, $record->type, $ttl, $record->data);
    223                     }
    224                 }
    225
+   226   176x          return $records;
    227             }
    228
    229             /** @param list<RecordInterface> $answers */
+   230    76x      private static function alias(array $answers, string $name): ?Cname
    231             {
+   232    76x          foreach ($answers as $record) {
+   233    32x              if ($record instanceof Cname && Names::same($record->name, $name)) {
+   234    32x                  return $record;
    235                     }
    236                 }
    237
+   238    66x          return null;
    239             }
    240
    241             /** @param list<RecordInterface> $authority */
+   242    20x      private static function zone(array $authority, string $name): bool
    243             {
+   244    20x          return array_any($authority, static fn(RecordInterface $record): bool => $record->type === 6 && ($record->name === '.' || Names::same($record->name, $name) || str_ends_with(strtolower($name), '.' . strtolower($record->name))));
    245             }
    246
+   247     8x      private static function failed(string $name, int $type, string $server, float $seconds, Trace $trace, string $outcome): Outcome
    248             {
+   249     8x          $trace->add($server, $outcome);
+   250     8x          $failure = new LookupFailed($name, $type, $trace->tries());
    251
+   252     8x          return new Outcome($name, $type, Source::Server, $server, $seconds, failure: $failure, ttl: Lifetime::of(null, $failure, []));
    253             }
    254         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
