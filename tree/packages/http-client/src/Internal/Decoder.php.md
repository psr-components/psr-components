[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Decoder.php`

# `packages/http-client/src/Internal/Decoder.php`

**100.0%** of lines covered: 56 of 56.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Decoder.php) at `715b950`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use Closure;
      8         use InflateContext;
      9         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     10         use PsrComponents\Http\Client\Internal\Io\Quietly;
     11
     12         /**
     13          * @internal
     14          */
     15         final class Decoder
     16         {
     17             public const int SLICE = 4096;
     18
     19             private ?InflateContext $context = null;
     20
     21             private string $pending = '';
     22
     23             private bool $received = false;
     24
     25             private int $fed = 0;
     26
     27             private bool $ended = false;
     28
     29             private string $tail = '';
     30
+    31    30x      private function __construct(private readonly bool $gzip) {}
     32
+    33   490x      public static function for(string $coding): ?self
     34             {
+    35   490x          return match (strtolower(trim($coding))) {
+    36    23x              'gzip', 'x-gzip' => new self(true),
+    37     7x              'deflate' => new self(false),
+    38   490x              default => null,
     39                 };
     40             }
     41
     42             /** @param Closure(string): void $sink */
+    43    29x      public function push(string $bytes, Closure $sink): void
     44             {
+    45    29x          $this->received = $this->received || $bytes !== '';
     46
+    47    29x          if (!$this->context instanceof InflateContext) {
+    48    29x              $this->pending .= $bytes;
     49
+    50    29x              if (!$this->gzip && strlen($this->pending) < 2) {
+    51     4x                  return;
     52                     }
     53
+    54    28x              $bytes = $this->pending;
+    55    28x              $this->pending = '';
+    56    28x              $this->context = $this->start($bytes);
     57                 }
     58
+    59    28x          $this->inflate($this->context, $bytes, $sink);
     60             }
     61
     62             /** @param Closure(string): void $sink */
+    63    19x      public function finish(Closure $sink): void
     64             {
+    65    19x          if (!$this->received) {
+    66     1x              return;
     67                 }
     68
+    69    18x          if (!$this->context instanceof InflateContext) {
+    70     1x              $this->context = $this->start($this->pending);
+    71     1x              $this->inflate($this->context, $this->pending, $sink);
+    72     1x              $this->pending = '';
     73                 }
     74
+    75    18x          if ($this->tail !== '') {
+    76     1x              throw self::trailing();
     77                 }
     78
+    79    17x          if (!$this->ended) {
+    80     3x              throw new Malformed('the response body could not be decompressed: it ended before the compressed stream did');
     81                 }
     82             }
     83
+    84    29x      private function start(string $head): InflateContext
     85             {
+    86    29x          $wrapped = strlen($head) >= 2 && (ord($head[0]) & 0x0F) === 8 && ((ord($head[0]) << 8) | ord($head[1])) % 31 === 0;
+    87    29x          $context = inflate_init($this->gzip ? ZLIB_ENCODING_GZIP : ($wrapped ? ZLIB_ENCODING_DEFLATE : ZLIB_ENCODING_RAW));
     88
+    89    29x          return $context instanceof InflateContext ? $context : throw new Malformed('the response body could not be decompressed: zlib could not start');
     90             }
     91
     92             /** @param Closure(string): void $sink */
+    93    29x      private function inflate(InflateContext $context, string $bytes, Closure $sink): void
     94             {
+    95    29x          $at = 0;
+    96    29x          $length = strlen($bytes);
     97
+    98    29x          while ($at < $length) {
+    99    29x              if ($this->ended) {
+   100    10x                  $this->tail .= substr($bytes, $at);
    101
+   102    10x                  if (!$this->gzip || (strlen($this->tail) >= 2 && !str_starts_with($this->tail, "\x1f\x8b"))) {
+   103     5x                      throw self::trailing();
    104                         }
    105
+   106     7x                  if (strlen($this->tail) < 2) {
+   107     6x                      return;
    108                         }
    109
+   110     4x                  $context = $this->start($this->tail);
+   111     4x                  $this->context = $context;
+   112     4x                  $bytes = $this->tail;
+   113     4x                  $length = strlen($bytes);
+   114     4x                  $at = 0;
+   115     4x                  $this->tail = '';
+   116     4x                  $this->fed = 0;
+   117     4x                  $this->ended = false;
    118                     }
    119
+   120    29x              $slice = substr($bytes, $at, self::SLICE);
+   121    29x              [$out, $warning] = Quietly::run(static fn(): string|false => inflate_add($context, $slice, ZLIB_SYNC_FLUSH));
    122
+   123    29x              if ($out === false) {
+   124     2x                  throw new Malformed('the response body could not be decompressed: ' . str_replace('inflate_add(): ', '', (string) $warning));
    125                     }
    126
+   127    28x              $sink($out);
    128
+   129    28x              if (inflate_get_status($context) === ZLIB_STREAM_END) {
+   130    23x                  $at += inflate_get_read_len($context) - $this->fed;
+   131    23x                  $this->ended = true;
    132
+   133    23x                  continue;
    134                     }
    135
+   136    19x              $this->fed += strlen($slice);
+   137    19x              $at += strlen($slice);
    138                 }
    139             }
    140
+   141     6x      private static function trailing(): Malformed
    142             {
+   143     6x          return new Malformed('the response body could not be decompressed: it has data after the end of the compressed stream');
    144             }
    145         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
