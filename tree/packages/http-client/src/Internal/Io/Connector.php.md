[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connector.php`

# `packages/http-client/src/Internal/Io/Connector.php`

**100.0%** of lines covered: 40 of 40.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Io/Connector.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use Psr\Http\Message\UriInterface;
      8         use PsrComponents\Http\Client\Http2;
      9         use PsrComponents\Http\Client\Internal\TlsContext;
     10         use PsrComponents\Http\Client\NetworkFailure;
     11         use PsrComponents\Http\Client\Tls;
     12
     13         /**
     14          * @internal
     15          */
     16         final readonly class Connector
     17         {
+    18   561x      public static function origin(UriInterface $uri): string
     19             {
+    20   561x          $scheme = strtolower($uri->getScheme());
     21
+    22   561x          return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
     23             }
     24
+    25   459x      public static function open(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate): Connection
     26             {
+    27   459x          $secure = strtolower($uri->getScheme()) === 'https';
+    28   459x          $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
+    29   459x          $origin = self::origin($uri);
+    30   459x          $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? ($secure ? 443 : 80));
+    31   459x          $context = stream_context_create(['socket' => ['tcp_nodelay' => true]] + ($secure ? ['ssl' => TlsContext::options($tls, trim($uri->getHost(), '[]'), $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'])] : []));
+    32   459x          $socket = self::dial($address, $context, $connectDeadline, true);
     33
+    34   458x          if (!self::connected($socket, $connectTimeout, $connectDeadline)) {
+    35    35x              fclose($socket);
+    36    35x              $socket = self::dial($address, $context, $connectDeadline, false);
     37                 }
     38
+    39   447x          if (!$secure) {
+    40   425x              return new Connection($origin, $socket, $http2 === Http2::PriorKnowledge ? '2' : '1.1');
     41                 }
     42
+    43    22x          self::handshake($socket, $connectTimeout, $connectDeadline);
+    44    18x          return new Connection($origin, $socket, self::negotiatedH2(stream_get_meta_data($socket)['crypto'] ?? []) ? '2' : '1.1');
     45             }
     46
     47             /** @param array<array-key, mixed> $crypto */
+    48    18x      private static function negotiatedH2(array $crypto): bool
     49             {
+    50    18x          return ($crypto['alpn_protocol'] ?? null) === 'h2';
     51             }
     52
     53             /**
     54              * @param resource $context
     55              * @return resource
     56              */
+    57   459x      private static function dial(string $address, $context, Deadline $deadline, bool $async)
     58             {
+    59   459x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $deadline->remaining(), $async ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT : STREAM_CLIENT_CONNECT, $context));
     60
+    61   459x          if (!is_resource($socket)) {
+    62    12x              $detail = (string) $warning;
+    63    12x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     64
+    65    12x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
     66                 }
     67
+    68   458x          stream_set_blocking($socket, false);
+    69   458x          stream_set_read_buffer($socket, 0);
     70
+    71   458x          return $socket;
     72             }
     73
     74             /** @param resource $socket */
+    75   458x      private static function connected($socket, float $connectTimeout, Deadline $deadline): bool
     76             {
     77                 try {
+    78   458x              Loop::running()->writable($socket, $deadline);
+    79     1x          } catch (Failure) {
+    80     1x              fclose($socket);
     81
+    82     1x              throw new Failure(NetworkFailure::Connect, sprintf('the connection did not open within %s seconds', $connectTimeout));
     83                 }
     84
+    85   457x          return stream_socket_get_name($socket, true) !== false;
     86             }
     87
     88             /** @param resource $socket */
+    89    22x      private static function handshake($socket, float $connectTimeout, Deadline $deadline): void
     90             {
+    91    22x          while (true) {
+    92    22x              [$result, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
     93
+    94    22x              if ($result === true) {
+    95    18x                  return;
     96                     }
     97
+    98    22x              if ($result === false) {
+    99     2x                  fclose($socket);
    100
+   101     2x                  throw new Failure(NetworkFailure::Tls, $warning === null ? 'the TLS handshake failed' : str_replace('stream_socket_enable_crypto(): ', '', $warning));
    102                     }
    103
    104                     try {
+   105    22x                  Loop::running()->readable($socket, $deadline);
+   106     2x              } catch (Failure) {
+   107     2x                  fclose($socket);
    108
+   109     2x                  throw new Failure(NetworkFailure::Tls, sprintf('the TLS handshake did not finish within %s seconds', $connectTimeout));
    110                     }
    111                 }
    112             }
    113         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
