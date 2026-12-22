[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connector.php`

# `packages/http-client/src/Internal/Io/Connector.php`

**100.0%** of lines covered: 50 of 50.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Io/Connector.php) at `ec97527`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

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
      9         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     10         use PsrComponents\Http\Client\Internal\Quic\Driver;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
     12         use PsrComponents\Http\Client\Internal\TlsContext;
     13         use PsrComponents\Http\Client\NetworkFailure;
     14         use PsrComponents\Http\Client\Tls;
     15         use Throwable;
     16
     17         /**
     18          * @internal
     19          */
     20         final readonly class Connector
     21         {
+    22   675x      public static function origin(UriInterface $uri): string
     23             {
+    24   675x          $scheme = strtolower($uri->getScheme());
     25
+    26   675x          return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
     27             }
     28
+    29   460x      public static function open(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate): Connection
     30             {
+    31   460x          $secure = strtolower($uri->getScheme()) === 'https';
+    32   460x          $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
+    33   460x          $origin = self::origin($uri);
+    34   460x          $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? ($secure ? 443 : 80));
+    35   460x          $context = stream_context_create(['socket' => ['tcp_nodelay' => true]] + ($secure ? ['ssl' => TlsContext::options($tls, trim($uri->getHost(), '[]'), $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'])] : []));
+    36   460x          $socket = self::dial($address, $context, $connectDeadline, true);
     37
+    38   459x          if (!self::connected($socket, $connectTimeout, $connectDeadline)) {
+    39    36x              fclose($socket);
+    40    36x              $socket = self::dial($address, $context, $connectDeadline, false);
     41                 }
     42
+    43   447x          if (!$secure) {
+    44   425x              return new Connection($origin, $socket, $http2 === Http2::PriorKnowledge ? '2' : '1.1');
     45                 }
     46
+    47    22x          self::handshake($socket, $connectTimeout, $connectDeadline);
+    48    18x          return new Connection($origin, $socket, self::negotiatedH2(stream_get_meta_data($socket)['crypto'] ?? []) ? '2' : '1.1');
     49             }
     50
+    51   112x      public static function quic(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline): Connection
     52             {
+    53   112x          $host = $uri->getHost();
+    54   112x          $port = $uri->getPort() ?? 443;
+    55   112x          $quic = PhpQuicConnection::connect($host, $port, $tls, ['h3'], applicationError: ErrorCode::describe(...));
     56
     57                 try {
+    58   112x              Driver::until($quic, $quic->established(...), $deadline->earlier(Deadline::in($connectTimeout)));
+    59     7x          } catch (Throwable $error) {
+    60     7x              $quic->close(ErrorCode::NoError->value);
     61
+    62     7x              throw $error instanceof Failure && $error->failure === NetworkFailure::Timeout
+    63     2x                  ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d did not finish within %s seconds. Check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', $host, $port, $connectTimeout, $port))
+    64     7x                  : $error;
     65                 }
     66
+    67   105x          return new Connection(self::origin($uri), $quic->socket(), '3', $quic);
     68             }
     69
     70             /** @param array<array-key, mixed> $crypto */
+    71    18x      private static function negotiatedH2(array $crypto): bool
     72             {
+    73    18x          return ($crypto['alpn_protocol'] ?? null) === 'h2';
     74             }
     75
     76             /**
     77              * @param resource $context
     78              * @return resource
     79              */
+    80   460x      private static function dial(string $address, $context, Deadline $deadline, bool $async)
     81             {
+    82   460x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $deadline->remaining(), $async ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT : STREAM_CLIENT_CONNECT, $context));
     83
+    84   460x          if (!is_resource($socket)) {
+    85    13x              $detail = (string) $warning;
+    86    13x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     87
+    88    13x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
     89                 }
     90
+    91   459x          stream_set_blocking($socket, false);
+    92   459x          stream_set_read_buffer($socket, 0);
     93
+    94   459x          return $socket;
     95             }
     96
     97             /** @param resource $socket */
+    98   459x      private static function connected($socket, float $connectTimeout, Deadline $deadline): bool
     99             {
    100                 try {
+   101   459x              Loop::running()->writable($socket, $deadline);
+   102     1x          } catch (Failure) {
+   103     1x              fclose($socket);
    104
+   105     1x              throw new Failure(NetworkFailure::Connect, sprintf('the connection did not open within %s seconds', $connectTimeout));
    106                 }
    107
+   108   458x          return stream_socket_get_name($socket, true) !== false;
    109             }
    110
    111             /** @param resource $socket */
+   112    22x      private static function handshake($socket, float $connectTimeout, Deadline $deadline): void
    113             {
+   114    22x          while (true) {
+   115    22x              [$result, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
    116
+   117    22x              if ($result === true) {
+   118    18x                  return;
    119                     }
    120
+   121    22x              if ($result === false) {
+   122     2x                  fclose($socket);
    123
+   124     2x                  throw new Failure(NetworkFailure::Tls, $warning === null ? 'the TLS handshake failed' : str_replace('stream_socket_enable_crypto(): ', '', $warning));
    125                     }
    126
    127                     try {
+   128    22x                  Loop::running()->readable($socket, $deadline);
+   129     2x              } catch (Failure) {
+   130     2x                  fclose($socket);
    131
+   132     2x                  throw new Failure(NetworkFailure::Tls, sprintf('the TLS handshake did not finish within %s seconds', $connectTimeout));
    133                     }
    134                 }
    135             }
    136         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
