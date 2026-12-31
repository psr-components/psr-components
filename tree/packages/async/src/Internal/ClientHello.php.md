[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `ClientHello.php`

# `packages/async/src/Internal/ClientHello.php`

**100.0%** of lines covered: 68 of 68.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/ClientHello.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         /** @internal */
      8         final readonly class ClientHello
      9         {
     10             public const int LONGEST = 16_389;
     11
     12             public const int PATIENCE = 1_000_000_000;
     13
     14             private const int HEADER = 5;
     15
     16             private const int HANDSHAKE = 22;
     17
     18             private const int CLIENT_HELLO = 1;
     19
     20             private const int SERVER_NAME = 0;
     21
     22             private const int ALPN = 16;
     23
     24             /** @param list<string> $protocols */
+    25   156x      private function __construct(public ?string $name, public array $protocols) {}
     26
+    27   196x      public static function span(string $bytes): ?int
     28             {
+    29   196x          $length = strlen($bytes);
     30
+    31   196x          if (($length > 0 && ord($bytes[0]) !== self::HANDSHAKE) || ($length > 1 && ord($bytes[1]) !== 3)) {
+    32    13x              return null;
     33                 }
     34
+    35   188x          if ($length < self::HEADER) {
+    36     5x              return self::HEADER;
     37                 }
     38
+    39   188x          $body = (ord($bytes[3]) << 8) | ord($bytes[4]);
     40
+    41   188x          return $body === 0 || $body > self::LONGEST - self::HEADER ? null : self::HEADER + $body;
     42             }
     43
+    44   176x      public static function read(string $record): ?self
     45             {
+    46   176x          if (self::span($record) !== strlen($record) || strlen($record) < self::HEADER + 4 || ord($record[5]) !== self::CLIENT_HELLO) {
+    47     4x              return null;
     48                 }
     49
+    50   174x          $end = 9 + self::number($record, 6, 3);
     51
+    52   174x          if ($end > strlen($record)) {
+    53     7x              return null;
     54                 }
     55
+    56   168x          $at = 9 + 2 + 32;
     57
+    58   168x          foreach ([1, 2, 1] as $width) {
+    59   168x              if ($at + $width > $end) {
+    60     1x                  return null;
     61                     }
     62
+    63   168x              $at += $width + self::number($record, $at, $width);
     64                 }
     65
+    66   167x          if ($at === $end) {
+    67     2x              return new self(null, []);
     68                 }
     69
+    70   166x          if ($at + 2 > $end || $at + 2 + self::number($record, $at, 2) !== $end) {
+    71     2x              return null;
     72                 }
     73
+    74   164x          $at += 2;
+    75   164x          $name = null;
+    76   164x          $protocols = [];
     77
+    78   164x          while ($at < $end) {
+    79   164x              if ($at + 4 > $end) {
+    80     1x                  return null;
     81                     }
     82
+    83   163x              $type = self::number($record, $at, 2);
+    84   163x              $close = $at + 4 + self::number($record, $at + 2, 2);
+    85   163x              $at += 4;
     86
+    87   163x              if ($close > $end) {
+    88     1x                  return null;
     89                     }
     90
+    91   162x              if ($type === self::SERVER_NAME) {
+    92   160x                  $names = self::list($record, $at, $close, 2, 3);
     93
+    94   160x                  if ($names === null) {
+    95     5x                      return null;
     96                         }
     97
+    98   155x                  foreach ($names as $entry) {
+    99   155x                      if ($entry[0] === "\0") {
+   100   154x                          $host = substr($entry, 3);
+   101   154x                          $name = preg_match('/\A[A-Za-z0-9._-]{1,253}\z/', $host) === 1 ? strtolower($host) : null;
    102
+   103   154x                          break;
    104                             }
    105                         }
+   106   154x              } elseif ($type === self::ALPN) {
+   107    36x                  $offered = self::list($record, $at, $close, 1, 1);
    108
+   109    36x                  if ($offered === null) {
+   110     2x                      return null;
    111                         }
    112
+   113    34x                  foreach ($offered as $protocol) {
+   114    34x                      $protocols[] = substr($protocol, 1);
    115                         }
    116                     }
    117
+   118   155x              $at = $close;
    119                 }
    120
+   121   155x          return new self($name, $protocols);
    122             }
    123
    124             /** @return list<string>|null */
+   125   162x      private static function list(string $record, int $at, int $close, int $prefix, int $lead): ?array
    126             {
+   127   162x          if ($at + 2 > $close || $at + 2 + self::number($record, $at, 2) !== $close) {
+   128     2x              return null;
    129                 }
    130
+   131   160x          $at += 2;
+   132   160x          $entries = [];
    133
+   134   160x          while ($at < $close) {
+   135   159x              if ($at + $lead > $close) {
+   136     1x                  return null;
    137                     }
    138
+   139   158x              $length = self::number($record, $at + $lead - $prefix, $prefix);
+   140   158x              $next = $at + $lead + $length;
    141
+   142   158x              if ($length === 0 || $next > $close) {
+   143     3x                  return null;
    144                     }
    145
+   146   155x              $entries[] = substr($record, $at, $next - $at);
+   147   155x              $at = $next;
    148                 }
    149
+   150   156x          return $entries === [] ? null : $entries;
    151             }
    152
+   153   174x      private static function number(string $bytes, int $at, int $width): int
    154             {
+   155   174x          $value = 0;
    156
+   157   174x          for ($i = 0; $i < $width; ++$i) {
+   158   174x              $value = ($value << 8) | ord($bytes[$at + $i]);
    159                 }
    160
+   161   174x          return $value;
    162             }
    163         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
