[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Quic](README.md) / `Failures.php`

# `packages/http-client/src/Internal/Quic/Failures.php`

**100.0%** of lines covered: 21 of 21.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/packages/http-client/src/Internal/Quic/Failures.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | added | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic;
      6
      7         use Closure;
      8         use PsrComponents\Http\Client\Internal\Io\Failure;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
     10         use PsrComponents\Http\Client\Internal\Tls13\Alert;
     11         use PsrComponents\Http\Client\NetworkFailure;
     12
     13         /**
     14          * @internal
     15          */
     16         final class Failures
     17         {
     18             private const int MAX_REASON_LENGTH = 256;
     19
+    20    31x      public static function local(int $code, string $message): Failure
     21             {
+    22    31x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($code), $code, $message));
     23             }
     24
+    25    35x      public static function handshake(int $alert, string $message): Failure
     26             {
+    27    35x          $known = Alert::tryFrom($alert);
+    28    35x          $reason = $message;
     29
+    30    35x          if ($alert === Alert::NoApplicationProtocol->value) {
+    31    18x              $reason = rtrim($reason, '.') . '. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.';
     32                 }
     33
+    34    35x          return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $alert, $known instanceof Alert ? $known->name : (string) $alert, $reason));
     35             }
     36
+    37    20x      public static function versionNegotiation(): Failure
     38             {
+    39    20x          return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
     40             }
     41
     42             /** @param (Closure(int): string)|null $applicationError */
+    43    53x      public static function peerClosed(bool $application, int $code, string $reason, ?Closure $applicationError = null): Failure
     44             {
+    45    53x          return new Failure(NetworkFailure::Closed, sprintf('the server closed the QUIC connection with %s: %s. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.', self::code($application, $code, $applicationError), self::reason($reason)));
     46             }
     47
     48             /** @param (Closure(int): string)|null $applicationError */
+    49   106x      public static function closed(int $code, string $reason, ?Closure $applicationError = null): Failure
     50             {
+    51   106x          return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code, $applicationError), self::reason($reason)));
     52             }
     53
+    54    24x      public static function idle(int $nanoseconds, bool $replied): Failure
     55             {
+    56    24x          $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');
     57
+    58    24x          return $replied
+    59    23x              ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
+    60    24x              : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
     61             }
     62
+    63    18x      public static function statelessReset(): Failure
     64             {
+    65    18x          return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
     66             }
     67
+    68    20x      public static function unreachable(): Failure
     69             {
+    70    20x          return new Failure(NetworkFailure::Closed, 'the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.');
     71             }
     72
+    73    37x      public static function refused(int $port): Failure
     74             {
+    75    37x          return new Failure(NetworkFailure::Connect, sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $port));
     76             }
     77
+    78    14x      public static function resolve(string $host, string $detail): Failure
     79             {
+    80    14x          return new Failure(NetworkFailure::Resolve, sprintf('getaddrinfo for %s failed: %s', $host, $detail));
     81             }
     82
+    83    13x      public static function dial(string $host, int $port, string $detail): Failure
     84             {
+    85    13x          return new Failure(NetworkFailure::Connect, sprintf('Unable to connect to udp://%s:%d (%s)', $host, $port, $detail));
     86             }
     87
     88             /** @param (Closure(int): string)|null $applicationError */
+    89   147x      private static function code(bool $application, int $code, ?Closure $applicationError): string
     90             {
+    91   147x          return $application ? ($applicationError instanceof Closure ? $applicationError($code) : sprintf('application error 0x%x', $code)) : sprintf('%s (0x%x)', self::name($code), $code);
     92             }
     93
+    94   147x      private static function reason(string $reason): string
     95             {
+    96   147x          return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
     97             }
     98
+    99    37x      private static function name(int $code): string
    100             {
+   101    37x          return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
    102             }
    103         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
