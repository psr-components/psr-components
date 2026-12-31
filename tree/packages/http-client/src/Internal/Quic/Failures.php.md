[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Quic](README.md) / `Failures.php`

# `packages/http-client/src/Internal/Quic/Failures.php`

**100.0%** of lines covered: 28 of 28.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Quic/Failures.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
      8         use PsrComponents\Http\Client\Internal\Host;
      9         use PsrComponents\Http\Client\Internal\Io\Failure;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
     11         use PsrComponents\Http\Client\Internal\Tls13\Alert;
     12         use PsrComponents\Http\Client\NetworkFailure;
     13         use Throwable;
     14
     15         /**
     16          * @internal
     17          */
     18         final class Failures
     19         {
     20             private const int MAX_REASON_LENGTH = 256;
     21
+    22    38x      public static function local(int $code, string $message): Failure
     23             {
+    24    38x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($code), $code, $message));
     25             }
     26
+    27     2x      public static function internal(Throwable $error): Failure
     28             {
+    29     2x          return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with INTERNAL_ERROR (0x1) on an error of its own while it read a packet (%s: %s). This is a defect in psr-components/http-client; please report it.', $error::class, $error->getMessage()), previous: $error);
     30             }
     31
+    32    46x      public static function handshake(int $alert, string $message, ?Throwable $previous = null): Failure
     33             {
+    34    46x          $known = Alert::tryFrom($alert);
+    35    46x          $reason = $message;
     36
+    37    46x          if ($alert === Alert::NoApplicationProtocol->value) {
+    38    20x              $reason = rtrim($reason, '.') . '. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.';
     39                 }
     40
+    41    46x          return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $alert, $known instanceof Alert ? $known->name : (string) $alert, $reason), previous: $previous);
     42             }
     43
+    44    22x      public static function versionNegotiation(): Failure
     45             {
+    46    22x          return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
     47             }
     48
     49             /** @param (Closure(int): string)|null $applicationError */
+    50    59x      public static function peerClosed(bool $application, int $code, string $reason, ?Closure $applicationError = null): Failure
     51             {
+    52    59x          return new Failure(NetworkFailure::Closed, sprintf('the server closed the QUIC connection with %s: %s. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.', self::code($application, $code, $applicationError), self::reason($reason)));
     53             }
     54
     55             /** @param (Closure(int): string)|null $applicationError */
+    56   127x      public static function closed(int $code, string $reason, ?Closure $applicationError = null): Failure
     57             {
+    58   127x          return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code, $applicationError), self::reason($reason)));
     59             }
     60
+    61    17x      public static function socketClosed(): Failure
     62             {
+    63    17x          return new Failure(NetworkFailure::Closed, 'the UDP socket of this QUIC connection was closed from outside the connection. Open a new connection to send more requests.');
     64             }
     65
+    66     3x      public static function descriptorLimit(): Failure
     67             {
+    68     3x          return new Failure(NetworkFailure::Connect, 'the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch, and the PHP QUIC transport checks its socket with stream_select() on every PHP version. Keep fewer files and sockets open, or set http3: Http3::Off');
     69             }
     70
+    71    33x      public static function idle(int $nanoseconds, bool $replied): Failure
     72             {
+    73    33x          $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');
     74
+    75    33x          return $replied
+    76    32x              ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
+    77    33x              : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
     78             }
     79
+    80    21x      public static function statelessReset(): Failure
     81             {
+    82    21x          return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
     83             }
     84
+    85    26x      public static function unreachable(bool $established = true): Failure
     86             {
+    87    26x          if (!$established) {
+    88    16x              return new Failure(NetworkFailure::Connect, 'the server answered over UDP, then the network reported it unreachable and nothing more arrived from it through two retransmission timeouts, before the QUIC handshake finished; set http3: Http3::Off if UDP is blocked');
     89                 }
     90
+    91    24x          return new Failure(NetworkFailure::Closed, 'the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.');
     92             }
     93
+    94    44x      public static function refused(int $port, string $address): Failure
     95             {
+    96    44x          return new Failure(NetworkFailure::Connect, sprintf('nothing answered on UDP port %d at %s; set http3: Http3::Off if UDP is blocked', $port, $address));
     97             }
     98
+    99   538x      public static function undialable(string $address, int $port): ?Failure
    100             {
+   101   538x          if (!Host::address($address)) {
+   102    13x              return new Failure(NetworkFailure::Connect, sprintf('a QUIC transport connects to an IP address, written without brackets and with an optional zone after %% on IPv6, and was handed "%s": resolve a host name before handing it over', addcslashes($address, "\0..\37\177")));
    103                 }
    104
+   105   525x          return $port < 1 || $port > 65_535 ? self::dial($address, $port, 'a port must be between 1 and 65535') : null;
    106             }
    107
+   108    21x      public static function dial(string $host, int $port, string $detail): Failure
    109             {
+   110    21x          return new Failure(NetworkFailure::Connect, sprintf('Unable to connect to udp://%s:%d (%s)', $host, $port, $detail));
    111             }
    112
    113             /** @param (Closure(int): string)|null $applicationError */
+   114   172x      private static function code(bool $application, int $code, ?Closure $applicationError): string
    115             {
+   116   172x          return $application ? ($applicationError instanceof Closure ? $applicationError($code) : sprintf('application error 0x%x', $code)) : sprintf('%s (0x%x)', self::name($code), $code);
    117             }
    118
+   119   171x      private static function reason(string $reason): string
    120             {
+   121   171x          return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
    122             }
    123
+   124    44x      private static function name(int $code): string
    125             {
+   126    44x          return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
    127             }
    128         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
