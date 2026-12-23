[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [InteropRunner](README.md) / `Client.php`

# `tools/src/InteropRunner/Client.php`

**100.0%** of lines covered: 62 of 62.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/tools/src/InteropRunner/Client.php) at `76e303a`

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
      8         use InvalidArgumentException;
      9         use LogicException;
     10         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     11         use PsrComponents\Http\Client\Internal\Io\Deadline;
     12         use PsrComponents\Http\Client\Internal\Io\Failure;
     13         use PsrComponents\Http\Client\Internal\Io\Loop;
     14         use PsrComponents\Http\Client\Internal\Quic\Driver;
     15         use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
     16         use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
     17         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     18         use PsrComponents\Http\Client\Tls;
     19         use PsrComponents\Http\Message\Uri;
     20         use RuntimeException;
     21         use SplFileObject;
     22
     23         final readonly class Client
     24         {
     25             public const int SUCCEEDED = 0;
     26
     27             public const int FAILED = 1;
     28
     29             public const int UNSUPPORTED = 127;
     30
     31             private const float TIMEOUT_SECONDS = 300.0;
     32
     33             private const int HTTPS_PORT = 443;
     34
     35             private const string UNFINISHED = 'the download never finished';
     36
     37             /** @param Closure(string): void $log */
+    38    40x      public function __construct(private Closure $log, private float $timeout = self::TIMEOUT_SECONDS) {}
     39
     40             /** @param array<string, string> $environment */
+    41    40x      public function run(array $environment): int
     42             {
+    43    40x          $testcase = $environment['TESTCASE'] ?? '';
+    44    40x          $plan = Plan::for($testcase);
     45
+    46    40x          if (!$plan instanceof Plan) {
+    47     8x              ($this->log)('unsupported test case ' . $testcase);
     48
+    49     8x              return self::UNSUPPORTED;
     50                 }
     51
     52                 try {
+    53    32x              $connections = self::connections($environment['REQUESTS'] ?? '', rtrim($environment['DOWNLOADS'] ?? '/downloads', '/'), $plan->perConnection);
+    54     5x          } catch (InvalidArgumentException $error) {
+    55     5x              ($this->log)('invalid URL in REQUESTS: ' . $error->getMessage());
     56
+    57     5x              return self::FAILED;
     58                 }
     59
     60                 try {
+    61    27x              $keyLog = ($environment['SSLKEYLOGFILE'] ?? '') === '' ? null : new SplFileObject($environment['SSLKEYLOGFILE'], 'ab');
+    62     2x          } catch (RuntimeException|LogicException $error) {
+    63     2x              ($this->log)('cannot open SSLKEYLOGFILE ' . $environment['SSLKEYLOGFILE'] . ': ' . $error->getMessage());
     64
+    65     2x              return self::FAILED;
     66                 }
     67
+    68    25x          $interop = $plan->interop($keyLog instanceof SplFileObject ? static function (string $line) use ($keyLog): void {
+    69     1x              $keyLog->fwrite($line);
+    70     1x              $keyLog->fflush();
+    71    25x          } : null);
     72
+    73    25x          $succeeded = new Loop()->run(function () use ($connections, $plan, $interop): bool {
+    74    25x              $succeeded = true;
     75
+    76    25x              foreach ($connections as $connection) {
+    77    25x                  if (!$this->fetch($plan, $interop, ...$connection)) {
+    78    12x                      $succeeded = false;
     79                         }
     80                     }
     81
+    82    25x              return $succeeded;
+    83    25x          });
     84
+    85    25x          return $succeeded ? self::SUCCEEDED : self::FAILED;
     86             }
     87
     88             /** @return list<array{string, int, list<array{string, string, string}>}> */
+    89    32x      private static function connections(string $requests, string $downloads, bool $perConnection): array
     90             {
+    91    32x          $connections = [];
     92
+    93    32x          $parts = preg_split('/\s+/', trim($requests), -1, PREG_SPLIT_NO_EMPTY);
+    94    32x          $urls = $parts === false ? [] : array_values(array_unique($parts));
     95
+    96    32x          foreach ($urls as $index => $url) {
+    97    32x              $uri = new Uri($url);
+    98    30x              $host = $uri->getHost();
     99
+   100    30x              if ($host === '') {
+   101     3x                  throw new InvalidArgumentException(\sprintf('"%s" has no host; give each request as an absolute https URL.', $url));
    102                     }
    103
+   104    28x              $port = $uri->getPort() ?? self::HTTPS_PORT;
+   105    28x              $path = $uri->getPath() === '' ? '/' : $uri->getPath();
+   106    28x              $key = $perConnection ? (string) $index : $host . ':' . $port;
+   107    28x              $connections[$key] ??= [$host, $port, []];
+   108    28x              $connections[$key][2][] = [$url, $path, $downloads . $path];
    109                 }
    110
+   111    27x          return array_values($connections);
    112             }
    113
    114             /** @param list<array{string, string, string}> $files */
+   115    25x      private function fetch(Plan $plan, Interop $interop, string $host, int $port, array $files): bool
    116             {
+   117    25x          $succeeded = true;
+   118    25x          $unsettled = array_fill_keys(array_column($files, 0), true);
+   119    25x          $settle = function (string $url, ?string $error) use (&$succeeded, &$unsettled): void {
+   120    25x              unset($unsettled[$url]);
+   121    25x              $succeeded = $succeeded && $error === null;
+   122    25x              ($this->log)($url . ': ' . ($error === null ? 'downloaded' : 'failed: ' . $error));
+   123    25x          };
+   124    25x          $deadline = Deadline::in($this->timeout);
+   125    25x          $quic = null;
+   126    25x          $reason = self::UNFINISHED;
    127
    128                 try {
+   129    25x              $quic = PhpQuicConnection::connect($host, $port, Tls::insecure(), [$plan->alpn], null, $plan->h3() ? ErrorCode::describe(...) : null, $interop);
+   130    25x              Driver::until($quic, $quic->established(...), $deadline);
    131
+   132    25x              if ($plan->h3()) {
+   133     9x                  H3::download($quic, $host . ':' . $port, $files, $deadline, $settle);
    134                     } else {
+   135    25x                  Hq::download($quic, $files, $deadline, $settle);
    136                     }
+   137     1x          } catch (Failure $failure) {
+   138     1x              $reason = $failure->getMessage();
    139                 } finally {
+   140    25x              if ($quic instanceof QuicConnection) {
+   141    25x                  $quic->close($plan->h3() ? ErrorCode::NoError->value : 0);
    142                     }
    143                 }
    144
+   145    25x          foreach (array_keys($unsettled) as $url) {
+   146     1x              $settle($url, $reason);
    147                 }
    148
+   149    25x          return $succeeded;
    150             }
    151         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
