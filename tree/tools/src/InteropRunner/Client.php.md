[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [InteropRunner](README.md) / `Client.php`

# `tools/src/InteropRunner/Client.php`

**100.0%** of lines covered: 37 of 37.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/tools/src/InteropRunner/Client.php) at `b4a5ccf`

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
      7         use Closure;
      8         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
      9         use PsrComponents\Http\Client\Internal\Io\Deadline;
     10         use PsrComponents\Http\Client\Internal\Io\Failure;
     11         use PsrComponents\Http\Client\Internal\Io\Loop;
     12         use PsrComponents\Http\Client\Internal\Quic\Driver;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
     15         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     16         use PsrComponents\Http\Client\Tls;
     17         use PsrComponents\Http\Message\Uri;
     18         use SplFileObject;
     19
     20         final readonly class Client
     21         {
     22             public const int SUCCEEDED = 0;
     23
     24             public const int FAILED = 1;
     25
     26             public const int UNSUPPORTED = 127;
     27
     28             private const float TIMEOUT_SECONDS = 300.0;
     29
     30             private const int HTTPS_PORT = 443;
     31
     32             private const string UNFINISHED = 'the download never finished';
     33
     34             /** @param Closure(string): void $log */
+    35    20x      public function __construct(private Closure $log, private float $timeout = self::TIMEOUT_SECONDS) {}
     36
     37             /** @param array<string, string> $environment */
+    38    20x      public function run(array $environment): int
     39             {
+    40    20x          $testcase = $environment['TESTCASE'] ?? '';
+    41    20x          $plan = Plan::for($testcase);
     42
+    43    20x          if (!$plan instanceof Plan) {
+    44     8x              ($this->log)('unsupported test case ' . $testcase);
     45
+    46     8x              return self::UNSUPPORTED;
     47                 }
     48
+    49    12x          $keyLog = ($environment['SSLKEYLOGFILE'] ?? '') === '' ? null : new SplFileObject($environment['SSLKEYLOGFILE'], 'ab');
+    50    12x          $interop = $plan->interop($keyLog instanceof SplFileObject ? static function (string $line) use ($keyLog): void {
+    51     1x              $keyLog->fwrite($line);
+    52     1x              $keyLog->fflush();
+    53    12x          } : null);
+    54    12x          $connections = self::connections($environment['REQUESTS'] ?? '', rtrim($environment['DOWNLOADS'] ?? '/downloads', '/'), $plan->perConnection);
+    55    12x          $succeeded = new Loop()->run(fn(): bool => array_reduce($connections, fn(bool $succeeded, array $connection): bool => $this->report($this->fetch($plan, $interop, ...$connection)) && $succeeded, true));
     56
+    57    12x          return $succeeded ? self::SUCCEEDED : self::FAILED;
     58             }
     59
     60             /** @return list<array{string, int, list<array{string, string, string}>}> */
+    61    12x      private static function connections(string $requests, string $downloads, bool $perConnection): array
     62             {
+    63    12x          $connections = [];
     64
+    65    12x          foreach (array_filter(explode(' ', $requests), static fn(string $url): bool => $url !== '') as $index => $url) {
+    66    12x              $uri = new Uri($url);
+    67    12x              $host = $uri->getHost();
+    68    12x              $port = $uri->getPort() ?? self::HTTPS_PORT;
+    69    12x              $path = $uri->getPath() === '' ? '/' : $uri->getPath();
+    70    12x              $key = $perConnection ? (string) $index : $host . ':' . $port;
+    71    12x              $connections[$key] ??= [$host, $port, []];
+    72    12x              $connections[$key][2][] = [$url, $path, $downloads . $path];
     73                 }
     74
+    75    12x          return array_values($connections);
     76             }
     77
     78             /** @param array<string, ?string> $outcomes */
+    79    12x      private function report(array $outcomes): bool
     80             {
+    81    12x          foreach ($outcomes as $url => $error) {
+    82    12x              ($this->log)($url . ': ' . ($error === null ? 'downloaded' : 'failed: ' . $error));
     83                 }
     84
+    85    12x          return !\in_array(false, array_map(is_null(...), $outcomes), true);
     86             }
     87
     88             /**
     89              * @param list<array{string, string, string}> $files
     90              * @return array<string, ?string>
     91              */
+    92    12x      private function fetch(Plan $plan, Interop $interop, string $host, int $port, array $files): array
     93             {
+    94    12x          $deadline = Deadline::in($this->timeout);
+    95    12x          $quic = null;
     96
     97                 try {
+    98    12x              $quic = PhpQuicConnection::connect($host, $port, Tls::insecure(), [$plan->alpn], null, $plan->alpn === Plan::H3 ? ErrorCode::describe(...) : null, $interop);
+    99    12x              Driver::until($quic, $quic->established(...), $deadline);
    100
+   101    12x              $outcomes = $plan->alpn === Plan::H3 ? H3::download($quic, $host . ':' . $port, $files, $deadline) : Hq::download($quic, $files, $deadline);
    102
+   103    12x              return array_replace(array_fill_keys(array_column($files, 0), self::UNFINISHED), $outcomes);
+   104     1x          } catch (Failure $failure) {
+   105     1x              return array_fill_keys(array_column($files, 0), $failure->getMessage());
    106                 } finally {
+   107    12x              if ($quic instanceof QuicConnection) {
+   108    12x                  $quic->close($plan->alpn === Plan::H3 ? ErrorCode::NoError->value : 0);
    109                     }
    110                 }
    111             }
    112         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
