[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [InteropRunner](README.md) / `Client.php`

# `tools/src/InteropRunner/Client.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/tools/src/InteropRunner/Client.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |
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
     15         use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
     16         use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
     17         use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
     18         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     19         use PsrComponents\Http\Client\Tls;
     20         use PsrComponents\Http\Message\Uri;
     21         use RuntimeException;
     22         use SplFileObject;
     23
     24         final readonly class Client
     25         {
     26             public const int SUCCEEDED = 0;
     27
     28             public const int FAILED = 1;
     29
     30             public const int UNSUPPORTED = 127;
     31
     32             private const float TIMEOUT_SECONDS = 300.0;
     33
     34             private const int HTTPS_PORT = 443;
     35
     36             private const string UNFINISHED = 'the download never finished';
     37
     38             private const string EXTENSION_TESTCASE = 'http3';
     39
     40             /** @param Closure(string): void $log */
+    41    42x      public function __construct(private Closure $log, private float $timeout = self::TIMEOUT_SECONDS, private ?int $extension = null) {}
     42
     43             /** @param array<string, string> $environment */
+    44    42x      public function run(array $environment): int
     45             {
+    46    42x          $testcase = $environment['TESTCASE'] ?? '';
     47
+    48    42x          if ($this->extension !== null && $testcase !== self::EXTENSION_TESTCASE) {
+    49     1x              ($this->log)('the extension image runs only the http3 case');
     50
+    51     1x              return self::UNSUPPORTED;
     52                 }
     53
+    54    41x          $plan = Plan::for($testcase);
     55
+    56    41x          if (!$plan instanceof Plan) {
+    57     8x              ($this->log)('unsupported test case ' . $testcase);
     58
+    59     8x              return self::UNSUPPORTED;
     60                 }
     61
     62                 try {
+    63    33x              $connections = self::connections($environment['REQUESTS'] ?? '', rtrim($environment['DOWNLOADS'] ?? '/downloads', '/'), $plan->perConnection);
+    64     5x          } catch (InvalidArgumentException $error) {
+    65     5x              ($this->log)('invalid URL in REQUESTS: ' . $error->getMessage());
     66
+    67     5x              return self::FAILED;
     68                 }
     69
     70                 try {
+    71    28x              $keyLog = $this->extension !== null || ($environment['SSLKEYLOGFILE'] ?? '') === '' ? null : new SplFileObject($environment['SSLKEYLOGFILE'], 'ab');
+    72     2x          } catch (RuntimeException|LogicException $error) {
+    73     2x              ($this->log)('cannot open SSLKEYLOGFILE ' . $environment['SSLKEYLOGFILE'] . ': ' . $error->getMessage());
     74
+    75     2x              return self::FAILED;
     76                 }
     77
+    78    26x          $interop = $plan->interop($keyLog instanceof SplFileObject ? static function (string $line) use ($keyLog): void {
+    79     1x              $keyLog->fwrite($line);
+    80     1x              $keyLog->fflush();
+    81    26x          } : null);
     82
+    83    26x          $succeeded = new Loop()->run(function () use ($connections, $plan, $interop): bool {
+    84    26x              $succeeded = true;
     85
+    86    26x              foreach ($connections as $connection) {
+    87    26x                  if (!$this->fetch($plan, $interop, ...$connection)) {
+    88    13x                      $succeeded = false;
     89                         }
     90                     }
     91
+    92    26x              return $succeeded;
+    93    26x          });
     94
+    95    26x          return $succeeded ? self::SUCCEEDED : self::FAILED;
     96             }
     97
     98             /** @return list<array{string, int, list<array{string, string, string}>}> */
+    99    33x      private static function connections(string $requests, string $downloads, bool $perConnection): array
    100             {
+   101    33x          $connections = [];
    102
+   103    33x          $parts = preg_split('/\s+/', trim($requests), -1, PREG_SPLIT_NO_EMPTY);
+   104    33x          $urls = $parts === false ? [] : array_values(array_unique($parts));
    105
+   106    33x          foreach ($urls as $index => $url) {
+   107    33x              $uri = new Uri($url);
+   108    31x              $host = $uri->getHost();
    109
+   110    31x              if ($host === '') {
+   111     3x                  throw new InvalidArgumentException(\sprintf('"%s" has no host; give each request as an absolute https URL.', $url));
    112                     }
    113
+   114    29x              $port = $uri->getPort() ?? self::HTTPS_PORT;
+   115    29x              $path = $uri->getPath() === '' ? '/' : $uri->getPath();
+   116    29x              $key = $perConnection ? (string) $index : $host . ':' . $port;
+   117    29x              $connections[$key] ??= [$host, $port, []];
+   118    29x              $connections[$key][2][] = [$url, $path, $downloads . $path];
    119                 }
    120
+   121    28x          return array_values($connections);
    122             }
    123
    124             /** @param list<array{string, string, string}> $files */
+   125    26x      private function fetch(Plan $plan, Interop $interop, string $host, int $port, array $files): bool
    126             {
+   127    26x          $succeeded = true;
+   128    26x          $unsettled = array_fill_keys(array_column($files, 0), true);
+   129    26x          $settle = function (string $url, ?string $error) use (&$succeeded, &$unsettled): void {
+   130    26x              unset($unsettled[$url]);
+   131    26x              $succeeded = $succeeded && $error === null;
+   132    26x              ($this->log)($url . ': ' . ($error === null ? 'downloaded' : 'failed: ' . $error));
+   133    26x          };
+   134    26x          $deadline = Deadline::in($this->timeout);
+   135    26x          $quic = null;
+   136    26x          $reason = self::UNFINISHED;
    137
    138                 try {
+   139    26x              $quic = $this->extension === null
+   140    25x                  ? PhpQuicConnection::connect($host, $port, Tls::insecure(), [$plan->alpn], null, $plan->h3() ? ErrorCode::describe(...) : null, $interop)
+   141     1x                  : Engine::connect($this->extension, $host, $port, Tls::insecure(), [$plan->alpn], ErrorCode::describe(...));
+   142    25x              Driver::until($quic, $quic->established(...), $deadline);
    143
+   144    25x              if ($plan->h3()) {
+   145     9x                  H3::download($quic, $host . ':' . $port, $files, $deadline, $settle);
    146                     } else {
+   147    25x                  Hq::download($quic, $files, $deadline, $settle);
    148                     }
+   149     2x          } catch (Failure $failure) {
+   150     2x              $reason = $failure->getMessage();
    151                 } finally {
+   152    26x              if ($quic instanceof QuicConnection) {
+   153    25x                  $quic->close($plan->h3() ? ErrorCode::NoError->value : 0);
    154                     }
    155                 }
    156
+   157    26x          foreach (array_keys($unsettled) as $url) {
+   158     2x              $settle($url, $reason);
    159                 }
    160
+   161    26x          return $succeeded;
    162             }
    163         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
