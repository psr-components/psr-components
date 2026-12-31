[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `TlsPolicy.php`

# `packages/async/src/Internal/TlsPolicy.php`

**100.0%** of lines covered: 37 of 37.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/TlsPolicy.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use PsrComponents\Async\Exceptions\InvalidOption;
      8         use PsrComponents\Async\Net\Certificate;
      9         use PsrComponents\Async\Net\TlsClient;
     10         use PsrComponents\Async\Net\TlsServer;
     11
     12         /** @internal */
     13         final class TlsPolicy
     14         {
     15             public const string SUITES = 'ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305';
     16
     17             public const string LEGACY = self::SUITES . ':ECDHE-ECDSA-AES128-SHA256:ECDHE-RSA-AES128-SHA256:ECDHE-ECDSA-AES256-SHA384:ECDHE-RSA-AES256-SHA384:ECDHE-ECDSA-AES128-SHA:ECDHE-RSA-AES128-SHA:ECDHE-ECDSA-AES256-SHA:ECDHE-RSA-AES256-SHA:DHE-RSA-AES128-GCM-SHA256:DHE-RSA-AES256-GCM-SHA384:DHE-RSA-CHACHA20-POLY1305:AES128-GCM-SHA256:AES256-GCM-SHA384:AES128-SHA256:AES256-SHA256:AES128-SHA:AES256-SHA';
     18
     19             public const int CLIENT = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
     20
     21             public const int SERVER = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
     22
     23             public const array UNCLEARABLE = [
     24                 'local_cert' => "secure it as a client before any connection from its listener is secured as a server, since a server's certificate (local_cert) would otherwise go with it",
     25                 'cafile' => 'state a CA file (caFile) on this TlsClient',
     26                 'capath' => 'state a CA path (caPath) on this TlsClient',
     27                 'alpn_protocols' => 'state the protocols (alpn) on this TlsClient',
     28             ];
     29
     30             /** @return array<string, mixed> */
+    31   373x      public static function client(TlsClient $tls, ?string $address): array
     32             {
+    33   373x          $name = $tls->name;
+    34   373x          $peer = $name ?? $address;
     35
+    36   373x          if ($peer === null && $tls->verify) {
+    37     2x              throw new InvalidOption('name', 'is required to verify a connection that has no IP address: pass the host name its certificate is for, or use TlsClient::insecure() to verify nothing');
     38                 }
     39
+    40   371x          $options = [
+    41   371x              'ciphers' => $tls->legacy ? self::LEGACY : self::SUITES,
+    42   371x              'disable_compression' => true,
+    43   371x              'honor_cipher_order' => false,
+    44   371x              'verify_peer' => $tls->verify,
+    45   371x              'verify_peer_name' => $tls->verify,
+    46   371x              'allow_self_signed' => false,
+    47   371x              'SNI_enabled' => $name !== null,
+    48   371x              'peer_name' => $peer ?? '',
+    49   371x          ];
     50
+    51   371x          if ($tls->alpn !== []) {
+    52   141x              $options['alpn_protocols'] = implode(',', $tls->alpn);
     53                 }
     54
+    55   371x          if ($tls->caFile !== null) {
+    56   319x              $options['cafile'] = $tls->caFile;
     57                 }
     58
+    59   371x          if ($tls->caPath !== null) {
+    60     4x              $options['capath'] = $tls->caPath;
     61                 }
     62
+    63   371x          return $options;
     64             }
     65
     66             /** @return array<string, mixed> */
+    67   154x      public static function server(TlsServer $tls, Certificate $certificate): array
     68             {
+    69   154x          return [
+    70   154x              'ciphers' => self::SUITES,
+    71   154x              'disable_compression' => true,
+    72   154x              'honor_cipher_order' => true,
+    73   154x              'verify_peer' => false,
+    74   154x              'verify_peer_name' => false,
+    75   154x              'allow_self_signed' => false,
+    76   154x              'SNI_enabled' => false,
+    77   154x              'peer_name' => '',
+    78   154x              'local_cert' => $certificate->chainFile,
+    79   154x              'local_pk' => $certificate->keyFile,
+    80   154x              'alpn_protocols' => implode(',', $tls->alpn),
+    81   154x          ];
     82             }
     83
     84             /**
     85              * @param array<string, mixed> $policy
     86              * @param list<array-key> $inherited
     87              */
+    88   370x      public static function refuseInherited(array $policy, array $inherited): void
     89             {
+    90   370x          foreach (self::UNCLEARABLE as $key => $remedy) {
+    91   370x              if (in_array($key, $inherited, true) && !array_key_exists($key, $policy)) {
+    92     8x                  throw new InvalidOption('tls', sprintf('cannot be used here: this stream already carries %1$s, which another connection set and which cannot be cleared, because connections accepted from one listener share their TLS settings; %2$s, or secure this connection on a listener of its own', $key, $remedy));
     93                     }
     94                 }
     95             }
     96         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
