[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Mdns.php`

# `packages/dns/src/Internal/Mdns.php`

**100.0%** of lines covered: 116 of 116.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Mdns.php) at `7d2aeea`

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
+    39   136x      public function __construct(private string $path, Closure $serverTimeout, private Reports $reports, int $limit = 32)
     40             {
+    41   136x          $this->socket = new ServiceSocket(self::SERVICE, $path, $serverTimeout, $limit);
     42             }
     43
     44             #[Override]
+    45    77x      public function addresses(string $name, Trace $trace): array
     46             {
+    47    77x          $outcomes = $this->request(15, pack('NNN', self::NEGATIVES, 0, 3) . $name . "\0", 72, self::bare($name), [1, 28], $trace);
     48
+    49    48x          return [$outcomes[0], $outcomes[1]];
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
+    77   135x      private function request(int $operation, string $body, int $answer, string $name, array $types, Trace $trace): array
     78             {
+    79   135x          [$replies, $seconds, $elapsed] = $this->socket->exchange(
+    80   135x              pack('NNNN', 1, \strlen($body), 0, $operation) . str_repeat("\0", 8) . pack('N', 0) . $body,
+    81   135x              fn(Connection $connection, int $until): array => $this->read($connection, $answer, $types, $until, $trace),
+    82   135x              $trace,
+    83   135x          );
     84
+    85    89x          $released = self::released($replies, $types);
     86
+    87    89x          if (!$released && \count($replies) < \count($types)) {
+    88    11x              $trace->add($this->path, Trace::SILENT);
     89                 }
     90
+    91    89x          $outcomes = [];
     92
+    93    89x          foreach ($released ? [1] : $types as $type) {
+    94    89x              $reply = $replies[$type] ?? null;
+    95    89x              $records = $reply === null || $reply['broken'] ? [] : $reply['records'];
+    96    89x              $failure = match (true) {
+    97    11x                  $reply === null => new LookupTimedOut($name, $type, $seconds, $trace->tries()),
+    98    82x                  $reply['broken'] || ($records === [] && $reply['error'] !== null) => new LookupFailed($name, $type, $trace->tries()),
+    99    78x                  default => null,
    100                     };
+   101    89x              $outcome = new Outcome($name, $type, Source::System, $this->path, $elapsed, $records, $records === [] ? null : true, $failure);
+   102    89x              $this->reports->question($outcome);
+   103    89x              $outcomes[] = $outcome;
    104                 }
    105
+   106    89x          if ($released) {
+   107     6x              $outcomes[] = new Outcome($name, 28, null);
    108                 }
    109
+   110    89x          return $outcomes;
    111             }
    112
    113             /**
    114              * @param non-empty-list<int> $types
    115              *
    116              * @return array<int, array{records: list<RecordInterface>, error: ?string, broken: bool}>
    117              */
+   118   129x      private function read(Connection $connection, int $answer, array $types, int $until, Trace $trace): array
    119             {
+   120   129x          $replies = [];
+   121   129x          $kept = 0;
+   122   129x          $data = 0;
+   123   129x          $buffer = '';
+   124   129x          $taken = false;
+   125   129x          $end = $until;
    126
+   127   129x          while (true) {
+   128   129x              $left = $end - hrtime(true);
+   129   129x              $bytes = $left > 0 ? $connection->read(65_536, $left / 1_000_000_000) : null;
    130
+   131   121x              if ($bytes === null) {
+   132    17x                  return $replies;
    133                     }
    134
+   135   116x              if ($bytes === '') {
+   136     4x                  throw new Unusable(self::SERVICE, 'it ended the connection before the request was done');
    137                     }
    138
+   139   114x              $buffer .= $bytes;
+   140   114x              $at = 0;
+   141   114x              $length = \strlen($buffer);
    142
+   143   114x              if (!$taken) {
+   144   114x                  if ($length < 4) {
+   145     2x                      continue;
    146                         }
    147
+   148   114x                  $code = self::signed(self::long($buffer, 0));
    149
+   150   114x                  if ($code !== 0) {
+   151     8x                      throw new Unusable(self::SERVICE, \sprintf('it refused the request with error %d', $code));
    152                         }
    153
+   154   106x                  $taken = true;
+   155   106x                  $at = 4;
    156                     }
    157
+   158   106x              while ($length - $at >= self::HEADER) {
+   159   102x                  $size = self::header($buffer, $at, $answer);
    160
+   161    96x                  if ($length - $at - self::HEADER < $size) {
+   162    12x                      break;
    163                         }
    164
+   165    96x                  [$flags, $index, $error, $owner, $type, $class, $rdata, $ttl] = self::reply(substr($buffer, $at + self::HEADER, $size));
+   166    86x                  $at += self::HEADER + $size;
    167
+   168    86x                  $family = $types === [self::ANY] ? self::ANY : $type;
    169
+   170    86x                  if ($class === 1 && \in_array($family, $types, true)) {
+   171    86x                      if (++$kept > self::REPLIES) {
+   172     2x                          throw new Unusable(self::SERVICE, 'more replies than any answer holds');
    173                             }
    174
+   175    86x                      $data += \strlen($rdata);
    176
+   177    86x                      if ($data > self::DATA) {
+   178     2x                          throw new Unusable(self::SERVICE, 'more record data than any answer holds');
    179                             }
    180
+   181    86x                      $replies[$family] ??= ['records' => [], 'error' => null, 'broken' => false];
    182
+   183    86x                      if ($error === 0 && ($flags & self::ADD) === 0) {
+   184    10x                          $replies[$family]['records'] = self::withdraw($replies[$family]['records'], $owner, $type, $rdata);
+   185    86x                      } elseif ($error === 0) {
    186                                 try {
+   187    74x                              $replies[$family]['records'][] = self::record($owner, $type, $ttl, $rdata, $index);
+   188     6x                          } catch (Malformed) {
+   189     6x                              if (!$replies[$family]['broken']) {
+   190     6x                                  $trace->add($this->path, Trace::MALFORMED);
    191                                     }
    192
+   193     6x                              $replies[$family]['broken'] = true;
    194                                 }
+   195    18x                      } elseif ($error !== -65554 && $error !== -65538) {
+   196     4x                          $replies[$family]['error'] ??= \sprintf('error %d', $error);
+   197     4x                          $trace->add($this->path, \sprintf('error %d', $error));
    198                             }
    199                         }
    200
+   201    86x                  if (($flags & self::MORE) === 0 && \count($replies) === \count($types)) {
+   202    72x                      return $replies;
    203                         }
    204                     }
    205
+   206    32x              $buffer = substr($buffer, $at);
+   207    32x              $end = self::released($replies, $types) ? min($end, hrtime(true) + (int) (Families::DELAY * 1_000_000_000.0)) : $until;
    208                 }
    209             }
    210
    211             /**
    212              * @param array<int, array{records: list<RecordInterface>, error: ?string, broken: bool}> $replies
    213              * @param non-empty-list<int> $types
    214              */
+   215    95x      private static function released(array $replies, array $types): bool
    216             {
+   217    95x          return !isset($replies[28]) && $types === [1, 28] && isset($replies[1]) && !$replies[1]['broken'] && $replies[1]['records'] !== [];
    218             }
    219
+   220   102x      private static function header(string $buffer, int $at, int $answer): int
    221             {
+   222   102x          $version = self::long($buffer, $at);
+   223   102x          $size = self::long($buffer, $at + 4);
    224
+   225   102x          if ($version !== 1) {
+   226     2x              throw new Unusable(self::SERVICE, \sprintf('a reply has version %d, not 1', $version));
    227                 }
    228
+   229   100x          if (self::long($buffer, $at + 12) !== $answer) {
+   230     2x              throw new Unusable(self::SERVICE, 'a reply has another operation than the request it answers');
    231                 }
    232
+   233    98x          if ($size > self::LONGEST) {
+   234     2x              throw new Unusable(self::SERVICE, \sprintf('a reply is %d bytes long, over %d', $size, self::LONGEST));
    235                 }
    236
+   237    96x          return $size;
    238             }
    239
    240             /** @return array{int, int, int, ?string, int, int, string, int} */
+   241    96x      private static function reply(string $body): array
    242             {
+   243    96x          $end = \strlen($body);
+   244    96x          $nul = $end < 12 ? false : strpos($body, "\0", 12);
+   245    96x          $length = $nul === false || $nul + 7 > $end ? null : self::short($body, $nul + 5);
    246
+   247    96x          if ($nul === false || $length === null || $nul + 7 + $length + 4 > $end) {
+   248    10x              throw new Unusable(self::SERVICE, 'a reply does not hold what its lengths say');
    249                 }
    250
+   251    86x          $owner = substr($body, 12, $nul - 12);
    252
+   253    86x          return [
+   254    86x              self::long($body, 0),
+   255    86x              self::signed(self::long($body, 4)),
+   256    86x              self::signed(self::long($body, 8)),
+   257    86x              Names::canonical($owner),
+   258    86x              self::short($body, $nul + 1),
+   259    86x              self::short($body, $nul + 3),
+   260    86x              substr($body, $nul + 7, $length),
+   261    86x              self::long($body, $nul + 7 + $length),
+   262    86x          ];
    263             }
    264
+   265    74x      private static function record(?string $owner, int $type, int $ttl, string $rdata, int $index): RecordInterface
    266             {
+   267    74x          if ($owner === null) {
+   268     2x              throw new Malformed('a reply is owned by no name');
    269                 }
    270
+   271    72x          return ServiceSocket::zone(Records::from($owner, $type, $ttl > 0x7FFF_FFFF ? 0 : $ttl, $rdata), $index);
    272             }
    273
    274             /**
    275              * @param list<RecordInterface> $records
    276              *
    277              * @return list<RecordInterface>
    278              */
+   279    10x      private static function withdraw(array $records, ?string $owner, int $type, string $rdata): array
    280             {
+   281    10x          return array_values(array_filter($records, static fn(RecordInterface $record): bool => $owner === null || !Names::same($record->name, $owner) || $record->type !== $type || $record->data !== $rdata));
    282             }
    283
+   284   135x      private static function bare(string $name): string
    285             {
+   286   135x          return $name !== '.' && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    287             }
    288
+   289   114x      private static function short(string $bytes, int $offset): int
    290             {
+   291   114x          return (\ord($bytes[$offset]) << 8) | \ord($bytes[$offset + 1]);
    292             }
    293
+   294   114x      private static function long(string $bytes, int $offset): int
    295             {
+   296   114x          return (self::short($bytes, $offset) << 16) | self::short($bytes, $offset + 2);
    297             }
    298
+   299   114x      private static function signed(int $value): int
    300             {
+   301   114x          return $value > 0x7FFF_FFFF ? $value - 0x1_0000_0000 : $value;
    302             }
    303         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
