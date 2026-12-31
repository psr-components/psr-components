[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [InteropRunner](README.md) / `Client.php`

# `tools/src/InteropRunner/Client.php`

**100.0%** of lines covered: 68 of 68.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/tools/src/InteropRunner/Client.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
     10         use PsrComponents\Async\Runtime;
     11         use PsrComponents\Dns\ResolverInterface;
     12         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     13         use PsrComponents\Http\Client\Internal\Io\Deadline;
     14         use PsrComponents\Http\Client\Internal\Io\Dial;
     15         use PsrComponents\Http\Client\Internal\Io\Failure;
     16         use PsrComponents\Http\Client\Internal\Io\Resolvers;
     17         use PsrComponents\Http\Client\Internal\Quic\Driver;
     18         use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
     19         use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
     20         use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
     21         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     22         use PsrComponents\Http\Client\Tls;
     23         use PsrComponents\Http\Message\Uri;
     24         use RuntimeException;
     25         use SplFileObject;
     26
     27         final readonly class Client
     28         {
     29             public const int SUCCEEDED = 0;
     30
     31             public const int FAILED = 1;
     32
     33             public const int UNSUPPORTED = 127;
     34
     35             private const float TIMEOUT_SECONDS = 300.0;
     36
     37             private const int HTTPS_PORT = 443;
     38
     39             private const string UNFINISHED = 'the download never finished';
     40
     41             private const string EXTENSION_TESTCASE = 'http3';
     42
     43             /** @param Closure(string): void $log */
+    44    44x      public function __construct(private Closure $log, private float $timeout = self::TIMEOUT_SECONDS, private ?int $extension = null, private ?ResolverInterface $resolver = null) {}
     45
     46             /** @param array<string, string> $environment */
+    47    44x      public function run(array $environment): int
     48             {
+    49    44x          $testcase = $environment['TESTCASE'] ?? '';
     50
+    51    44x          if ($this->extension !== null && $testcase !== self::EXTENSION_TESTCASE) {
+    52     1x              ($this->log)('the extension image runs only the http3 case');
     53
+    54     1x              return self::UNSUPPORTED;
     55                 }
     56
+    57    43x          $plan = Plan::for($testcase);
     58
+    59    43x          if (!$plan instanceof Plan) {
+    60     8x              ($this->log)('unsupported test case ' . $testcase);
     61
+    62     8x              return self::UNSUPPORTED;
     63                 }
     64
     65                 try {
+    66    35x              $connections = self::connections($environment['REQUESTS'] ?? '', rtrim($environment['DOWNLOADS'] ?? '/downloads', '/'), $plan->perConnection);
+    67     5x          } catch (InvalidArgumentException $error) {
+    68     5x              ($this->log)('invalid URL in REQUESTS: ' . $error->getMessage());
     69
+    70     5x              return self::FAILED;
     71                 }
     72
     73                 try {
+    74    30x              $keyLog = $this->extension !== null || ($environment['SSLKEYLOGFILE'] ?? '') === '' ? null : new SplFileObject($environment['SSLKEYLOGFILE'], 'ab');
+    75     2x          } catch (RuntimeException|LogicException $error) {
+    76     2x              ($this->log)('cannot open SSLKEYLOGFILE ' . $environment['SSLKEYLOGFILE'] . ': ' . $error->getMessage());
     77
+    78     2x              return self::FAILED;
     79                 }
     80
+    81    28x          $interop = $plan->interop($keyLog instanceof SplFileObject ? static function (string $line) use ($keyLog): void {
+    82     1x              $keyLog->fwrite($line);
+    83     1x              $keyLog->fflush();
+    84    28x          } : null);
     85
+    86    28x          $succeeded = new Runtime()->run(function () use ($connections, $plan, $interop): bool {
+    87    28x              $succeeded = true;
     88
+    89    28x              foreach ($connections as $connection) {
+    90    28x                  if (!$this->fetch($plan, $interop, ...$connection)) {
+    91    14x                      $succeeded = false;
     92                         }
     93                     }
     94
+    95    28x              return $succeeded;
+    96    28x          });
     97
+    98    28x          return $succeeded ? self::SUCCEEDED : self::FAILED;
     99             }
    100
    101             /** @return list<array{string, int, list<array{string, string, string}>}> */
+   102    35x      private static function connections(string $requests, string $downloads, bool $perConnection): array
    103             {
+   104    35x          $connections = [];
    105
+   106    35x          $parts = preg_split('/\s+/', trim($requests), -1, PREG_SPLIT_NO_EMPTY);
+   107    35x          $urls = $parts === false ? [] : array_values(array_unique($parts));
    108
+   109    35x          foreach ($urls as $index => $url) {
+   110    35x              $uri = new Uri($url);
+   111    33x              $host = $uri->getHost();
    112
+   113    33x              if ($host === '') {
+   114     3x                  throw new InvalidArgumentException(\sprintf('"%s" has no host; give each request as an absolute https URL.', $url));
    115                     }
    116
+   117    31x              $port = $uri->getPort() ?? self::HTTPS_PORT;
+   118    31x              $path = $uri->getPath() === '' ? '/' : $uri->getPath();
+   119    31x              $key = $perConnection ? (string) $index : $host . ':' . $port;
+   120    31x              $connections[$key] ??= [$host, $port, []];
+   121    31x              $connections[$key][2][] = [$url, $path, $downloads . $path];
    122                 }
    123
+   124    30x          return array_values($connections);
    125             }
    126
    127             /** @param list<array{string, string, string}> $files */
+   128    28x      private function fetch(Plan $plan, Interop $interop, string $host, int $port, array $files): bool
    129             {
+   130    28x          $succeeded = true;
+   131    28x          $unsettled = array_fill_keys(array_column($files, 0), true);
+   132    28x          $settle = function (string $url, ?string $error) use (&$succeeded, &$unsettled): void {
+   133    28x              unset($unsettled[$url]);
+   134    28x              $succeeded = $succeeded && $error === null;
+   135    28x              ($this->log)($url . ': ' . ($error === null ? 'downloaded' : 'failed: ' . $error));
+   136    28x          };
+   137    28x          $deadline = Deadline::in($this->timeout);
+   138    28x          $quic = null;
+   139    28x          $reason = self::UNFINISHED;
    140
    141                 try {
+   142    28x              $address = Dial::to(new Uri('https://' . $host . ':' . $port . '/'), $this->timeout, $deadline)->addresses($this->resolver ?? Resolvers::shared())[0];
+   143    27x              $quic = $this->extension === null
+   144    26x                  ? PhpQuicConnection::connect($address, $host, $port, Tls::insecure(), [$plan->alpn], null, $plan->h3() ? ErrorCode::describe(...) : null, $interop)
+   145     1x                  : Engine::connect($this->extension, $address, $host, $port, Tls::insecure(), [$plan->alpn], ErrorCode::describe(...));
+   146    26x              Driver::until($quic, $quic->established(...), $deadline);
    147
+   148    26x              if ($plan->h3()) {
+   149    10x                  H3::download($quic, $host . ':' . $port, $files, $deadline, $settle);
    150                     } else {
+   151    26x                  Hq::download($quic, $files, $deadline, $settle);
    152                     }
+   153     3x          } catch (Failure $failure) {
+   154     3x              $reason = $failure->getMessage();
    155                 } finally {
+   156    28x              if ($quic instanceof QuicConnection) {
+   157    26x                  $quic->close($plan->h3() ? ErrorCode::NoError->value : 0);
    158                     }
    159                 }
    160
+   161    28x          foreach (array_keys($unsettled) as $url) {
+   162     3x              $settle($url, $reason);
    163                 }
    164
+   165    28x          return $succeeded;
    166             }
    167         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
