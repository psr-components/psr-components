[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Keys.php`

# `packages/http-client/src/Internal/Quic/Php/Keys.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Quic/Php/Keys.php) at `715b950`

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
      7         use LogicException;
      8         use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
      9         use PsrComponents\Http\Client\Internal\Tls13\Hkdf;
     10         use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
     11
     12         /**
     13          * @internal
     14          */
     15         final readonly class Keys
     16         {
     17             private const int TAG_LENGTH = 16;
     18
+    19   916x      private function __construct(
     20                 public CipherSuite $suite,
     21                 public string $secret,
     22                 public string $key,
     23                 public string $iv,
     24                 public string $hp,
+    25   916x      ) {}
     26
+    27   916x      public static function derive(CipherSuite $suite, string $secret): self
     28             {
+    29   916x          $hash = $suite->hash();
     30
+    31   916x          return new self(
+    32   916x              $suite,
+    33   916x              $secret,
+    34   916x              Hkdf::expandLabel($hash, $secret, 'quic key', '', $suite->keyLength()),
+    35   916x              Hkdf::expandLabel($hash, $secret, 'quic iv', '', 12),
+    36   916x              Hkdf::expandLabel($hash, $secret, 'quic hp', '', $suite->keyLength()),
+    37   916x          );
     38             }
     39
+    40   529x      public function next(): self
     41             {
+    42   529x          $next = self::derive(
+    43   529x              $this->suite,
+    44   529x              Hkdf::expandLabel($this->suite->hash(), $this->secret, 'quic ku', '', $this->suite->hashLength()),
+    45   529x          );
     46
+    47   529x          return new self($next->suite, $next->secret, $next->key, $next->iv, $this->hp);
     48             }
     49
+    50   632x      public function seal(int $packetNumber, string $header, string $payload): string
     51             {
+    52   632x          $tag = '';
+    53   632x          $ciphertext = (string) openssl_encrypt(
+    54   632x              $payload,
+    55   632x              $this->suite->aead(),
+    56   632x              $this->key,
+    57   632x              OPENSSL_RAW_DATA,
+    58   632x              $this->nonce($packetNumber),
+    59   632x              $tag,
+    60   632x              $header,
+    61   632x              self::TAG_LENGTH,
+    62   632x          );
     63
+    64   632x          return $ciphertext . $tag;
     65             }
     66
+    67   671x      public function open(int $packetNumber, string $header, string $ciphertext): ?string
     68             {
+    69   671x          if (\strlen($ciphertext) < self::TAG_LENGTH) {
+    70     3x              return null;
     71                 }
     72
+    73   671x          $plaintext = openssl_decrypt(
+    74   671x              substr($ciphertext, 0, -self::TAG_LENGTH),
+    75   671x              $this->suite->aead(),
+    76   671x              $this->key,
+    77   671x              OPENSSL_RAW_DATA,
+    78   671x              $this->nonce($packetNumber),
+    79   671x              substr($ciphertext, -self::TAG_LENGTH),
+    80   671x              $header,
+    81   671x          );
+    82   671x          OpenSslErrors::drain();
     83
+    84   671x          return $plaintext === false ? null : $plaintext;
     85             }
     86
+    87   710x      public function mask(string $sample): string
     88             {
+    89   710x          if (\strlen($sample) !== 16) {
+    90     4x              throw new LogicException(sprintf('A header protection sample is exactly 16 bytes, got %d; check that the packet is long enough before sampling it.', \strlen($sample)));
     91                 }
     92
+    93   706x          $mask = (string) ($this->suite === CipherSuite::ChaCha20Poly1305Sha256
+    94    12x              ? openssl_encrypt("\0\0\0\0\0", 'chacha20', $this->hp, OPENSSL_RAW_DATA, $sample)
+    95   706x              : openssl_encrypt($sample, $this->suite->headerProtection(), $this->hp, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));
     96
+    97   706x          return substr($mask, 0, 5);
     98             }
     99
+   100   706x      private function nonce(int $packetNumber): string
    101             {
+   102   706x          return $this->iv ^ str_pad(pack('J', $packetNumber), 12, "\0", STR_PAD_LEFT);
    103             }
    104         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
