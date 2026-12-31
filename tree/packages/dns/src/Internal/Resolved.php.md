[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Resolved.php`

# `packages/dns/src/Internal/Resolved.php`

**100.0%** of lines covered: 125 of 125.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Resolved.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
      8         use Override;
      9         use PsrComponents\Async\Net\Connection;
     10         use PsrComponents\Dns\Exceptions\LookupFailed;
     11         use PsrComponents\Dns\Exceptions\LookupTimedOut;
     12         use PsrComponents\Dns\Record\A;
     13         use PsrComponents\Dns\Record\Aaaa;
     14         use PsrComponents\Dns\Record\Ptr;
     15         use PsrComponents\Dns\RecordInterface;
     16         use PsrComponents\Dns\Source;
     17         use Throwable;
     18
     19         /** @internal */
     20         final readonly class Resolved implements Backend
     21         {
     22             private const string SERVICE = 'systemd-resolved';
     23
     24             private const string INTERFACE = 'io.systemd.Resolve.';
     25
     26             private const int LONGEST = 1_048_576;
     27
     28             private const int DEPTH = 16;
     29
     30             private const int ENTRIES = 4_096;
     31
     32             private const int SHOWN = 200;
     33
     34             private ServiceSocket $socket;
     35
     36             /** @param Closure(): float $serverTimeout */
+    37   217x      public function __construct(private string $path, Closure $serverTimeout, private Reports $reports, int $limit = 32)
     38             {
+    39   217x          $this->socket = new ServiceSocket(self::SERVICE, $path, $serverTimeout, $limit);
     40             }
     41
     42             #[Override]
+    43   178x      public function addresses(string $name, Trace $trace): array
     44             {
+    45   178x          $bare = self::bare($name);
     46
+    47   178x          return Families::ask(
+    48   178x              fn(): Outcome|Throwable => $this->family($name, $bare, 1, $trace),
+    49   178x              fn(): Outcome|Throwable => $this->family($name, $bare, 28, $trace),
+    50   178x          );
     51             }
     52
     53             #[Override]
+    54    96x      public function records(string $name, int $type, Trace $trace): Outcome
     55             {
+    56    96x          return $this->call('ResolveRecord', ['name' => $name, 'type' => $type], self::bare($name), $type, $trace);
     57             }
     58
     59             #[Override]
+    60    32x      public function names(string $address, Trace $trace): Outcome
     61             {
+    62    32x          $arpa = Arpa::name($address);
+    63    32x          $packed = (string) Config::packed($address);
+    64    32x          $bytes = \strlen($packed) === 4 ? $packed : substr($packed, 0, 16);
     65
+    66    32x          return $this->call('ResolveAddress', ['family' => \strlen($bytes) === 4 ? 2 : 10, 'address' => array_map(\ord(...), str_split($bytes))], $arpa, 12, $trace);
     67             }
     68
     69             #[Override]
+    70     4x      public function close(): void
     71             {
+    72     4x          $this->socket->close();
     73             }
     74
+    75   178x      private function family(string $name, string $bare, int $type, Trace $trace): Outcome|Throwable
     76             {
     77                 try {
+    78   178x              return $this->call('ResolveHostname', ['name' => $name, 'family' => $type === 1 ? 2 : 10], $bare, $type, $trace);
+    79   106x          } catch (Throwable $thrown) {
+    80   106x              return $thrown;
     81                 }
     82             }
     83
     84             /** @param array<string, string|int|list<int>> $parameters */
+    85   244x      private function call(string $method, array $parameters, string $name, int $type, Trace $caller): Outcome
     86             {
+    87   244x          $trace = new Trace();
+    88   244x          $caller->link($trace);
+    89   244x          [$reply, $seconds, $elapsed] = $this->socket->exchange(
+    90   244x              json_encode(['method' => self::INTERFACE . $method, 'parameters' => $parameters], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\0",
+    91   244x              $this->read(...),
+    92   244x              $trace,
+    93   244x          );
     94
+    95   226x          if ($reply === null) {
+    96     8x              $trace->add($this->path, Trace::SILENT);
+    97     8x              $outcome = new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: new LookupTimedOut($name, $type, $seconds, $trace->tries()));
     98                 } else {
+    99   220x              $outcome = $this->outcome($method, $reply, $name, $type, $seconds, $elapsed, $trace);
    100                 }
    101
+   102   116x          $this->reports->question($outcome);
    103
+   104   116x          return $outcome;
    105             }
    106
+   107   240x      private function read(Connection $connection, int $until): ?string
    108             {
+   109   240x          $buffer = '';
    110
+   111   240x          while (true) {
+   112   240x              $left = $until - hrtime(true);
+   113   240x              $bytes = $left > 0 ? $connection->read(min(65_536, self::LONGEST + 1 - \strlen($buffer)), $left / 1_000_000_000) : null;
    114
+   115   234x              if ($bytes === null) {
+   116     8x                  return null;
    117                     }
    118
+   119   230x              if ($bytes === '') {
+   120     4x                  throw new Unusable(self::SERVICE, 'it ended the connection before the reply was done');
    121                     }
    122
+   123   228x              $end = strpos($bytes, "\0");
    124
+   125   228x              if ($end !== false) {
+   126   220x                  return $buffer . substr($bytes, 0, $end);
    127                     }
    128
+   129    18x              $buffer .= $bytes;
    130
+   131    18x              if (\strlen($buffer) > self::LONGEST) {
+   132     4x                  throw new Unusable(self::SERVICE, \sprintf('a reply is longer than %d bytes', self::LONGEST));
    133                     }
    134                 }
    135             }
    136
+   137   220x      private function outcome(string $method, string $reply, string $name, int $type, float $seconds, float $elapsed, Trace $trace): Outcome
    138             {
+   139   220x          $shape = static fn(): Unusable => new Unusable(self::SERVICE, \sprintf('a reply to %s is not of the shape the method returns: %s', $method, self::shown($reply)));
+   140   220x          $decoded = self::object(json_decode($reply, true, self::DEPTH, JSON_BIGINT_AS_STRING))
+   141    16x              ?? throw new Unusable(self::SERVICE, \sprintf('a reply is not a JSON object of fewer than %d levels: %s', self::DEPTH, self::shown($reply)));
    142
+   143   204x          if (\array_key_exists('error', $decoded)) {
+   144    62x              $error = self::text($decoded['error'], $shape);
    145
+   146    60x              if (preg_match('/\A[A-Za-z][A-Za-z0-9-]*(?:\.[A-Za-z0-9-]+)+\z/', $error) !== 1 || \strlen($error) > 255) {
+   147     4x                  throw $shape();
    148                     }
    149
+   150    56x              if ($error === 'org.varlink.service.MethodNotFound') {
+   151     8x                  throw new Unusable(self::SERVICE, \sprintf('it has no method %s%s', self::INTERFACE, $method), true);
    152                     }
    153
+   154    48x              if (!str_starts_with($error, self::INTERFACE)) {
+   155     4x                  throw new Unusable(self::SERVICE, \sprintf('it answered %s with the error %s: %s', $method, $error, self::shown($reply)));
    156                     }
    157
+   158    44x              $outcome = $error;
    159
+   160    44x              if ($error === self::INTERFACE . 'DNSError') {
+   161    23x                  $rcode = self::rcode((self::object($decoded['parameters'] ?? null) ?? throw $shape())['rcode'] ?? null, $shape);
    162
+   163    13x                  if ($rcode === 3) {
+   164     9x                      return new Outcome($name, $type, Source::System, $this->path, $elapsed, exists: false);
    165                         }
    166
+   167     4x                  $outcome = \sprintf('%s (rcode %d)', $error, $rcode);
    168                     }
    169
+   170    27x              if ($error === self::INTERFACE . 'NoSuchResourceRecord') {
+   171     7x                  return new Outcome($name, $type, Source::System, $this->path, $elapsed, exists: true);
    172                     }
    173
+   174    22x              $trace->add($this->path, $outcome);
    175
+   176    22x              $failure = $error === self::INTERFACE . 'QueryTimedOut' ? new LookupTimedOut($name, $type, $seconds, $trace->tries()) : new LookupFailed($name, $type, $trace->tries());
    177
+   178    22x              return new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: $failure);
    179                 }
    180
+   181   165x          $parameters = self::object($decoded['parameters'] ?? null) ?? throw $shape();
+   182   157x          $records = match ($method) {
+   183   107x              'ResolveHostname' => self::hosts($parameters, $type, $shape),
+   184    20x              'ResolveAddress' => self::pointers($parameters, $name, $shape),
+   185    40x              default => self::decoded($parameters, $type, $shape),
    186                 };
    187
+   188    97x          if ($records === null) {
+   189     4x              $trace->add($this->path, Trace::MALFORMED);
    190
+   191     4x              return new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: new LookupFailed($name, $type, $trace->tries()));
    192                 }
    193
+   194    95x          return new Outcome($name, $type, Source::System, $this->path, $elapsed, $records, true);
    195             }
    196
    197             /**
    198              * @param array<array-key, mixed> $parameters
    199              * @param Closure(): Unusable $shape
    200              *
    201              * @return list<RecordInterface>|null
    202              */
+   203   107x      private static function hosts(array $parameters, int $type, Closure $shape): ?array
    204             {
+   205   107x          $family = $type === 1 ? 2 : 10;
+   206   107x          $found = array_map(static function (mixed $entry) use ($family, $shape): array {
+   207   101x              $object = self::object($entry) ?? throw $shape();
    208
+   209    99x              if (($object['family'] ?? null) !== $family) {
+   210    30x                  throw $shape();
    211                     }
    212
+   213    95x              return [self::bytes($object['address'] ?? null, $family === 2 ? 4 : 16, $shape), self::index($object['ifindex'] ?? null, $shape)];
+   214   107x          }, self::entries($parameters['addresses'] ?? null, $shape));
+   215    77x          $owner = Names::canonical(self::text($parameters['name'] ?? null, $shape));
    216
+   217    73x          if ($owner === null) {
+   218     2x              return null;
    219                 }
    220
+   221    73x          return array_map(static fn(array $address): RecordInterface => $type === 1
+   222    52x              ? new A($owner, 1, 0, $address[0], (string) inet_ntop($address[0]))
+   223    73x              : new Aaaa($owner, 28, 0, $address[0], Config::zoned($address[0], $address[1])), $found);
    224             }
    225
    226             /**
    227              * @param array<array-key, mixed> $parameters
    228              * @param Closure(): Unusable $shape
    229              *
    230              * @return list<RecordInterface>
    231              */
+   232    20x      private static function pointers(array $parameters, string $arpa, Closure $shape): array
    233             {
+   234    20x          $hosts = array_map(static function (mixed $entry) use ($shape): string {
+   235    16x              $object = self::object($entry) ?? throw $shape();
+   236    14x              self::index($object['ifindex'] ?? null, $shape);
    237
+   238    12x              return self::text($object['name'] ?? null, $shape);
+   239    20x          }, self::entries($parameters['names'] ?? null, $shape));
+   240     8x          $records = [];
    241
+   242     8x          foreach ($hosts as $host) {
+   243     8x              $name = Names::canonical($host);
    244
+   245     8x              if ($name !== null) {
+   246     8x                  $records[] = new Ptr($arpa, 12, 0, Names::wire($name), $name);
    247                     }
    248                 }
    249
+   250     8x          return $records;
    251             }
    252
    253             /**
    254              * @param array<array-key, mixed> $parameters
    255              * @param Closure(): Unusable $shape
    256              *
    257              * @return list<RecordInterface>|null
    258              */
+   259    40x      private static function decoded(array $parameters, int $type, Closure $shape): ?array
    260             {
+   261    40x          $raws = array_map(static function (mixed $entry) use ($shape): array {
+   262    36x              $object = self::object($entry) ?? throw $shape();
+   263    34x              $index = self::index($object['ifindex'] ?? null, $shape);
+   264    32x              $raw = base64_decode(self::text($object['raw'] ?? null, $shape), true);
    265
+   266    28x              return $raw === false ? throw $shape() : [$raw, $index];
+   267    40x          }, self::entries($parameters['rrs'] ?? null, $shape));
+   268    26x          $records = [];
    269
    270                 try {
+   271    26x              foreach ($raws as [$raw, $index]) {
+   272    26x                  $record = Decoder::record($raw);
    273
+   274    24x                  if ($type === 255 || $record->type === $type) {
+   275    24x                      $records[] = ServiceSocket::zone($record, $index);
    276                         }
    277                     }
+   278     4x          } catch (Malformed) {
+   279     4x              return null;
    280                 }
    281
+   282    22x          return $records;
    283             }
    284
    285             /** @return array<array-key, mixed>|null */
+   286   220x      private static function object(mixed $value): ?array
    287             {
+   288   220x          return \is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    289             }
    290
    291             /**
    292              * @param Closure(): Unusable $shape
    293              *
    294              * @return list<mixed>
    295              */
+   296   157x      private static function entries(mixed $value, Closure $shape): array
    297             {
+   298   157x          return \is_array($value) && array_is_list($value) && \count($value) <= self::ENTRIES ? $value : throw $shape();
    299             }
    300
    301             /** @param Closure(): Unusable $shape */
+   302   150x      private static function text(mixed $value, Closure $shape): string
    303             {
+   304   150x          return \is_string($value) ? $value : throw $shape();
    305             }
    306
    307             /** @param Closure(): Unusable $shape */
+   308   119x      private static function index(mixed $value, Closure $shape): int
    309             {
    310                 return match (true) {
+   311    13x              $value === null => 0,
+   312   112x              \is_int($value) => $value,
+   313   119x              default => throw $shape(),
    314                 };
    315             }
    316
    317             /** @param Closure(): Unusable $shape */
+   318    21x      private static function rcode(mixed $value, Closure $shape): int
    319             {
+   320    21x          return \is_int($value) && $value >= 0 && $value <= 4_095 ? $value : throw $shape();
    321             }
    322
    323             /** @param Closure(): Unusable $shape */
+   324    95x      private static function bytes(mixed $value, int $size, Closure $shape): string
    325             {
+   326    95x          $bytes = self::entries($value, $shape);
    327
+   328    91x          if (\count($bytes) !== $size) {
+   329     4x              throw $shape();
    330                 }
    331
+   332    87x          return implode('', array_map(static fn(mixed $byte): string => \is_int($byte) && $byte >= 0 && $byte <= 255 ? \chr($byte) : throw $shape(), $bytes));
    333             }
    334
+   335   108x      private static function shown(string $reply): string
    336             {
+   337   108x          $shown = Text::shown(substr($reply, 0, self::SHOWN));
    338
+   339   108x          return \strlen($reply) > self::SHOWN ? \sprintf('%s (%d bytes in all)', $shown, \strlen($reply)) : $shown;
    340             }
    341
+   342   230x      private static function bare(string $name): string
    343             {
+   344   230x          return $name !== '.' && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    345             }
    346         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
