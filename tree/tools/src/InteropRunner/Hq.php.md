[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [InteropRunner](README.md) / `Hq.php`

# `tools/src/InteropRunner/Hq.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/tools/src/InteropRunner/Hq.php) at `76e303a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#60 fix\(tools\): harden the QUIC Interop Runner client's error handling and tests](https://github.com/psr-components/psr-components/pull/60) |
| 2026-12-22 | added | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Tools\InteropRunner;
      6
      7         use Closure;
      8         use LogicException;
      9         use PsrComponents\Http\Client\Internal\Io\Deadline;
     10         use PsrComponents\Http\Client\Internal\Io\Failure;
     11         use PsrComponents\Http\Client\Internal\Quic\Driver;
     12         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     13         use RuntimeException;
     14         use SplFileObject;
     15
     16         final class Hq
     17         {
     18             private const int LOCAL_ERROR = 0;
     19
     20             public static int $mostOpenFiles = 0;
     21
     22             public static int $mostActiveStreams = 0;
     23
     24             /** @var list<array{string, string, string}> */
     25             private array $pending;
     26
     27             /** @var array<int, array{string, string, string}> */
     28             private array $active = [];
     29
     30             /** @var array<int, SplFileObject> */
     31             private array $files = [];
     32
     33             /**
     34              * @param list<array{string, string, string}> $files
     35              * @param Closure(string, ?string): void $settle
     36              */
+    37    16x      private function __construct(private readonly QuicConnection $quic, array $files, private readonly Closure $settle)
     38             {
+    39    16x          $this->pending = $files;
     40             }
     41
     42             /**
     43              * @param list<array{string, string, string}> $files
     44              * @param Closure(string, ?string): void $settle
     45              */
+    46    16x      public static function download(QuicConnection $quic, array $files, Deadline $deadline, Closure $settle): void
     47             {
+    48    16x          $download = new self($quic, $files, $settle);
     49
     50                 try {
+    51    16x              Driver::until($quic, $download->advance(...), $deadline);
+    52     1x          } catch (Failure $failure) {
+    53     1x              $download->fail($failure);
     54                 }
     55             }
     56
+    57    16x      private function advance(): bool
     58             {
+    59    16x          while ($this->pending !== [] && ($id = $this->quic->openBidirectional()) !== null) {
+    60    16x              [$url, $path, $target] = array_shift($this->pending);
+    61    16x              $this->active[$id] = [$url, 'GET ' . $path . "\r\n", $target];
     62                 }
     63
+    64    16x          self::$mostActiveStreams = max(self::$mostActiveStreams, \count($this->active));
     65
+    66    16x          foreach ($this->active as $id => [$url, $request, $target]) {
+    67    16x              if ($request !== '') {
+    68    16x                  $this->active[$id][1] = substr($request, $this->quic->write($id, $request, true));
     69                     }
     70
+    71    16x              $error = $this->receive($id, $target);
     72
+    73    16x              if ($error !== null || $this->quic->finished($id)) {
+    74    16x                  unset($this->active[$id], $this->files[$id]);
+    75    16x                  ($this->settle)($url, $error);
     76                     }
     77                 }
     78
+    79    16x          return $this->pending === [] && $this->active === [];
     80             }
     81
+    82    16x      private function receive(int $id, string $target): ?string
     83             {
+    84    16x          $reset = $this->quic->resetReceived($id);
     85
+    86    16x          if ($reset !== null) {
+    87     2x              return \sprintf('the server reset the stream with error code 0x%x', $reset);
     88                 }
     89
     90                 try {
+    91    16x              $data = $this->quic->read($id);
     92
+    93    16x              if ($data !== '') {
+    94    16x                  $written = $this->file($id, $target)->fwrite($data);
     95
+    96    15x                  if ($written !== \strlen($data)) {
+    97     1x                      throw new RuntimeException(\sprintf('wrote %d of %d bytes to %s', (int) $written, \strlen($data), $target));
     98                         }
     99                     }
    100
+   101    16x              if ($this->quic->finished($id)) {
+   102    16x                  $this->file($id, $target);
    103                     }
+   104     4x          } catch (RuntimeException|LogicException $error) {
+   105     4x              if (!$this->quic->finished($id)) {
+   106     2x                  $this->quic->stop($id, self::LOCAL_ERROR);
    107                     }
    108
+   109     4x              return $error->getMessage();
    110                 }
    111
+   112    16x          return null;
    113             }
    114
+   115    16x      private function file(int $id, string $target): SplFileObject
    116             {
+   117    16x          $file = $this->files[$id] ??= new SplFileObject($target, 'wb');
+   118    15x          self::$mostOpenFiles = max(self::$mostOpenFiles, \count($this->files));
    119
+   120    15x          return $file;
    121             }
    122
+   123     1x      private function fail(Failure $failure): void
    124             {
+   125     1x          $unsettled = [...array_values($this->active), ...$this->pending];
+   126     1x          $this->active = [];
+   127     1x          $this->files = [];
+   128     1x          $this->pending = [];
    129
+   130     1x          foreach ($unsettled as [$url]) {
+   131     1x              ($this->settle)($url, $failure->getMessage());
    132                 }
    133             }
    134         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
