[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [log](../README.md) / [src](README.md) / `Logger.php`

# `packages/log/src/Logger.php`

**100.0%** of lines covered: 54 of 54.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/log/src/Logger.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Log;
      6
      7         use Override;
      8         use Psr\Clock\ClockInterface;
      9         use Psr\Log\LoggerInterface;
     10         use PsrComponents\Clock\SystemClock;
     11         use PsrComponents\Log\Exceptions\InvalidStream;
     12         use PsrComponents\Log\Exceptions\StreamNotOpened;
     13         use PsrComponents\Log\Internal\Escaper;
     14         use PsrComponents\Log\Internal\Interpolator;
     15         use PsrComponents\Log\Internal\LevelMethods;
     16         use PsrComponents\Log\Internal\Normalizer;
     17         use Stringable;
     18         use ValueError;
     19
     20         final class Logger implements LoggerInterface
     21         {
     22             use LevelMethods;
     23
     24             private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
     25
     26             /** @var resource|closed-resource */
     27             private $stream;
     28
     29             private readonly ?string $path;
     30
     31             private readonly int $threshold;
     32
+    33    39x      public function __construct(
     34                 mixed $stream = 'php://stderr',
     35                 LogLevel|string $level = LogLevel::Debug,
     36                 private readonly Format $format = Format::Line,
     37                 private readonly ClockInterface $clock = new SystemClock(),
     38             ) {
+    39    39x          $this->threshold = LogLevel::parse($level)->severity();
     40
+    41    39x          if (is_string($stream)) {
+    42     5x              $this->stream = self::open($stream);
+    43     2x              $this->path = $stream;
     44
+    45     2x              return;
     46                 }
     47
+    48    35x          if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
+    49     2x              throw new InvalidStream(get_debug_type($stream));
     50                 }
     51
+    52    33x          $meta = stream_get_meta_data($stream);
     53
+    54    33x          if (strpbrk($meta['mode'], 'waxc+') === false) {
+    55     1x              throw new StreamNotOpened($meta['uri'] ?? 'stream', 'it is open for reading only; open it with mode "a" or "w", or pass a path');
     56                 }
     57
+    58    32x          $this->stream = $stream;
+    59    32x          $this->path = null;
     60             }
     61
+    62     1x      public function __clone()
     63             {
+    64     1x          if ($this->path !== null) {
+    65     1x              $this->stream = self::open($this->path);
     66                 }
     67             }
     68
+    69    33x      public function __destruct()
     70             {
+    71    33x          if ($this->path !== null && is_resource($this->stream)) {
+    72     2x              fclose($this->stream);
     73                 }
     74             }
     75
     76             /** @param array<array-key, mixed> $context */
     77             #[Override]
+    78    32x      public function log(mixed $level, string|Stringable $message, array $context = []): void
     79             {
+    80    32x          $level = LogLevel::parse($level);
     81
+    82    31x          if ($level->severity() > $this->threshold || !is_resource($this->stream)) {
+    83     4x              return;
     84                 }
     85
+    86    30x          $time = $this->clock->now()->format('Y-m-d\TH:i:s.uP');
+    87    30x          $text = Interpolator::interpolate((string) $message, $context);
     88
+    89    30x          if ($this->format === Format::Json) {
+    90    18x              $record = Escaper::unicode(json_encode([
+    91    18x                  'time' => $time,
+    92    18x                  'level' => $level->value,
+    93    18x                  'message' => $text,
+    94    18x                  'context' => Normalizer::context($context),
+    95    18x              ], self::JSON));
     96                 } else {
+    97    13x              $record = $time . ' ' . strtoupper($level->value) . ' ' . Escaper::line($text)
+    98    13x                  . ($context === [] ? '' : ' ' . Escaper::line(json_encode(Normalizer::context($context), self::JSON)));
     99                 }
    100
+   101    30x          set_error_handler(static fn(): bool => true);
    102
    103                 try {
+   104    30x              fwrite($this->stream, $record . "\n");
    105                 } finally {
+   106    30x              restore_error_handler();
    107                 }
    108             }
    109
    110             /** @return resource */
+   111     5x      private static function open(string $path)
    112             {
+   113     5x          if ($path === '') {
+   114     1x              throw new StreamNotOpened($path, 'the path is empty; pass a file path or an open stream');
    115                 }
    116
+   117     4x          $error = null;
+   118     4x          $hint = '; check that the directory exists and that PHP can write to it';
+   119     4x          set_error_handler(static function (int $level, string $message) use (&$error): bool {
+   120     1x              $error ??= $message;
    121
+   122     1x              return true;
+   123     4x          });
    124
    125                 try {
+   126     4x              $stream = fopen($path, 'a');
+   127     1x          } catch (ValueError $exception) {
+   128     1x              $error ??= $exception->getMessage();
+   129     1x              $hint = '';
+   130     1x              $stream = false;
    131                 } finally {
+   132     4x              restore_error_handler();
    133                 }
    134
+   135     4x          if ($stream === false) {
+   136     2x              $error ??= 'fopen() failed';
    137
+   138     2x              foreach (['fopen(): ', "fopen({$path}): ", 'Failed to open stream: '] as $prefix) {
+   139     2x                  if (str_starts_with($error, $prefix)) {
+   140     2x                      $error = substr($error, strlen($prefix));
    141                         }
    142                     }
    143
+   144     2x              throw new StreamNotOpened($path, rtrim($error, '.') . $hint);
    145                 }
    146
+   147     2x          return $stream;
    148             }
    149         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
