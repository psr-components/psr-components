[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Resolved.php`

# `packages/dns/src/Internal/Resolved.php`

**100.0%** of lines covered: 123 of 123.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/Resolved.php) at `ffb040d`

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
      8         use Override;
      9         use PsrComponents\Async\Net\Connection;
     10         use PsrComponents\Async\Scope;
     11         use PsrComponents\Dns\Exceptions\LookupFailed;
     12         use PsrComponents\Dns\Exceptions\LookupTimedOut;
     13         use PsrComponents\Dns\Record\A;
     14         use PsrComponents\Dns\Record\Aaaa;
     15         use PsrComponents\Dns\Record\Ptr;
     16         use PsrComponents\Dns\RecordInterface;
     17         use PsrComponents\Dns\Source;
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
+    37   208x      public function __construct(private string $path, Closure $serverTimeout, private Reports $reports, int $limit = 32)
     38             {
+    39   208x          $this->socket = new ServiceSocket(self::SERVICE, $path, $serverTimeout, $limit);
     40             }
     41
     42             #[Override]
+    43   142x      public function addresses(string $name, Trace $trace): array
     44             {
+    45   142x          $bare = self::bare($name);
+    46   142x          $outcomes = Scope::all([
+    47   142x              fn(): Outcome => $this->call('ResolveHostname', ['name' => $name, 'family' => 2], $bare, 1, $trace),
+    48   142x              fn(): Outcome => $this->call('ResolveHostname', ['name' => $name, 'family' => 10], $bare, 28, $trace),
+    49   142x          ]);
     50
+    51    40x          return [$outcomes[0], $outcomes[1]];
     52             }
     53
     54             #[Override]
+    55    96x      public function records(string $name, int $type, Trace $trace): Outcome
     56             {
+    57    96x          return $this->call('ResolveRecord', ['name' => $name, 'type' => $type], self::bare($name), $type, $trace);
     58             }
     59
     60             #[Override]
+    61    32x      public function names(string $address, Trace $trace): Outcome
     62             {
+    63    32x          $arpa = Arpa::name($address);
+    64    32x          $packed = (string) Config::packed($address);
+    65    32x          $bytes = \strlen($packed) === 4 ? $packed : substr($packed, 0, 16);
     66
+    67    32x          return $this->call('ResolveAddress', ['family' => \strlen($bytes) === 4 ? 2 : 10, 'address' => array_map(\ord(...), str_split($bytes))], $arpa, 12, $trace);
     68             }
     69
     70             #[Override]
+    71     4x      public function close(): void
     72             {
+    73     4x          $this->socket->close();
     74             }
     75
     76             /** @param array<string, string|int|list<int>> $parameters */
+    77   208x      private function call(string $method, array $parameters, string $name, int $type, Trace $caller): Outcome
     78             {
+    79   208x          $trace = new Trace();
+    80   208x          $caller->link($trace);
+    81   208x          [$reply, $seconds, $elapsed] = $this->socket->exchange(
+    82   208x              json_encode(['method' => self::INTERFACE . $method, 'parameters' => $parameters], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\0",
+    83   208x              $this->read(...),
+    84   208x              $trace,
+    85   208x          );
     86
+    87   190x          if ($reply === null) {
+    88     8x              $trace->add($this->path, Trace::SILENT);
+    89     8x              $outcome = new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: new LookupTimedOut($name, $type, $seconds, $trace->tries()));
     90                 } else {
+    91   184x              $outcome = $this->outcome($method, $reply, $name, $type, $seconds, $elapsed, $trace);
     92                 }
     93
+    94    78x          $this->reports->question($outcome);
     95
+    96    78x          return $outcome;
     97             }
     98
+    99   204x      private function read(Connection $connection, int $until): ?string
    100             {
+   101   204x          $buffer = '';
    102
+   103   204x          while (true) {
+   104   204x              $left = $until - hrtime(true);
+   105   204x              $bytes = $left > 0 ? $connection->read(min(65_536, self::LONGEST + 1 - \strlen($buffer)), $left / 1_000_000_000) : null;
    106
+   107   198x              if ($bytes === null) {
+   108     8x                  return null;
    109                     }
    110
+   111   194x              if ($bytes === '') {
+   112     4x                  throw new Unusable(self::SERVICE, 'it ended the connection before the reply was done');
    113                     }
    114
+   115   192x              $end = strpos($bytes, "\0");
    116
+   117   192x              if ($end !== false) {
+   118   184x                  return $buffer . substr($bytes, 0, $end);
    119                     }
    120
+   121    18x              $buffer .= $bytes;
    122
+   123    18x              if (\strlen($buffer) > self::LONGEST) {
+   124     4x                  throw new Unusable(self::SERVICE, \sprintf('a reply is longer than %d bytes', self::LONGEST));
    125                     }
    126                 }
    127             }
    128
+   129   184x      private function outcome(string $method, string $reply, string $name, int $type, float $seconds, float $elapsed, Trace $trace): Outcome
    130             {
+   131   184x          $shape = static fn(): Unusable => new Unusable(self::SERVICE, \sprintf('a reply to %s is not of the shape the method returns: %s', $method, self::shown($reply)));
+   132   184x          $decoded = self::object(json_decode($reply, true, self::DEPTH, JSON_BIGINT_AS_STRING))
+   133    16x              ?? throw new Unusable(self::SERVICE, \sprintf('a reply is not a JSON object of fewer than %d levels: %s', self::DEPTH, self::shown($reply)));
    134
+   135   168x          if (\array_key_exists('error', $decoded)) {
+   136    60x              $error = self::text($decoded['error'], $shape);
    137
+   138    58x              if (preg_match('/\A[A-Za-z][A-Za-z0-9-]*(?:\.[A-Za-z0-9-]+)+\z/', $error) !== 1 || \strlen($error) > 255) {
+   139     4x                  throw $shape();
    140                     }
    141
+   142    54x              if ($error === 'org.varlink.service.MethodNotFound') {
+   143     8x                  throw new Unusable(self::SERVICE, \sprintf('it has no method %s%s', self::INTERFACE, $method), true);
    144                     }
    145
+   146    46x              if (!str_starts_with($error, self::INTERFACE)) {
+   147     4x                  throw new Unusable(self::SERVICE, \sprintf('it answered %s with the error %s: %s', $method, $error, self::shown($reply)));
    148                     }
    149
+   150    42x              $outcome = $error;
    151
+   152    42x              if ($error === self::INTERFACE . 'DNSError') {
+   153    22x                  $rcode = self::rcode((self::object($decoded['parameters'] ?? null) ?? throw $shape())['rcode'] ?? null, $shape);
    154
+   155    12x                  if ($rcode === 3) {
+   156     8x                      return new Outcome($name, $type, Source::System, $this->path, $elapsed, exists: false);
    157                         }
    158
+   159     4x                  $outcome = \sprintf('%s (rcode %d)', $error, $rcode);
    160                     }
    161
+   162    26x              if ($error === self::INTERFACE . 'NoSuchResourceRecord') {
+   163     6x                  return new Outcome($name, $type, Source::System, $this->path, $elapsed, exists: true);
    164                     }
    165
+   166    22x              $trace->add($this->path, $outcome);
    167
+   168    22x              $failure = $error === self::INTERFACE . 'QueryTimedOut' ? new LookupTimedOut($name, $type, $seconds, $trace->tries()) : new LookupFailed($name, $type, $trace->tries());
    169
+   170    22x              return new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: $failure);
    171                 }
    172
+   173   130x          $parameters = self::object($decoded['parameters'] ?? null) ?? throw $shape();
+   174   122x          $records = match ($method) {
+   175    72x              'ResolveHostname' => self::hosts($parameters, $type, $shape),
+   176    20x              'ResolveAddress' => self::pointers($parameters, $name, $shape),
+   177    40x              default => self::decoded($parameters, $type, $shape),
    178                 };
    179
+   180    60x          if ($records === null) {
+   181     4x              $trace->add($this->path, Trace::MALFORMED);
    182
+   183     4x              return new Outcome($name, $type, Source::System, $this->path, $elapsed, failure: new LookupFailed($name, $type, $trace->tries()));
    184                 }
    185
+   186    58x          return new Outcome($name, $type, Source::System, $this->path, $elapsed, $records, true);
    187             }
    188
    189             /**
    190              * @param array<array-key, mixed> $parameters
    191              * @param Closure(): Unusable $shape
    192              *
    193              * @return list<RecordInterface>|null
    194              */
+   195    72x      private static function hosts(array $parameters, int $type, Closure $shape): ?array
    196             {
+   197    72x          $family = $type === 1 ? 2 : 10;
+   198    72x          $found = array_map(static function (mixed $entry) use ($family, $shape): array {
+   199    66x              $object = self::object($entry) ?? throw $shape();
    200
+   201    64x              if (($object['family'] ?? null) !== $family) {
+   202     8x                  throw $shape();
    203                     }
    204
+   205    58x              return [self::bytes($object['address'] ?? null, $family === 2 ? 4 : 16, $shape), self::index($object['ifindex'] ?? null, $shape)];
+   206    72x          }, self::entries($parameters['addresses'] ?? null, $shape));
+   207    40x          $owner = Names::canonical(self::text($parameters['name'] ?? null, $shape));
    208
+   209    36x          if ($owner === null) {
+   210     2x              return null;
    211                 }
    212
+   213    36x          return array_map(static fn(array $address): RecordInterface => $type === 1
+   214    18x              ? new A($owner, 1, 0, $address[0], (string) inet_ntop($address[0]))
+   215    36x              : new Aaaa($owner, 28, 0, $address[0], Config::zoned($address[0], $address[1])), $found);
    216             }
    217
    218             /**
    219              * @param array<array-key, mixed> $parameters
    220              * @param Closure(): Unusable $shape
    221              *
    222              * @return list<RecordInterface>
    223              */
+   224    20x      private static function pointers(array $parameters, string $arpa, Closure $shape): array
    225             {
+   226    20x          $hosts = array_map(static function (mixed $entry) use ($shape): string {
+   227    16x              $object = self::object($entry) ?? throw $shape();
+   228    14x              self::index($object['ifindex'] ?? null, $shape);
    229
+   230    12x              return self::text($object['name'] ?? null, $shape);
+   231    20x          }, self::entries($parameters['names'] ?? null, $shape));
+   232     8x          $records = [];
    233
+   234     8x          foreach ($hosts as $host) {
+   235     8x              $name = Names::canonical($host);
    236
+   237     8x              if ($name !== null) {
+   238     8x                  $records[] = new Ptr($arpa, 12, 0, Names::wire($name), $name);
    239                     }
    240                 }
    241
+   242     8x          return $records;
    243             }
    244
    245             /**
    246              * @param array<array-key, mixed> $parameters
    247              * @param Closure(): Unusable $shape
    248              *
    249              * @return list<RecordInterface>|null
    250              */
+   251    40x      private static function decoded(array $parameters, int $type, Closure $shape): ?array
    252             {
+   253    40x          $raws = array_map(static function (mixed $entry) use ($shape): array {
+   254    36x              $object = self::object($entry) ?? throw $shape();
+   255    34x              $index = self::index($object['ifindex'] ?? null, $shape);
+   256    32x              $raw = base64_decode(self::text($object['raw'] ?? null, $shape), true);
    257
+   258    28x              return $raw === false ? throw $shape() : [$raw, $index];
+   259    40x          }, self::entries($parameters['rrs'] ?? null, $shape));
+   260    26x          $records = [];
    261
    262                 try {
+   263    26x              foreach ($raws as [$raw, $index]) {
+   264    26x                  $record = Decoder::record($raw);
    265
+   266    24x                  if ($type === 255 || $record->type === $type) {
+   267    24x                      $records[] = ServiceSocket::zone($record, $index);
    268                         }
    269                     }
+   270     4x          } catch (Malformed) {
+   271     4x              return null;
    272                 }
    273
+   274    22x          return $records;
    275             }
    276
    277             /** @return array<array-key, mixed>|null */
+   278   184x      private static function object(mixed $value): ?array
    279             {
+   280   184x          return \is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    281             }
    282
    283             /**
    284              * @param Closure(): Unusable $shape
    285              *
    286              * @return list<mixed>
    287              */
+   288   122x      private static function entries(mixed $value, Closure $shape): array
    289             {
+   290   122x          return \is_array($value) && array_is_list($value) && \count($value) <= self::ENTRIES ? $value : throw $shape();
    291             }
    292
    293             /** @param Closure(): Unusable $shape */
+   294   112x      private static function text(mixed $value, Closure $shape): string
    295             {
+   296   112x          return \is_string($value) ? $value : throw $shape();
    297             }
    298
    299             /** @param Closure(): Unusable $shape */
+   300    82x      private static function index(mixed $value, Closure $shape): int
    301             {
    302                 return match (true) {
+   303    12x              $value === null => 0,
+   304    76x              \is_int($value) => $value,
+   305    82x              default => throw $shape(),
    306                 };
    307             }
    308
    309             /** @param Closure(): Unusable $shape */
+   310    20x      private static function rcode(mixed $value, Closure $shape): int
    311             {
+   312    20x          return \is_int($value) && $value >= 0 && $value <= 4_095 ? $value : throw $shape();
    313             }
    314
    315             /** @param Closure(): Unusable $shape */
+   316    58x      private static function bytes(mixed $value, int $size, Closure $shape): string
    317             {
+   318    58x          $bytes = self::entries($value, $shape);
    319
+   320    54x          if (\count($bytes) !== $size) {
+   321     4x              throw $shape();
    322                 }
    323
+   324    50x          return implode('', array_map(static fn(mixed $byte): string => \is_int($byte) && $byte >= 0 && $byte <= 255 ? \chr($byte) : throw $shape(), $bytes));
    325             }
    326
+   327   108x      private static function shown(string $reply): string
    328             {
+   329   108x          $shown = Text::shown(substr($reply, 0, self::SHOWN));
    330
+   331   108x          return \strlen($reply) > self::SHOWN ? \sprintf('%s (%d bytes in all)', $shown, \strlen($reply)) : $shown;
    332             }
    333
+   334   194x      private static function bare(string $name): string
    335             {
+   336   194x          return $name !== '.' && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    337             }
    338         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
