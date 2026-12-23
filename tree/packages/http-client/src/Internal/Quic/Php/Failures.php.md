[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Failures.php`

# `packages/http-client/src/Internal/Quic/Php/Failures.php`

**100.0%** of lines covered: 17 of 17.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Quic/Php/Failures.php) at `76e303a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#58 fix\(http-client\): keep responses through a QUIC stateless reset and notice an unreachable server](https://github.com/psr-components/psr-components/pull/58) |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |
| 2026-12-21 | added | 100.0% | [#55 feat\(http-client\): QUIC v1 transport in PHP for HTTP/3](https://github.com/psr-components/psr-components/pull/55) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic\Php;
      6
      7         use Closure;
      8         use PsrComponents\Http\Client\Internal\Io\Failure;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     10         use PsrComponents\Http\Client\Internal\Tls13\Alert;
     11         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     12         use PsrComponents\Http\Client\NetworkFailure;
     13
     14         /**
     15          * @internal
     16          */
     17         final class Failures
     18         {
     19             private const int MAX_REASON_LENGTH = 256;
     20
+    21    16x      public static function local(ProtocolError $error): Failure
     22             {
+    23    16x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($error->getCode()), $error->getCode(), $error->getMessage()));
     24             }
     25
+    26    15x      public static function handshake(HandshakeFailure $failure): Failure
     27             {
+    28    15x          $reason = $failure->getMessage();
     29
+    30    15x          if ($failure->alert === Alert::NoApplicationProtocol) {
+    31     4x              $reason = rtrim($reason, '.') . '. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.';
     32                 }
     33
+    34    15x          return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $failure->alert->value, $failure->alert->name, $reason));
     35             }
     36
+    37     3x      public static function versionNegotiation(): Failure
     38             {
+    39     3x          return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
     40             }
     41
     42             /** @param (Closure(int): string)|null $applicationError */
+    43    40x      public static function peerClosed(ConnectionClose $close, ?Closure $applicationError = null): Failure
     44             {
+    45    40x          return new Failure(NetworkFailure::Closed, sprintf('the server closed the QUIC connection with %s: %s. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.', self::code($close->application, $close->code, $applicationError), self::reason($close->reason)));
     46             }
     47
     48             /** @param (Closure(int): string)|null $applicationError */
+    49    87x      public static function closed(int $code, string $reason, ?Closure $applicationError = null): Failure
     50             {
+    51    87x          return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code, $applicationError), self::reason($reason)));
     52             }
     53
+    54    11x      public static function idle(int $nanoseconds, bool $replied): Failure
     55             {
+    56    11x          $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');
     57
+    58    11x          return $replied
+    59    10x              ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
+    60    11x              : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
     61             }
     62
+    63     6x      public static function statelessReset(): Failure
     64             {
+    65     6x          return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
     66             }
     67
+    68     4x      public static function unreachable(): Failure
     69             {
+    70     4x          return new Failure(NetworkFailure::Closed, 'the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.');
     71             }
     72
     73             /** @param (Closure(int): string)|null $applicationError */
+    74   127x      private static function code(bool $application, int $code, ?Closure $applicationError): string
     75             {
+    76   127x          return $application ? ($applicationError instanceof Closure ? $applicationError($code) : sprintf('application error 0x%x', $code)) : sprintf('%s (0x%x)', self::name($code), $code);
     77             }
     78
+    79   127x      private static function reason(string $reason): string
     80             {
+    81   127x          return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
     82             }
     83
+    84    22x      private static function name(int $code): string
     85             {
+    86    22x          return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
     87             }
     88         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
