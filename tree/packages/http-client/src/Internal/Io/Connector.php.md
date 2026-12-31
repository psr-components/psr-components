[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connector.php`

# `packages/http-client/src/Internal/Io/Connector.php`

**100.0%** of lines covered: 26 of 26.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Io/Connector.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
      9         use PsrComponents\Async\Net\Connection as NetConnection;
     10         use PsrComponents\Async\Net\TlsInfo;
     11         use PsrComponents\Dns\ResolverInterface;
     12         use PsrComponents\Http\Client\Http2;
     13         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     14         use PsrComponents\Http\Client\Internal\Quic\Driver;
     15         use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
     16         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     17         use PsrComponents\Http\Client\Internal\Quote;
     18         use PsrComponents\Http\Client\Internal\TlsClients;
     19         use PsrComponents\Http\Client\NetworkFailure;
     20         use PsrComponents\Http\Client\Tls;
     21
     22         /**
     23          * @internal
     24          */
     25         final readonly class Connector
     26         {
+    27   793x      public static function origin(UriInterface $uri): string
     28             {
+    29   793x          $scheme = strtolower($uri->getScheme());
     30
+    31   793x          return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
     32             }
     33
+    34   536x      public static function open(UriInterface $uri, Tls $tls, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate): Connection
     35             {
+    36   536x          return self::opened($uri, Dial::tcp($uri, $tls, self::alpn($http2), $resolver, $connectTimeout, $deadline), $http2);
     37             }
     38
     39             /** @return list<string> */
+    40   571x      public static function alpn(Http2 $http2): array
     41             {
+    42   571x          return $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'];
     43             }
     44
+    45   523x      public static function opened(UriInterface $uri, NetConnection $connection, Http2 $http2): Connection
     46             {
+    47   523x          $negotiated = $connection->tls?->alpn;
     48
+    49   523x          return new Connection(self::origin($uri), $connection, $negotiated === 'h2' || (!$connection->tls instanceof TlsInfo && $http2 === Http2::PriorKnowledge) ? '2' : '1.1');
     50             }
     51
     52             /**
     53              * @param (Closure(QuicConnection): void)|null $dialed
     54              * @param (Closure(string, string, int, Tls, list<string>, Closure(int): string): QuicConnection)|null $transport
     55              */
+    56   152x      public static function quic(UriInterface $uri, Tls $tls, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline, ?Closure $dialed = null, ?Closure $transport = null): Connection
     57             {
+    58   152x          $dial = Dial::to($uri, $connectTimeout, $deadline);
     59
+    60   148x          return self::handshake($uri, $dial, $dial->addresses($resolver)[0], $tls, $dialed, $transport);
     61             }
     62
     63             /**
     64              * @param (Closure(QuicConnection): void)|null $dialed
     65              * @param (Closure(string, string, int, Tls, list<string>, Closure(int): string): QuicConnection)|null $transport
     66              */
+    67   188x      public static function handshake(UriInterface $uri, Dial $dial, string $address, Tls $tls, ?Closure $dialed = null, ?Closure $transport = null): Connection
     68             {
+    69   188x          $left = $dial->ensureTimeLeft([$address]);
+    70   186x          $host = TlsClients::certificateHost($dial->host);
+    71   186x          $quic = $transport instanceof Closure
+    72     7x              ? $transport($address, $host, $dial->port, $tls, ['h3'], ErrorCode::describe(...))
+    73   179x              : Engine::connect(Engine::loaded(), $address, $host, $dial->port, $tls, ['h3'], ErrorCode::describe(...));
+    74   183x          $dialed?->__invoke($quic);
     75
+    76   183x          $established = false;
     77
     78                 try {
+    79   183x              Driver::until($quic, $quic->established(...), $dial->deadline);
+    80   142x              $established = true;
+    81    42x          } catch (Failure $error) {
+    82    29x              throw $error->failure === NetworkFailure::Timeout
+    83     9x                  ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d%s did not finish: %s, or check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', Quote::text($dial->host), $dial->port, $address === $dial->host ? '' : " ({$address})", $dial->afterLookup($left), $dial->port))
+    84    29x                  : $error;
     85                 } finally {
+    86   183x              if (!$established) {
+    87    42x                  self::abandon($quic);
     88                     }
     89                 }
     90
+    91   142x          return new Connection(self::origin($uri), $quic, '3');
     92             }
     93
+    94    43x      private static function abandon(QuicConnection $quic): void
     95             {
     96                 try {
+    97    43x              $quic->close(ErrorCode::NoError->value);
+    98     1x          } catch (Failure) {
     99                 }
    100             }
    101         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
