[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Keys.php`

# `packages/http-client/src/Internal/Quic/Php/Keys.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Quic/Php/Keys.php) at `393411d`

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
+    19   924x      private function __construct(
     20                 public CipherSuite $suite,
     21                 public string $secret,
     22                 public string $key,
     23                 public string $iv,
     24                 public string $hp,
+    25   924x      ) {}
     26
+    27   924x      public static function derive(CipherSuite $suite, string $secret): self
     28             {
+    29   924x          $hash = $suite->hash();
     30
+    31   924x          return new self(
+    32   924x              $suite,
+    33   924x              $secret,
+    34   924x              Hkdf::expandLabel($hash, $secret, 'quic key', '', $suite->keyLength()),
+    35   924x              Hkdf::expandLabel($hash, $secret, 'quic iv', '', 12),
+    36   924x              Hkdf::expandLabel($hash, $secret, 'quic hp', '', $suite->keyLength()),
+    37   924x          );
     38             }
     39
+    40   536x      public function next(): self
     41             {
+    42   536x          $next = self::derive(
+    43   536x              $this->suite,
+    44   536x              Hkdf::expandLabel($this->suite->hash(), $this->secret, 'quic ku', '', $this->suite->hashLength()),
+    45   536x          );
     46
+    47   536x          return new self($next->suite, $next->secret, $next->key, $next->iv, $this->hp);
     48             }
     49
+    50   640x      public function seal(int $packetNumber, string $header, string $payload): string
     51             {
+    52   640x          $tag = '';
+    53   640x          $ciphertext = (string) openssl_encrypt(
+    54   640x              $payload,
+    55   640x              $this->suite->aead(),
+    56   640x              $this->key,
+    57   640x              OPENSSL_RAW_DATA,
+    58   640x              $this->nonce($packetNumber),
+    59   640x              $tag,
+    60   640x              $header,
+    61   640x              self::TAG_LENGTH,
+    62   640x          );
     63
+    64   640x          return $ciphertext . $tag;
     65             }
     66
+    67   679x      public function open(int $packetNumber, string $header, string $ciphertext): ?string
     68             {
+    69   679x          if (\strlen($ciphertext) < self::TAG_LENGTH) {
+    70     3x              return null;
     71                 }
     72
+    73   679x          $plaintext = openssl_decrypt(
+    74   679x              substr($ciphertext, 0, -self::TAG_LENGTH),
+    75   679x              $this->suite->aead(),
+    76   679x              $this->key,
+    77   679x              OPENSSL_RAW_DATA,
+    78   679x              $this->nonce($packetNumber),
+    79   679x              substr($ciphertext, -self::TAG_LENGTH),
+    80   679x              $header,
+    81   679x          );
+    82   679x          OpenSslErrors::drain();
     83
+    84   679x          return $plaintext === false ? null : $plaintext;
     85             }
     86
+    87   718x      public function mask(string $sample): string
     88             {
+    89   718x          if (\strlen($sample) !== 16) {
+    90     4x              throw new LogicException(sprintf('A header protection sample is exactly 16 bytes, got %d; check that the packet is long enough before sampling it.', \strlen($sample)));
     91                 }
     92
+    93   714x          $mask = (string) ($this->suite === CipherSuite::ChaCha20Poly1305Sha256
+    94    12x              ? openssl_encrypt("\0\0\0\0\0", 'chacha20', $this->hp, OPENSSL_RAW_DATA, $sample)
+    95   714x              : openssl_encrypt($sample, $this->suite->headerProtection(), $this->hp, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));
     96
+    97   714x          return substr($mask, 0, 5);
     98             }
     99
+   100   714x      private function nonce(int $packetNumber): string
    101             {
+   102   714x          return $this->iv ^ str_pad(pack('J', $packetNumber), 12, "\0", STR_PAD_LEFT);
    103             }
    104         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
