[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connector.php`

# `packages/http-client/src/Internal/Io/Connector.php`

**100.0%** of lines covered: 51 of 51.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Io/Connector.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |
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
      7         use Closure;
      8         use Psr\Http\Message\UriInterface;
      9         use PsrComponents\Http\Client\Http2;
     10         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     11         use PsrComponents\Http\Client\Internal\Quic\Driver;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
     13         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     14         use PsrComponents\Http\Client\Internal\TlsContext;
     15         use PsrComponents\Http\Client\NetworkFailure;
     16         use PsrComponents\Http\Client\Tls;
     17         use Throwable;
     18
     19         /**
     20          * @internal
     21          */
     22         final readonly class Connector
     23         {
+    24   716x      public static function origin(UriInterface $uri): string
     25             {
+    26   716x          $scheme = strtolower($uri->getScheme());
     27
+    28   716x          return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
     29             }
     30
+    31   494x      public static function open(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate): Connection
     32             {
+    33   494x          $secure = strtolower($uri->getScheme()) === 'https';
+    34   494x          $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
+    35   494x          $origin = self::origin($uri);
+    36   494x          $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? ($secure ? 443 : 80));
+    37   494x          $context = stream_context_create(['socket' => ['tcp_nodelay' => true]] + ($secure ? ['ssl' => TlsContext::options($tls, trim($uri->getHost(), '[]'), $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'])] : []));
+    38   494x          $socket = self::dial($address, $context, $connectDeadline, true);
     39
+    40   493x          if (!self::connected($socket, $connectTimeout, $connectDeadline)) {
+    41    39x              fclose($socket);
+    42    39x              $socket = self::dial($address, $context, $connectDeadline, false);
     43                 }
     44
+    45   478x          if (!$secure) {
+    46   425x              return new Connection($origin, $socket, $http2 === Http2::PriorKnowledge ? '2' : '1.1');
     47                 }
     48
+    49    53x          self::handshake($socket, $connectTimeout, $connectDeadline);
+    50    41x          return new Connection($origin, $socket, self::negotiatedH2(stream_get_meta_data($socket)['crypto'] ?? []) ? '2' : '1.1');
     51             }
     52
     53             /** @param (Closure(QuicConnection): void)|null $dialed */
+    54   147x      public static function quic(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, ?Closure $dialed = null): Connection
     55             {
+    56   147x          $host = $uri->getHost();
+    57   147x          $port = $uri->getPort() ?? 443;
+    58   147x          $quic = PhpQuicConnection::connect($host, $port, $tls, ['h3'], applicationError: ErrorCode::describe(...));
+    59   147x          $dialed?->__invoke($quic);
     60
     61                 try {
+    62   147x              Driver::until($quic, $quic->established(...), $deadline->earlier(Deadline::in($connectTimeout)));
+    63    25x          } catch (Throwable $error) {
+    64    25x              $quic->close(ErrorCode::NoError->value);
     65
+    66    25x              throw $error instanceof Failure && $error->failure === NetworkFailure::Timeout
+    67     6x                  ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d did not finish within %s seconds. Check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', $host, $port, $connectTimeout, $port))
+    68    25x                  : $error;
     69                 }
     70
+    71   122x          return new Connection(self::origin($uri), $quic->socket(), '3', $quic);
     72             }
     73
     74             /** @param array<array-key, mixed> $crypto */
+    75    41x      private static function negotiatedH2(array $crypto): bool
     76             {
+    77    41x          return ($crypto['alpn_protocol'] ?? null) === 'h2';
     78             }
     79
     80             /**
     81              * @param resource $context
     82              * @return resource
     83              */
+    84   494x      private static function dial(string $address, $context, Deadline $deadline, bool $async)
     85             {
+    86   494x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $deadline->remaining(), $async ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT : STREAM_CLIENT_CONNECT, $context));
     87
+    88   494x          if (!is_resource($socket)) {
+    89    16x              $detail = (string) $warning;
+    90    16x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     91
+    92    16x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
     93                 }
     94
+    95   493x          stream_set_blocking($socket, false);
+    96   493x          stream_set_read_buffer($socket, 0);
     97
+    98   493x          return $socket;
     99             }
    100
    101             /** @param resource $socket */
+   102   493x      private static function connected($socket, float $connectTimeout, Deadline $deadline): bool
    103             {
    104                 try {
+   105   493x              Loop::running()->writable($socket, $deadline);
+   106     1x          } catch (Failure) {
+   107     1x              fclose($socket);
    108
+   109     1x              throw new Failure(NetworkFailure::Connect, sprintf('the connection did not open within %s seconds', $connectTimeout));
    110                 }
    111
+   112   492x          return stream_socket_get_name($socket, true) !== false;
    113             }
    114
    115             /** @param resource $socket */
+   116    53x      private static function handshake($socket, float $connectTimeout, Deadline $deadline): void
    117             {
+   118    53x          while (true) {
+   119    53x              [$result, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
    120
+   121    53x              if ($result === true) {
+   122    41x                  return;
    123                     }
    124
+   125    53x              if ($result === false) {
+   126     2x                  fclose($socket);
    127
+   128     2x                  throw new Failure(NetworkFailure::Tls, $warning === null ? 'the TLS handshake failed' : str_replace('stream_socket_enable_crypto(): ', '', $warning));
    129                     }
    130
    131                     try {
+   132    53x                  Loop::running()->readable($socket, $deadline);
+   133    10x              } catch (Failure) {
+   134     9x                  fclose($socket);
    135
+   136     9x                  throw new Failure(NetworkFailure::Tls, sprintf('the TLS handshake did not finish within %s seconds', $connectTimeout));
    137                     }
    138                 }
    139             }
    140         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
