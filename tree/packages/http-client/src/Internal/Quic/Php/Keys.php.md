[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Keys.php`

# `packages/http-client/src/Internal/Quic/Php/Keys.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/498f2cc857d4006fc2d07214ac7395068980c879/packages/http-client/src/Internal/Quic/Php/Keys.php) at `498f2cc`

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
+    19   896x      private function __construct(
     20                 public CipherSuite $suite,
     21                 public string $secret,
     22                 public string $key,
     23                 public string $iv,
     24                 public string $hp,
+    25   896x      ) {}
     26
+    27   896x      public static function derive(CipherSuite $suite, string $secret): self
     28             {
+    29   896x          $hash = $suite->hash();
     30
+    31   896x          return new self(
+    32   896x              $suite,
+    33   896x              $secret,
+    34   896x              Hkdf::expandLabel($hash, $secret, 'quic key', '', $suite->keyLength()),
+    35   896x              Hkdf::expandLabel($hash, $secret, 'quic iv', '', 12),
+    36   896x              Hkdf::expandLabel($hash, $secret, 'quic hp', '', $suite->keyLength()),
+    37   896x          );
     38             }
     39
+    40   513x      public function next(): self
     41             {
+    42   513x          $next = self::derive(
+    43   513x              $this->suite,
+    44   513x              Hkdf::expandLabel($this->suite->hash(), $this->secret, 'quic ku', '', $this->suite->hashLength()),
+    45   513x          );
     46
+    47   513x          return new self($next->suite, $next->secret, $next->key, $next->iv, $this->hp);
     48             }
     49
+    50   612x      public function seal(int $packetNumber, string $header, string $payload): string
     51             {
+    52   612x          $tag = '';
+    53   612x          $ciphertext = (string) openssl_encrypt(
+    54   612x              $payload,
+    55   612x              $this->suite->aead(),
+    56   612x              $this->key,
+    57   612x              OPENSSL_RAW_DATA,
+    58   612x              $this->nonce($packetNumber),
+    59   612x              $tag,
+    60   612x              $header,
+    61   612x              self::TAG_LENGTH,
+    62   612x          );
     63
+    64   612x          return $ciphertext . $tag;
     65             }
     66
+    67   651x      public function open(int $packetNumber, string $header, string $ciphertext): ?string
     68             {
+    69   651x          if (\strlen($ciphertext) < self::TAG_LENGTH) {
+    70     3x              return null;
     71                 }
     72
+    73   651x          $plaintext = openssl_decrypt(
+    74   651x              substr($ciphertext, 0, -self::TAG_LENGTH),
+    75   651x              $this->suite->aead(),
+    76   651x              $this->key,
+    77   651x              OPENSSL_RAW_DATA,
+    78   651x              $this->nonce($packetNumber),
+    79   651x              substr($ciphertext, -self::TAG_LENGTH),
+    80   651x              $header,
+    81   651x          );
+    82   651x          OpenSslErrors::drain();
     83
+    84   651x          return $plaintext === false ? null : $plaintext;
     85             }
     86
+    87   690x      public function mask(string $sample): string
     88             {
+    89   690x          if (\strlen($sample) !== 16) {
+    90     4x              throw new LogicException(sprintf('A header protection sample is exactly 16 bytes, got %d; check that the packet is long enough before sampling it.', \strlen($sample)));
     91                 }
     92
+    93   686x          $mask = (string) ($this->suite === CipherSuite::ChaCha20Poly1305Sha256
+    94    12x              ? openssl_encrypt("\0\0\0\0\0", 'chacha20', $this->hp, OPENSSL_RAW_DATA, $sample)
+    95   686x              : openssl_encrypt($sample, $this->suite->headerProtection(), $this->hp, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));
     96
+    97   686x          return substr($mask, 0, 5);
     98             }
     99
+   100   686x      private function nonce(int $packetNumber): string
    101             {
+   102   686x          return $this->iv ^ str_pad(pack('J', $packetNumber), 12, "\0", STR_PAD_LEFT);
    103             }
    104         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
