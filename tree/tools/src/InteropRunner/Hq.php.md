[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [InteropRunner](README.md) / `Hq.php`

# `tools/src/InteropRunner/Hq.php`

**100.0%** of lines covered: 35 of 35.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/tools/src/InteropRunner/Hq.php) at `b4a5ccf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
      7         use PsrComponents\Http\Client\Internal\Io\Deadline;
      8         use PsrComponents\Http\Client\Internal\Io\Failure;
      9         use PsrComponents\Http\Client\Internal\Quic\Driver;
     10         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     11         use SplFileObject;
     12
     13         final class Hq
     14         {
     15             public static int $mostOpenFiles = 0;
     16
     17             public static int $mostActiveStreams = 0;
     18
     19             /** @var list<array{string, string, string}> */
     20             private array $pending;
     21
     22             /** @var array<int, array{string, string, string}> */
     23             private array $active = [];
     24
     25             /** @var array<int, SplFileObject> */
     26             private array $files = [];
     27
     28             /** @var array<string, ?string> */
     29             private array $outcomes = [];
     30
     31             /** @param list<array{string, string, string}> $files */
+    32    10x      private function __construct(private readonly QuicConnection $quic, array $files)
     33             {
+    34    10x          $this->pending = $files;
     35             }
     36
     37             /**
     38              * @param list<array{string, string, string}> $files
     39              * @return array<string, ?string>
     40              */
+    41    10x      public static function download(QuicConnection $quic, array $files, Deadline $deadline): array
     42             {
+    43    10x          $download = new self($quic, $files);
     44
     45                 try {
+    46    10x              Driver::until($quic, $download->advance(...), $deadline);
+    47     1x          } catch (Failure $failure) {
+    48     1x              $download->fail($failure);
     49                 }
     50
+    51    10x          return $download->outcomes;
     52             }
     53
+    54    10x      private function advance(): bool
     55             {
+    56    10x          while ($this->pending !== [] && ($id = $this->quic->openBidirectional()) !== null) {
+    57    10x              [$url, $path, $target] = array_shift($this->pending);
+    58    10x              $this->active[$id] = [$url, 'GET ' . $path . "\r\n", $target];
     59                 }
     60
+    61    10x          self::$mostActiveStreams = max(self::$mostActiveStreams, \count($this->active));
     62
+    63    10x          foreach ($this->active as $id => [$url, $request, $target]) {
+    64    10x              if ($request !== '') {
+    65    10x                  $this->active[$id][1] = substr($request, $this->quic->write($id, $request, true));
     66                     }
     67
+    68    10x              $reset = $this->quic->resetReceived($id);
     69
+    70    10x              $error = $reset === null ? $this->store($id, $target, $this->quic->read($id)) : \sprintf('the server reset the stream with error code 0x%x', $reset);
     71
+    72    10x              if ($error === null && $this->quic->finished($id)) {
+    73     9x                  $this->file($id, $target);
     74                     }
     75
+    76    10x              if ($error !== null || $this->quic->finished($id)) {
+    77    10x                  unset($this->active[$id], $this->files[$id]);
+    78    10x                  $this->outcomes[$url] = $error;
     79                     }
     80                 }
     81
+    82    10x          return $this->pending === [] && $this->active === [];
     83             }
     84
+    85    10x      private function store(int $id, string $target, string $data): ?string
     86             {
+    87    10x          if ($data === '') {
+    88    10x              return null;
     89                 }
     90
+    91    10x          $written = $this->file($id, $target)->fwrite($data);
     92
+    93    10x          return $written === \strlen($data) ? null : \sprintf('wrote %d of %d bytes to %s', (int) $written, \strlen($data), $target);
     94             }
     95
+    96    10x      private function file(int $id, string $target): SplFileObject
     97             {
+    98    10x          $file = $this->files[$id] ??= new SplFileObject($target, 'wb');
+    99    10x          self::$mostOpenFiles = max(self::$mostOpenFiles, \count($this->files));
    100
+   101    10x          return $file;
    102             }
    103
+   104     1x      private function fail(Failure $failure): void
    105             {
+   106     1x          foreach ($this->active as [$url]) {
+   107     1x              $this->outcomes[$url] = $failure->getMessage();
    108                 }
    109
+   110     1x          foreach ($this->pending as [$url]) {
+   111     1x              $this->outcomes[$url] = $failure->getMessage();
    112                 }
    113
+   114     1x          $this->active = [];
+   115     1x          $this->files = [];
+   116     1x          $this->pending = [];
    117             }
    118         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
