[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `Capabilities.php`

# `packages/http-client/src/Internal/Tls13/Capabilities.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/packages/http-client/src/Internal/Tls13/Capabilities.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-21 | added | 100.0% | [#54 feat\(http-client\): TLS 1.3 client handshake engine for HTTP/3](https://github.com/psr-components/psr-components/pull/54) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Tls13;
      6
      7         /**
      8          * @internal
      9          */
     10         final class Capabilities
     11         {
     12             private static ?self $detected = null;
     13
     14             /**
     15              * @param list<string> $ciphers lowercase OpenSSL cipher names
     16              */
+    17   247x      public function __construct(
     18                 private readonly array $ciphers,
     19                 private readonly bool $x25519,
     20                 private readonly bool $secp256r1,
     21                 private readonly bool $pss,
     22                 private readonly bool $ed25519,
+    23   247x      ) {}
     24
+    25   396x      public static function detect(): self
     26             {
+    27   396x          return self::$detected ??= self::probe();
     28             }
     29
     30             /**
     31              * @return list<CipherSuite>
     32              */
+    33   611x      public function suites(): array
     34             {
+    35   611x          return array_values(array_filter(
+    36   611x              CipherSuite::cases(),
+    37   611x              fn(CipherSuite $suite): bool => $this->has($suite->aead()) && $this->has($suite->headerProtection()),
+    38   611x          ));
     39             }
     40
     41             /**
     42              * @return list<NamedGroup>
     43              */
+    44   609x      public function groups(): array
     45             {
+    46   609x          return array_values(array_filter(
+    47   609x              NamedGroup::cases(),
+    48   609x              fn(NamedGroup $group): bool => match ($group) {
+    49   609x                  NamedGroup::X25519 => $this->x25519,
+    50   609x                  NamedGroup::Secp256r1 => $this->secp256r1,
     51                     },
+    52   609x          ));
     53             }
     54
     55             /**
     56              * @return list<SignatureScheme>
     57              */
+    58   610x      public function schemes(): array
     59             {
+    60   610x          return array_values(array_filter(
+    61   610x              SignatureScheme::cases(),
+    62   610x              fn(SignatureScheme $scheme): bool => match ($scheme) {
+    63   610x                  SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::EcdsaSecp384r1Sha384 => true,
+    64   610x                  SignatureScheme::RsaPssRsaeSha256, SignatureScheme::RsaPssRsaeSha384, SignatureScheme::RsaPssRsaeSha512 => $this->pss,
+    65   610x                  SignatureScheme::Ed25519 => $this->ed25519,
     66                     },
+    67   610x          ));
     68             }
     69
     70             /**
     71              * @return list<string>
     72              */
+    73   154x      public function missing(): array
     74             {
+    75   154x          $missing = array_values(array_filter(
+    76   154x              ['aes-128-gcm', 'aes-128-ecb'],
+    77   154x              fn(string $cipher): bool => !$this->has($cipher),
+    78   154x          ));
     79
+    80   154x          if (!$this->x25519 && !$this->secp256r1) {
+    81     2x              $missing[] = 'X25519 or secp256r1 key exchange';
     82                 }
     83
+    84   154x          if (!$this->pss) {
+    85     6x              $missing[] = 'RSA-PSS signature verification';
     86                 }
     87
+    88   154x          return $missing;
     89             }
     90
+    91   636x      private function has(string $cipher): bool
     92             {
+    93   636x          return \in_array($cipher, $this->ciphers, true);
     94             }
     95
+    96     2x      private static function probe(): self
     97             {
     98                 /** @var list<string> $methods */
+    99     2x          $methods = openssl_get_cipher_methods();
+   100     2x          $ciphers = array_map(strtolower(...), $methods);
+   101     2x          $capabilities = new self(
+   102     2x              $ciphers,
+   103     2x              self::canGenerate(['private_key_type' => OPENSSL_KEYTYPE_X25519]),
+   104     2x              self::canGenerate(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']),
+   105     2x              \defined('OPENSSL_PKCS1_PSS_PADDING'),
+   106     2x              self::canGenerate(['private_key_type' => OPENSSL_KEYTYPE_ED25519]),
+   107     2x          );
+   108     2x          OpenSslErrors::drain();
    109
+   110     2x          return $capabilities;
    111             }
    112
    113             /**
    114              * @param array<string, int|string> $options
    115              */
+   116     2x      private static function canGenerate(array $options): bool
    117             {
+   118     2x          return false !== @openssl_pkey_new($options);
    119             }
    120         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
