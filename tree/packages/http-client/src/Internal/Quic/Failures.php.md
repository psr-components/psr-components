[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Quic](README.md) / `Failures.php`

# `packages/http-client/src/Internal/Quic/Failures.php`

**100.0%** of lines covered: 29 of 29.

[View on GitHub](https://github.com/psr-components/psr-components/blob/5ff0aaf89540e8647b1a402976094ffea830cc80/packages/http-client/src/Internal/Quic/Failures.php) at `5ff0aaf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#87 fix\(http-client\): refuse undialable targets, and survive a spoofed refusal or a closed socket](https://github.com/psr-components/psr-components/pull/87) |
| 2026-12-25 | no change | 100.0% | [#80 fix\(http-client\): fail the handshake, not the caller, on a cookie it cannot echo](https://github.com/psr-components/psr-components/pull/80) |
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
     12         use Throwable;
     13
     14         /**
     15          * @internal
     16          */
     17         final class Failures
     18         {
     19             private const int MAX_REASON_LENGTH = 256;
     20
+    21    38x      public static function local(int $code, string $message): Failure
     22             {
+    23    38x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($code), $code, $message));
     24             }
     25
+    26     2x      public static function internal(Throwable $error): Failure
     27             {
+    28     2x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with INTERNAL_ERROR (0x1) on an error of its own while it read a packet (%s: %s). This is a defect in psr-components/http-client; please report it.', $error::class, $error->getMessage()), previous: $error);
     29             }
     30
+    31    45x      public static function handshake(int $alert, string $message, ?Throwable $previous = null): Failure
     32             {
+    33    45x          $known = Alert::tryFrom($alert);
+    34    45x          $reason = $message;
     35
+    36    45x          if ($alert === Alert::NoApplicationProtocol->value) {
+    37    20x              $reason = rtrim($reason, '.') . '. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.';
     38                 }
     39
+    40    45x          return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $alert, $known instanceof Alert ? $known->name : (string) $alert, $reason), previous: $previous);
     41             }
     42
+    43    22x      public static function versionNegotiation(): Failure
     44             {
+    45    22x          return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
     46             }
     47
     48             /** @param (Closure(int): string)|null $applicationError */
+    49    59x      public static function peerClosed(bool $application, int $code, string $reason, ?Closure $applicationError = null): Failure
     50             {
+    51    59x          return new Failure(NetworkFailure::Closed, sprintf('the server closed the QUIC connection with %s: %s. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.', self::code($application, $code, $applicationError), self::reason($reason)));
     52             }
     53
     54             /** @param (Closure(int): string)|null $applicationError */
+    55   113x      public static function closed(int $code, string $reason, ?Closure $applicationError = null): Failure
     56             {
+    57   113x          return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code, $applicationError), self::reason($reason)));
     58             }
     59
+    60    17x      public static function socketClosed(): Failure
     61             {
+    62    17x          return new Failure(NetworkFailure::Closed, 'the UDP socket of this QUIC connection was closed from outside the connection. Open a new connection to send more requests.');
     63             }
     64
+    65    32x      public static function idle(int $nanoseconds, bool $replied): Failure
     66             {
+    67    32x          $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');
     68
+    69    32x          return $replied
+    70    31x              ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
+    71    32x              : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
     72             }
     73
+    74    21x      public static function statelessReset(): Failure
     75             {
+    76    21x          return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
     77             }
     78
+    79    26x      public static function unreachable(bool $established = true): Failure
     80             {
+    81    26x          if (!$established) {
+    82    16x              return new Failure(NetworkFailure::Connect, 'the server answered over UDP, then the network reported it unreachable and nothing more arrived from it through two retransmission timeouts, before the QUIC handshake finished; set http3: Http3::Off if UDP is blocked');
     83                 }
     84
+    85    24x          return new Failure(NetworkFailure::Closed, 'the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.');
     86             }
     87
+    88    42x      public static function refused(int $port): Failure
     89             {
+    90    42x          return new Failure(NetworkFailure::Connect, sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $port));
     91             }
     92
+    93   495x      public static function undialable(string $host, int $port): ?Failure
     94             {
+    95   495x          $bare = trim($host, '[]');
     96
+    97   495x          if ($bare === '' || str_contains($bare, "\x00")) {
+    98     5x              return new Failure(NetworkFailure::Resolve, $bare === '' ? 'the host name is empty' : 'the host name contains a null byte');
     99                 }
    100
+   101   490x          return $port < 1 || $port > 65_535 ? self::dial($host, $port, 'a port must be between 1 and 65535') : null;
    102             }
    103
+   104    16x      public static function resolve(string $host, string $detail): Failure
    105             {
+   106    16x          return new Failure(NetworkFailure::Resolve, sprintf('getaddrinfo for %s failed: %s', $host, $detail));
    107             }
    108
+   109    21x      public static function dial(string $host, int $port, string $detail): Failure
    110             {
+   111    21x          return new Failure(NetworkFailure::Connect, sprintf('Unable to connect to udp://%s:%d (%s)', $host, $port, $detail));
    112             }
    113
    114             /** @param (Closure(int): string)|null $applicationError */
+   115   158x      private static function code(bool $application, int $code, ?Closure $applicationError): string
    116             {
+   117   158x          return $application ? ($applicationError instanceof Closure ? $applicationError($code) : sprintf('application error 0x%x', $code)) : sprintf('%s (0x%x)', self::name($code), $code);
    118             }
    119
+   120   157x      private static function reason(string $reason): string
    121             {
+   122   157x          return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
    123             }
    124
+   125    44x      private static function name(int $code): string
    126             {
+   127    44x          return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
    128             }
    129         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
