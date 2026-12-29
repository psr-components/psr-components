[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `TlsPolicy.php`

# `packages/async/src/Internal/TlsPolicy.php`

**100.0%** of lines covered: 37 of 37.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/TlsPolicy.php) at `c86345e`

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
     17             public const int CLIENT = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
     18
     19             public const int SERVER = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
     20
     21             public const array UNCLEARABLE = [
     22                 'local_cert' => "secure it as a client before any connection from its listener is secured as a server, since a server's certificate (local_cert) would otherwise go with it",
     23                 'cafile' => 'state a CA file (caFile) on this TlsClient',
     24                 'capath' => 'state a CA path (caPath) on this TlsClient',
     25                 'alpn_protocols' => 'state the protocols (alpn) on this TlsClient',
     26             ];
     27
     28             /** @return array<string, mixed> */
+    29   177x      public static function client(TlsClient $tls, ?string $address): array
     30             {
+    31   177x          $name = $tls->name;
+    32   177x          $peer = $name ?? $address;
     33
+    34   177x          if ($peer === null && $tls->verify) {
+    35     2x              throw new InvalidOption('name', 'is required to verify a connection that has no IP address: pass the host name its certificate is for, or use TlsClient::insecure() to verify nothing');
     36                 }
     37
+    38   175x          $options = [
+    39   175x              'ciphers' => self::SUITES,
+    40   175x              'disable_compression' => true,
+    41   175x              'honor_cipher_order' => false,
+    42   175x              'verify_peer' => $tls->verify,
+    43   175x              'verify_peer_name' => $tls->verify,
+    44   175x              'allow_self_signed' => false,
+    45   175x              'SNI_enabled' => $name !== null,
+    46   175x              'peer_name' => $peer ?? '',
+    47   175x          ];
     48
+    49   175x          if ($tls->alpn !== []) {
+    50    14x              $options['alpn_protocols'] = implode(',', $tls->alpn);
     51                 }
     52
+    53   175x          if ($tls->caFile !== null) {
+    54   143x              $options['cafile'] = $tls->caFile;
     55                 }
     56
+    57   175x          if ($tls->caPath !== null) {
+    58     2x              $options['capath'] = $tls->caPath;
     59                 }
     60
+    61   175x          return $options;
     62             }
     63
     64             /** @return array<string, mixed> */
+    65   124x      public static function server(TlsServer $tls, Certificate $certificate): array
     66             {
+    67   124x          return [
+    68   124x              'ciphers' => self::SUITES,
+    69   124x              'disable_compression' => true,
+    70   124x              'honor_cipher_order' => true,
+    71   124x              'verify_peer' => false,
+    72   124x              'verify_peer_name' => false,
+    73   124x              'allow_self_signed' => false,
+    74   124x              'SNI_enabled' => false,
+    75   124x              'peer_name' => '',
+    76   124x              'local_cert' => $certificate->chainFile,
+    77   124x              'local_pk' => $certificate->keyFile,
+    78   124x              'alpn_protocols' => implode(',', $tls->alpn),
+    79   124x          ];
     80             }
     81
     82             /**
     83              * @param array<string, mixed> $policy
     84              * @param list<array-key> $inherited
     85              */
+    86   175x      public static function refuseInherited(array $policy, array $inherited): void
     87             {
+    88   175x          foreach (self::UNCLEARABLE as $key => $remedy) {
+    89   175x              if (in_array($key, $inherited, true) && !array_key_exists($key, $policy)) {
+    90     8x                  throw new InvalidOption('tls', sprintf('cannot be used here: this stream already carries %1$s, which another connection set and which cannot be cleared, because connections accepted from one listener share their TLS settings; %2$s, or secure this connection on a listener of its own', $key, $remedy));
     91                     }
     92                 }
     93             }
     94         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
