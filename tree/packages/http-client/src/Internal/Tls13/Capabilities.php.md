[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `Capabilities.php`

# `packages/http-client/src/Internal/Tls13/Capabilities.php`

**100.0%** of lines covered: 41 of 41.

[View on GitHub](https://github.com/psr-components/psr-components/blob/3256b075d94a8ae6dbde304cbec6d291be940827/packages/http-client/src/Internal/Tls13/Capabilities.php) at `3256b07`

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
+    17   276x      public function __construct(
     18                 private readonly array $ciphers,
     19                 private readonly bool $x25519,
     20                 private readonly bool $secp256r1,
     21                 private readonly bool $pss,
     22                 private readonly bool $ed25519,
+    23   276x      ) {}
     24
+    25   448x      public static function detect(): self
     26             {
+    27   448x          return self::$detected ??= self::probe();
     28             }
     29
     30             /**
     31              * @return list<CipherSuite>
     32              */
+    33   692x      public function suites(): array
     34             {
+    35   692x          return array_values(array_filter(
+    36   692x              CipherSuite::cases(),
+    37   692x              fn(CipherSuite $suite): bool => $this->has($suite->aead()) && $this->has($suite->headerProtection()),
+    38   692x          ));
     39             }
     40
     41             /**
     42              * @return list<NamedGroup>
     43              */
+    44   690x      public function groups(): array
     45             {
+    46   690x          return array_values(array_filter(
+    47   690x              NamedGroup::cases(),
+    48   690x              fn(NamedGroup $group): bool => match ($group) {
+    49   690x                  NamedGroup::X25519 => $this->x25519,
+    50   690x                  NamedGroup::Secp256r1 => $this->secp256r1,
     51                     },
+    52   690x          ));
     53             }
     54
     55             /**
     56              * @return list<SignatureScheme>
     57              */
+    58   691x      public function schemes(): array
     59             {
+    60   691x          return array_values(array_filter(
+    61   691x              SignatureScheme::cases(),
+    62   691x              fn(SignatureScheme $scheme): bool => match ($scheme) {
+    63   691x                  SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::EcdsaSecp384r1Sha384 => true,
+    64   691x                  SignatureScheme::RsaPssRsaeSha256, SignatureScheme::RsaPssRsaeSha384, SignatureScheme::RsaPssRsaeSha512 => $this->pss,
+    65   691x                  SignatureScheme::Ed25519 => $this->ed25519,
     66                     },
+    67   691x          ));
     68             }
     69
     70             /**
     71              * @return list<string>
     72              */
+    73   171x      public function missing(): array
     74             {
+    75   171x          $missing = array_values(array_filter(
+    76   171x              ['aes-128-gcm', 'aes-128-ecb'],
+    77   171x              fn(string $cipher): bool => !$this->has($cipher),
+    78   171x          ));
     79
+    80   171x          if (!$this->x25519 && !$this->secp256r1) {
+    81     2x              $missing[] = 'X25519 or secp256r1 key exchange';
     82                 }
     83
+    84   171x          if (!$this->pss) {
+    85     6x              $missing[] = 'RSA-PSS signature verification';
     86                 }
     87
+    88   171x          return $missing;
     89             }
     90
+    91   717x      private function has(string $cipher): bool
     92             {
+    93   717x          return \in_array($cipher, $this->ciphers, true);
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
