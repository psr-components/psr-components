[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Quic](README.md) / `Failures.php`

# `packages/http-client/src/Internal/Quic/Failures.php`

**100.0%** of lines covered: 30 of 30.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Quic/Failures.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
+    55   119x      public static function closed(int $code, string $reason, ?Closure $applicationError = null): Failure
     56             {
+    57   119x          return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code, $applicationError), self::reason($reason)));
     58             }
     59
+    60    17x      public static function socketClosed(): Failure
     61             {
+    62    17x          return new Failure(NetworkFailure::Closed, 'the UDP socket of this QUIC connection was closed from outside the connection. Open a new connection to send more requests.');
     63             }
     64
+    65     3x      public static function descriptorLimit(): Failure
     66             {
+    67     3x          return new Failure(NetworkFailure::Connect, 'the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch, and the PHP QUIC transport checks its socket with stream_select() on every PHP version. Keep fewer files and sockets open, or set http3: Http3::Off');
     68             }
     69
+    70    33x      public static function idle(int $nanoseconds, bool $replied): Failure
     71             {
+    72    33x          $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');
     73
+    74    33x          return $replied
+    75    32x              ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
+    76    33x              : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
     77             }
     78
+    79    21x      public static function statelessReset(): Failure
     80             {
+    81    21x          return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
     82             }
     83
+    84    26x      public static function unreachable(bool $established = true): Failure
     85             {
+    86    26x          if (!$established) {
+    87    16x              return new Failure(NetworkFailure::Connect, 'the server answered over UDP, then the network reported it unreachable and nothing more arrived from it through two retransmission timeouts, before the QUIC handshake finished; set http3: Http3::Off if UDP is blocked');
     88                 }
     89
+    90    24x          return new Failure(NetworkFailure::Closed, 'the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.');
     91             }
     92
+    93    42x      public static function refused(int $port): Failure
     94             {
+    95    42x          return new Failure(NetworkFailure::Connect, sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $port));
     96             }
     97
+    98   510x      public static function undialable(string $host, int $port): ?Failure
     99             {
+   100   510x          $bare = trim($host, '[]');
    101
+   102   510x          if ($bare === '' || str_contains($bare, "\x00")) {
+   103     5x              return new Failure(NetworkFailure::Resolve, $bare === '' ? 'the host name is empty' : 'the host name contains a null byte');
    104                 }
    105
+   106   505x          return $port < 1 || $port > 65_535 ? self::dial($host, $port, 'a port must be between 1 and 65535') : null;
    107             }
    108
+   109    16x      public static function resolve(string $host, string $detail): Failure
    110             {
+   111    16x          return new Failure(NetworkFailure::Resolve, sprintf('getaddrinfo for %s failed: %s', $host, $detail));
    112             }
    113
+   114    21x      public static function dial(string $host, int $port, string $detail): Failure
    115             {
+   116    21x          return new Failure(NetworkFailure::Connect, sprintf('Unable to connect to udp://%s:%d (%s)', $host, $port, $detail));
    117             }
    118
    119             /** @param (Closure(int): string)|null $applicationError */
+   120   164x      private static function code(bool $application, int $code, ?Closure $applicationError): string
    121             {
+   122   164x          return $application ? ($applicationError instanceof Closure ? $applicationError($code) : sprintf('application error 0x%x', $code)) : sprintf('%s (0x%x)', self::name($code), $code);
    123             }
    124
+   125   163x      private static function reason(string $reason): string
    126             {
+   127   163x          return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
    128             }
    129
+   130    44x      private static function name(int $code): string
    131             {
+   132    44x          return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
    133             }
    134         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
