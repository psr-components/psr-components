[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connector.php`

# `packages/http-client/src/Internal/Io/Connector.php`

**100.0%** of lines covered: 60 of 60.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Io/Connector.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
     12         use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
     13         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     14         use PsrComponents\Http\Client\Internal\TlsContext;
     15         use PsrComponents\Http\Client\NetworkFailure;
     16         use PsrComponents\Http\Client\Tls;
     17
     18         /**
     19          * @internal
     20          */
     21         final readonly class Connector
     22         {
+    23   787x      public static function origin(UriInterface $uri): string
     24             {
+    25   787x          $scheme = strtolower($uri->getScheme());
     26
+    27   787x          return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
     28             }
     29
+    30   545x      public static function open(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate): Connection
     31             {
+    32   545x          $secure = strtolower($uri->getScheme()) === 'https';
+    33   545x          $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
+    34   545x          $origin = self::origin($uri);
+    35   545x          $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? ($secure ? 443 : 80));
+    36   545x          $context = stream_context_create(['socket' => ['tcp_nodelay' => true]] + ($secure ? ['ssl' => TlsContext::options($tls, trim($uri->getHost(), '[]'), $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'])] : []));
+    37   545x          $socket = self::dial($address, $context, $connectDeadline, true);
     38
+    39   544x          if (!self::connected($socket, $connectTimeout, $connectDeadline)) {
+    40    42x              fclose($socket);
+    41    42x              $socket = self::dial($address, $context, $connectDeadline, false);
     42                 }
     43
+    44   528x          if (!$secure) {
+    45   466x              return new Connection($origin, $socket, $http2 === Http2::PriorKnowledge ? '2' : '1.1');
     46                 }
     47
+    48    62x          self::handshake($socket, $connectTimeout, $connectDeadline);
+    49    48x          return new Connection($origin, $socket, self::negotiatedH2(stream_get_meta_data($socket)['crypto'] ?? []) ? '2' : '1.1');
     50             }
     51
     52             /** @param (Closure(QuicConnection): void)|null $dialed */
+    53   173x      public static function quic(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, ?Closure $dialed = null): Connection
     54             {
+    55   173x          $host = $uri->getHost();
+    56   173x          $port = $uri->getPort() ?? 443;
+    57   173x          $quic = Engine::connect(Engine::loaded(), $host, $port, $tls, ['h3'], ErrorCode::describe(...));
+    58   173x          $dialed?->__invoke($quic);
     59
+    60   173x          $established = false;
     61
     62                 try {
+    63   173x              Driver::until($quic, $quic->established(...), $deadline->earlier(Deadline::in($connectTimeout)));
+    64   140x              $established = true;
+    65    34x          } catch (Failure $error) {
+    66    23x              throw $error->failure === NetworkFailure::Timeout
+    67     6x                  ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d did not finish within %s seconds. Check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', $host, $port, $connectTimeout, $port))
+    68    23x                  : $error;
     69                 } finally {
+    70   173x              if (!$established) {
+    71    34x                  self::abandon($quic);
     72                     }
     73                 }
     74
+    75   140x          return new Connection(self::origin($uri), $quic->socket(), '3', $quic);
     76             }
     77
     78             /** @param array<array-key, mixed> $crypto */
+    79    48x      private static function negotiatedH2(array $crypto): bool
     80             {
+    81    48x          return ($crypto['alpn_protocol'] ?? null) === 'h2';
     82             }
     83
     84             /**
     85              * @param resource $context
     86              * @return resource
     87              */
+    88   545x      private static function dial(string $address, $context, Deadline $deadline, bool $async)
     89             {
+    90   545x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $deadline->remaining(), $async ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT : STREAM_CLIENT_CONNECT, $context));
     91
+    92   545x          if (!is_resource($socket)) {
+    93    16x              $detail = (string) $warning;
+    94    16x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     95
+    96    16x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
     97                 }
     98
+    99   544x          stream_set_blocking($socket, false);
+   100   544x          stream_set_read_buffer($socket, 0);
    101
+   102   544x          return $socket;
    103             }
    104
    105             /** @param resource $socket */
+   106   546x      private static function connected($socket, float $connectTimeout, Deadline $deadline): bool
    107             {
+   108   546x          if (!self::waited($socket, static fn(): bool => Ready::writable($socket, $deadline->remaining()))) {
+   109     1x              fclose($socket);
    110
+   111     1x              throw new Failure(NetworkFailure::Connect, sprintf('the connection did not open within %s seconds', $connectTimeout));
    112                 }
    113
+   114   542x          return stream_socket_get_name($socket, true) !== false;
    115             }
    116
    117             /** @param resource $socket */
+   118    63x      private static function handshake($socket, float $connectTimeout, Deadline $deadline): void
    119             {
+   120    63x          while (true) {
+   121    63x              [$result, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));
    122
+   123    63x              if ($result === true) {
+   124    48x                  return;
    125                     }
    126
+   127    63x              if ($result === false) {
+   128     2x                  fclose($socket);
    129
+   130     2x                  throw new Failure(NetworkFailure::Tls, $warning === null ? 'the TLS handshake failed' : str_replace('stream_socket_enable_crypto(): ', '', $warning));
    131                     }
    132
+   133    63x              if (!self::waited($socket, static fn(): bool => Ready::readable($socket, $deadline->remaining()))) {
+   134     9x                  fclose($socket);
    135
+   136     9x                  throw new Failure(NetworkFailure::Tls, sprintf('the TLS handshake did not finish within %s seconds', $connectTimeout));
    137                     }
    138                 }
    139             }
    140
+   141    35x      private static function abandon(QuicConnection $quic): void
    142             {
    143                 try {
+   144    35x              $quic->close(ErrorCode::NoError->value);
+   145     1x          } catch (Failure) {
    146                 }
    147             }
    148
    149             /**
    150              * @param resource $socket
    151              * @param Closure(): bool $wait
    152              */
+   153   547x      private static function waited($socket, Closure $wait): bool
    154             {
+   155   547x          $returned = false;
    156
    157                 try {
+   158   547x              $ready = $wait();
+   159   543x              $returned = true;
    160
+   161   543x              return $ready;
    162                 } finally {
+   163   547x              if (!$returned) {
+   164     9x                  fclose($socket);
    165                     }
    166                 }
    167             }
    168         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
