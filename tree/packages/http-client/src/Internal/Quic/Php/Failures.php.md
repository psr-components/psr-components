[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Failures.php`

# `packages/http-client/src/Internal/Quic/Php/Failures.php`

**100.0%** of lines covered: 13 of 13.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Failures.php) at `999cced`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
      7         use PsrComponents\Http\Client\Internal\Io\Failure;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
      9         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     10         use PsrComponents\Http\Client\NetworkFailure;
     11
     12         /**
     13          * @internal
     14          */
     15         final class Failures
     16         {
     17             private const int MAX_REASON_LENGTH = 256;
     18
+    19    16x      public static function local(ProtocolError $error): Failure
     20             {
+    21    16x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($error->getCode()), $error->getCode(), $error->getMessage()));
     22             }
     23
+    24     5x      public static function handshake(HandshakeFailure $failure): Failure
     25             {
+    26     5x          return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $failure->alert->value, $failure->alert->name, $failure->getMessage()));
     27             }
     28
+    29     2x      public static function versionNegotiation(): Failure
     30             {
+    31     2x          return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
     32             }
     33
+    34    10x      public static function peerClosed(ConnectionClose $close): Failure
     35             {
+    36    10x          return new Failure(NetworkFailure::Closed, sprintf('the server closed the QUIC connection with %s: %s. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.', self::code($close->application, $close->code), self::reason($close->reason)));
     37             }
     38
+    39     6x      public static function closed(int $code, string $reason): Failure
     40             {
+    41     6x          return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code), self::reason($reason)));
     42             }
     43
+    44    11x      public static function idle(int $nanoseconds, bool $replied): Failure
     45             {
+    46    11x          $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');
     47
+    48    11x          return $replied
+    49    10x              ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
+    50    11x              : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
     51             }
     52
+    53     2x      public static function statelessReset(): Failure
     54             {
+    55     2x          return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
     56             }
     57
+    58    16x      private static function code(bool $application, int $code): string
     59             {
+    60    16x          return $application ? sprintf('application error 0x%x', $code) : sprintf('%s (0x%x)', self::name($code), $code);
     61             }
     62
+    63    16x      private static function reason(string $reason): string
     64             {
+    65    16x          return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
     66             }
     67
+    68    22x      private static function name(int $code): string
     69             {
+    70    22x          return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
     71             }
     72         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
