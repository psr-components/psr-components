[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Mdns.php`

# `packages/dns/src/Internal/Mdns.php`

**100.0%** of lines covered: 110 of 110.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/dns/src/Internal/Mdns.php) at `ffb040d`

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
     10         use PsrComponents\Dns\Exceptions\LookupFailed;
     11         use PsrComponents\Dns\Exceptions\LookupTimedOut;
     12         use PsrComponents\Dns\RecordInterface;
     13         use PsrComponents\Dns\Source;
     14
     15         /** @internal */
     16         final readonly class Mdns implements Backend
     17         {
     18             private const string SERVICE = 'mDNSResponder';
     19
     20             private const int NEGATIVES = 0x1000;
     21
     22             private const int MORE = 0x1;
     23
     24             private const int HEADER = 28;
     25
     26             private const int LONGEST = 66_000;
     27
     28             private const int REPLIES = 4_096;
     29
     30             private const int DATA = 1_048_576;
     31
     32             private const int ADD = 0x2;
     33
     34             private const int ANY = 255;
     35
     36             private ServiceSocket $socket;
     37
     38             /** @param Closure(): float $serverTimeout */
+    39   126x      public function __construct(private string $path, Closure $serverTimeout, private Reports $reports, int $limit = 32)
     40             {
+    41   126x          $this->socket = new ServiceSocket(self::SERVICE, $path, $serverTimeout, $limit);
     42             }
     43
     44             #[Override]
+    45    67x      public function addresses(string $name, Trace $trace): array
     46             {
+    47    67x          $outcomes = $this->request(15, pack('NNN', self::NEGATIVES, 0, 3) . $name . "\0", 72, self::bare($name), [1, 28], $trace);
     48
+    49    38x          return [$outcomes[0], $outcomes[1]];
     50             }
     51
     52             #[Override]
+    53    80x      public function records(string $name, int $type, Trace $trace): Outcome
     54             {
+    55    80x          $bare = self::bare($name);
     56
+    57    80x          return $this->request(8, pack('NN', self::NEGATIVES, 0) . ($bare === '.' ? '.' : $bare . '.') . "\0" . pack('nn', $type, 1), 68, $bare, [$type], $trace)[0];
     58             }
     59
     60             #[Override]
+    61     6x      public function names(string $address, Trace $trace): Outcome
     62             {
+    63     6x          return $this->records(Arpa::name($address), 12, $trace);
     64             }
     65
     66             #[Override]
+    67    10x      public function close(): void
     68             {
+    69    10x          $this->socket->close();
     70             }
     71
     72             /**
     73              * @param non-empty-list<int> $types
     74              *
     75              * @return non-empty-list<Outcome>
     76              */
+    77   125x      private function request(int $operation, string $body, int $answer, string $name, array $types, Trace $trace): array
     78             {
+    79   125x          [$replies, $seconds, $elapsed] = $this->socket->exchange(
+    80   125x              pack('NNNN', 1, \strlen($body), 0, $operation) . str_repeat("\0", 8) . pack('N', 0) . $body,
+    81   125x              fn(Connection $connection, int $until): array => $this->read($connection, $answer, $types, $until, $trace),
+    82   125x              $trace,
+    83   125x          );
     84
+    85    79x          if (\count($replies) < \count($types)) {
+    86    11x              $trace->add($this->path, Trace::SILENT);
     87                 }
     88
+    89    79x          $outcomes = [];
     90
+    91    79x          foreach ($types as $type) {
+    92    79x              $reply = $replies[$type] ?? null;
+    93    79x              $records = $reply === null || $reply['broken'] ? [] : $reply['records'];
+    94    79x              $failure = match (true) {
+    95    11x                  $reply === null => new LookupTimedOut($name, $type, $seconds, $trace->tries()),
+    96    72x                  $reply['broken'] || ($records === [] && $reply['error'] !== null) => new LookupFailed($name, $type, $trace->tries()),
+    97    68x                  default => null,
     98                     };
+    99    79x              $outcome = new Outcome($name, $type, Source::System, $this->path, $elapsed, $records, $records === [] ? null : true, $failure);
+   100    79x              $this->reports->question($outcome);
+   101    79x              $outcomes[] = $outcome;
    102                 }
    103
+   104    79x          return $outcomes;
    105             }
    106
    107             /**
    108              * @param non-empty-list<int> $types
    109              *
    110              * @return array<int, array{records: list<RecordInterface>, error: ?string, broken: bool}>
    111              */
+   112   119x      private function read(Connection $connection, int $answer, array $types, int $until, Trace $trace): array
    113             {
+   114   119x          $replies = [];
+   115   119x          $kept = 0;
+   116   119x          $data = 0;
+   117   119x          $buffer = '';
+   118   119x          $taken = false;
    119
+   120   119x          while (true) {
+   121   119x              $left = $until - hrtime(true);
+   122   119x              $bytes = $left > 0 ? $connection->read(65_536, $left / 1_000_000_000) : null;
    123
+   124   111x              if ($bytes === null) {
+   125    11x                  return $replies;
    126                     }
    127
+   128   106x              if ($bytes === '') {
+   129     4x                  throw new Unusable(self::SERVICE, 'it ended the connection before the request was done');
    130                     }
    131
+   132   104x              $buffer .= $bytes;
+   133   104x              $at = 0;
+   134   104x              $length = \strlen($buffer);
    135
+   136   104x              if (!$taken) {
+   137   104x                  if ($length < 4) {
+   138     2x                      continue;
    139                         }
    140
+   141   104x                  $code = self::signed(self::long($buffer, 0));
    142
+   143   104x                  if ($code !== 0) {
+   144     8x                      throw new Unusable(self::SERVICE, \sprintf('it refused the request with error %d', $code));
    145                         }
    146
+   147    96x                  $taken = true;
+   148    96x                  $at = 4;
    149                     }
    150
+   151    96x              while ($length - $at >= self::HEADER) {
+   152    92x                  $size = self::header($buffer, $at, $answer);
    153
+   154    86x                  if ($length - $at - self::HEADER < $size) {
+   155    12x                      break;
    156                         }
    157
+   158    86x                  [$flags, $index, $error, $owner, $type, $class, $rdata, $ttl] = self::reply(substr($buffer, $at + self::HEADER, $size));
+   159    76x                  $at += self::HEADER + $size;
    160
+   161    76x                  $family = $types === [self::ANY] ? self::ANY : $type;
    162
+   163    76x                  if ($class === 1 && \in_array($family, $types, true)) {
+   164    76x                      if (++$kept > self::REPLIES) {
+   165     2x                          throw new Unusable(self::SERVICE, 'more replies than any answer holds');
    166                             }
    167
+   168    76x                      $data += \strlen($rdata);
    169
+   170    76x                      if ($data > self::DATA) {
+   171     2x                          throw new Unusable(self::SERVICE, 'more record data than any answer holds');
    172                             }
    173
+   174    76x                      $replies[$family] ??= ['records' => [], 'error' => null, 'broken' => false];
    175
+   176    76x                      if ($error === 0 && ($flags & self::ADD) === 0) {
+   177     6x                          $replies[$family]['records'] = self::withdraw($replies[$family]['records'], $owner, $type, $rdata);
+   178    76x                      } elseif ($error === 0) {
    179                                 try {
+   180    64x                              $replies[$family]['records'][] = self::record($owner, $type, $ttl, $rdata, $index);
+   181     6x                          } catch (Malformed) {
+   182     6x                              if (!$replies[$family]['broken']) {
+   183     6x                                  $trace->add($this->path, Trace::MALFORMED);
    184                                     }
    185
+   186     6x                              $replies[$family]['broken'] = true;
    187                                 }
+   188    18x                      } elseif ($error !== -65554 && $error !== -65538) {
+   189     4x                          $replies[$family]['error'] ??= \sprintf('error %d', $error);
+   190     4x                          $trace->add($this->path, \sprintf('error %d', $error));
    191                             }
    192                         }
    193
+   194    76x                  if (($flags & self::MORE) === 0 && \count($replies) === \count($types)) {
+   195    68x                      return $replies;
    196                         }
    197                     }
    198
+   199    22x              $buffer = substr($buffer, $at);
    200                 }
    201             }
    202
+   203    92x      private static function header(string $buffer, int $at, int $answer): int
    204             {
+   205    92x          $version = self::long($buffer, $at);
+   206    92x          $size = self::long($buffer, $at + 4);
    207
+   208    92x          if ($version !== 1) {
+   209     2x              throw new Unusable(self::SERVICE, \sprintf('a reply has version %d, not 1', $version));
    210                 }
    211
+   212    90x          if (self::long($buffer, $at + 12) !== $answer) {
+   213     2x              throw new Unusable(self::SERVICE, 'a reply has another operation than the request it answers');
    214                 }
    215
+   216    88x          if ($size > self::LONGEST) {
+   217     2x              throw new Unusable(self::SERVICE, \sprintf('a reply is %d bytes long, over %d', $size, self::LONGEST));
    218                 }
    219
+   220    86x          return $size;
    221             }
    222
    223             /** @return array{int, int, int, ?string, int, int, string, int} */
+   224    86x      private static function reply(string $body): array
    225             {
+   226    86x          $end = \strlen($body);
+   227    86x          $nul = $end < 12 ? false : strpos($body, "\0", 12);
+   228    86x          $length = $nul === false || $nul + 7 > $end ? null : self::short($body, $nul + 5);
    229
+   230    86x          if ($nul === false || $length === null || $nul + 7 + $length + 4 > $end) {
+   231    10x              throw new Unusable(self::SERVICE, 'a reply does not hold what its lengths say');
    232                 }
    233
+   234    76x          $owner = substr($body, 12, $nul - 12);
    235
+   236    76x          return [
+   237    76x              self::long($body, 0),
+   238    76x              self::signed(self::long($body, 4)),
+   239    76x              self::signed(self::long($body, 8)),
+   240    76x              Names::canonical($owner),
+   241    76x              self::short($body, $nul + 1),
+   242    76x              self::short($body, $nul + 3),
+   243    76x              substr($body, $nul + 7, $length),
+   244    76x              self::long($body, $nul + 7 + $length),
+   245    76x          ];
    246             }
    247
+   248    64x      private static function record(?string $owner, int $type, int $ttl, string $rdata, int $index): RecordInterface
    249             {
+   250    64x          if ($owner === null) {
+   251     2x              throw new Malformed('a reply is owned by no name');
    252                 }
    253
+   254    62x          return ServiceSocket::zone(Records::from($owner, $type, $ttl > 0x7FFF_FFFF ? 0 : $ttl, $rdata), $index);
    255             }
    256
    257             /**
    258              * @param list<RecordInterface> $records
    259              *
    260              * @return list<RecordInterface>
    261              */
+   262     6x      private static function withdraw(array $records, ?string $owner, int $type, string $rdata): array
    263             {
+   264     6x          return array_values(array_filter($records, static fn(RecordInterface $record): bool => $owner === null || !Names::same($record->name, $owner) || $record->type !== $type || $record->data !== $rdata));
    265             }
    266
+   267   125x      private static function bare(string $name): string
    268             {
+   269   125x          return $name !== '.' && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    270             }
    271
+   272   104x      private static function short(string $bytes, int $offset): int
    273             {
+   274   104x          return (\ord($bytes[$offset]) << 8) | \ord($bytes[$offset + 1]);
    275             }
    276
+   277   104x      private static function long(string $bytes, int $offset): int
    278             {
+   279   104x          return (self::short($bytes, $offset) << 16) | self::short($bytes, $offset + 2);
    280             }
    281
+   282   104x      private static function signed(int $value): int
    283             {
+   284   104x          return $value > 0x7FFF_FFFF ? $value - 0x1_0000_0000 : $value;
    285             }
    286         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
