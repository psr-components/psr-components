[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Order.php`

# `packages/dns/src/Internal/Order.php`

**100.0%** of lines covered: 72 of 72.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/dns/src/Internal/Order.php) at `b4c370c`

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
      9         use PsrComponents\Async\Exceptions\ConnectFailed;
     10         use PsrComponents\Async\Exceptions\DescriptorLimit;
     11         use PsrComponents\Async\Exceptions\InvalidOption;
     12         use PsrComponents\Async\Net\Udp;
     13
     14         /** @internal */
     15         final class Order
     16         {
     17             /** @var (Closure(string): ?string)|null */
     18             public static ?Closure $source = null;
     19
     20             private const float KEPT = 5.0;
     21
     22             private const int LIMIT = 256;
     23
     24             private const string MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";
     25
     26             private const string LOOPBACK = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\x01";
     27
     28             private const array POLICY = [
     29                 [self::LOOPBACK, 128, 50, 0],
     30                 [self::MAPPED, 96, 35, 4],
     31                 ["\0\0\0\0\0\0\0\0\0\0\0\0", 96, 1, 3],
     32                 ["\x20\x01\0\0", 32, 5, 5],
     33                 ["\x20\x02", 16, 30, 2],
     34                 ["\x3f\xfe", 16, 1, 12],
     35                 ["\xfe\xc0", 10, 1, 11],
     36                 ["\xfc", 7, 3, 13],
     37             ];
     38
     39             /** @var array<string, array{float, array{bool, bool, bool, int, int, int}}> */
     40             private array $known = [];
     41
+    42   286x      public function __construct(private readonly ClockInterface $clock) {}
     43
     44             /**
     45              * @param list<string> $addresses
     46              * @return list<string>
     47              */
+    48   162x      public function sort(array $addresses): array
     49             {
+    50   162x          if (\count($addresses) < 2) {
+    51    52x              return $addresses;
     52                 }
     53
+    54   113x          $now = (float) $this->clock->now()->format('U.u');
+    55   113x          $ranked = [];
     56
+    57   113x          foreach ($addresses as $address) {
+    58   113x              $ranked[] = [$address, $this->rank($address, $now)];
     59                 }
     60
+    61   111x          usort($ranked, static fn(array $a, array $b): int => self::compare($a[1], $b[1]));
+    62   111x          $reached = [];
+    63   111x          $unreached = [];
     64
+    65   111x          foreach ($ranked as [$address, $rank]) {
+    66   111x              if ($rank[0]) {
+    67   110x                  $reached[] = $address;
     68                     } else {
+    69    20x                  $unreached[] = $address;
     70                     }
     71                 }
     72
+    73   111x          return [...self::interleave($reached), ...$unreached];
     74             }
     75
     76             /** @return array{bool, bool, bool, int, int, int} */
+    77   113x      private function rank(string $destination, float $now): array
     78             {
+    79   113x          $known = $this->known[$destination] ?? null;
     80
+    81   113x          if ($known !== null && $now - $known[0] < self::KEPT) {
+    82    36x              return $known[1];
     83                 }
     84
+    85    91x          $packed = Config::packed($destination);
     86
+    87    91x          if ($packed === null) {
+    88     1x              $rank = [false, false, false, 0, 0, 0];
     89                 } else {
+    90    91x              $found = self::$source instanceof Closure ? (self::$source)($destination) : self::probe($destination);
+    91    91x              $source = $found === null ? null : Config::packed($found);
+    92    91x              $rank = self::classify(self::mapped($packed), $source === null ? null : self::mapped($source));
     93                 }
     94
+    95    91x          if ($known === null && \count($this->known) >= self::LIMIT) {
+    96     1x              $this->known = [];
     97                 }
     98
+    99    91x          $this->known[$destination] = [$now, $rank];
    100
+   101    91x          return $rank;
    102             }
    103
+   104    18x      private static function probe(string $destination): ?string
    105             {
    106                 try {
+   107    18x              $udp = Udp::connect($destination, 9);
+   108    11x          } catch (ConnectFailed|DescriptorLimit|InvalidOption) {
+   109     9x              return null;
    110                 }
    111
+   112    18x          $local = $udp->local;
+   113    18x          $udp->close();
    114
+   115    18x          return str_starts_with($local, '[') ? substr($local, 1, (int) strrpos($local, ']') - 1) : substr($local, 0, (int) strrpos($local, ':'));
    116             }
    117
    118             /** @return array{bool, bool, bool, int, int, int} */
+   119    91x      private static function classify(string $destination, ?string $source): array
    120             {
+   121    91x          [$precedence, $label] = self::policy($destination);
+   122    91x          $scope = self::scope($destination);
    123
+   124    91x          if ($source === null) {
+   125    19x              return [false, false, false, $precedence, $scope, 0];
    126                 }
    127
+   128    90x          return [true, self::scope($source) === $scope, self::policy($source)[1] === $label, $precedence, $scope, self::common(substr($destination, 0, 8), substr($source, 0, 8))];
    129             }
    130
    131             /**
    132              * @param array{bool, bool, bool, int, int, int} $a
    133              * @param array{bool, bool, bool, int, int, int} $b
    134              */
+   135   111x      private static function compare(array $a, array $b): int
    136             {
+   137   111x          return [$b[0], $b[1], $b[2], $b[3], $a[4], $b[5]] <=> [$a[0], $a[1], $a[2], $a[3], $b[4], $a[5]];
    138             }
    139
    140             /**
    141              * @param list<string> $sorted
    142              * @return list<string>
    143              */
+   144   111x      private static function interleave(array $sorted): array
    145             {
+   146   111x          $six = str_contains($sorted[0] ?? '', ':');
+   147   111x          $first = [];
+   148   111x          $other = [];
    149
+   150   111x          foreach ($sorted as $address) {
+   151   110x              if (str_contains($address, ':') === $six) {
+   152   110x                  $first[] = $address;
    153                     } else {
+   154    77x                  $other[] = $address;
    155                     }
    156                 }
    157
+   158   111x          $interleaved = [];
    159
+   160   111x          foreach ($first as $at => $address) {
+   161   110x              $interleaved[] = $address;
    162
+   163   110x              if (isset($other[$at])) {
+   164    77x                  $interleaved[] = $other[$at];
    165                     }
    166                 }
    167
+   168   111x          return [...$interleaved, ...\array_slice($other, \count($first))];
    169             }
    170
+   171    91x      private static function mapped(string $packed): string
    172             {
+   173    91x          return \strlen($packed) === 4 ? self::MAPPED . $packed : substr($packed, 0, 16);
    174             }
    175
    176             /** @return array{int, int} */
+   177    91x      private static function policy(string $address): array
    178             {
+   179    91x          foreach (self::POLICY as [$prefix, $bits, $precedence, $label]) {
+   180    91x              if (self::common($address, $prefix) >= $bits) {
+   181    86x                  return [$precedence, $label];
    182                     }
    183                 }
    184
+   185    58x          return [40, 1];
    186             }
    187
+   188    91x      private static function scope(string $address): int
    189             {
+   190    91x          $first = \ord($address[0]);
+   191    91x          $second = \ord($address[1]);
    192
+   193    91x          if (str_starts_with($address, self::MAPPED)) {
+   194    79x              return $address[12] === "\x7f" || substr($address, 12, 2) === "\xa9\xfe" ? 2 : 14;
    195                 }
    196
    197                 return match (true) {
+   198    76x              $address === self::LOOPBACK, $first === 0xfe && ($second & 0xc0) === 0x80 => 2,
+   199    63x              $first === 0xff => $second & 0x0f,
+   200    62x              $first === 0xfe && ($second & 0xc0) === 0xc0 => 5,
+   201    76x              default => 14,
    202                 };
    203             }
    204
+   205    91x      private static function common(string $a, string $b): int
    206             {
+   207    91x          $length = min(\strlen($a), \strlen($b));
    208
+   209    91x          for ($at = 0; $at < $length; ++$at) {
+   210    91x              $differ = \ord($a[$at]) ^ \ord($b[$at]);
    211
+   212    91x              if ($differ !== 0) {
+   213    91x                  return $at * 8 + 8 - \strlen(decbin($differ));
    214                     }
    215                 }
    216
+   217    91x          return $length * 8;
    218             }
    219         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
