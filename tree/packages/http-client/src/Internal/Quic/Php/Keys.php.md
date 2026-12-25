[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Keys.php`

# `packages/http-client/src/Internal/Quic/Php/Keys.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ad541fd30f54a801e51c1966934db1bb2ecaf492/packages/http-client/src/Internal/Quic/Php/Keys.php) at `ad541fd`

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
+    19   910x      private function __construct(
     20                 public CipherSuite $suite,
     21                 public string $secret,
     22                 public string $key,
     23                 public string $iv,
     24                 public string $hp,
+    25   910x      ) {}
     26
+    27   910x      public static function derive(CipherSuite $suite, string $secret): self
     28             {
+    29   910x          $hash = $suite->hash();
     30
+    31   910x          return new self(
+    32   910x              $suite,
+    33   910x              $secret,
+    34   910x              Hkdf::expandLabel($hash, $secret, 'quic key', '', $suite->keyLength()),
+    35   910x              Hkdf::expandLabel($hash, $secret, 'quic iv', '', 12),
+    36   910x              Hkdf::expandLabel($hash, $secret, 'quic hp', '', $suite->keyLength()),
+    37   910x          );
     38             }
     39
+    40   523x      public function next(): self
     41             {
+    42   523x          $next = self::derive(
+    43   523x              $this->suite,
+    44   523x              Hkdf::expandLabel($this->suite->hash(), $this->secret, 'quic ku', '', $this->suite->hashLength()),
+    45   523x          );
     46
+    47   523x          return new self($next->suite, $next->secret, $next->key, $next->iv, $this->hp);
     48             }
     49
+    50   626x      public function seal(int $packetNumber, string $header, string $payload): string
     51             {
+    52   626x          $tag = '';
+    53   626x          $ciphertext = (string) openssl_encrypt(
+    54   626x              $payload,
+    55   626x              $this->suite->aead(),
+    56   626x              $this->key,
+    57   626x              OPENSSL_RAW_DATA,
+    58   626x              $this->nonce($packetNumber),
+    59   626x              $tag,
+    60   626x              $header,
+    61   626x              self::TAG_LENGTH,
+    62   626x          );
     63
+    64   626x          return $ciphertext . $tag;
     65             }
     66
+    67   665x      public function open(int $packetNumber, string $header, string $ciphertext): ?string
     68             {
+    69   665x          if (\strlen($ciphertext) < self::TAG_LENGTH) {
+    70     3x              return null;
     71                 }
     72
+    73   665x          $plaintext = openssl_decrypt(
+    74   665x              substr($ciphertext, 0, -self::TAG_LENGTH),
+    75   665x              $this->suite->aead(),
+    76   665x              $this->key,
+    77   665x              OPENSSL_RAW_DATA,
+    78   665x              $this->nonce($packetNumber),
+    79   665x              substr($ciphertext, -self::TAG_LENGTH),
+    80   665x              $header,
+    81   665x          );
+    82   665x          OpenSslErrors::drain();
     83
+    84   665x          return $plaintext === false ? null : $plaintext;
     85             }
     86
+    87   704x      public function mask(string $sample): string
     88             {
+    89   704x          if (\strlen($sample) !== 16) {
+    90     4x              throw new LogicException(sprintf('A header protection sample is exactly 16 bytes, got %d; check that the packet is long enough before sampling it.', \strlen($sample)));
     91                 }
     92
+    93   700x          $mask = (string) ($this->suite === CipherSuite::ChaCha20Poly1305Sha256
+    94    12x              ? openssl_encrypt("\0\0\0\0\0", 'chacha20', $this->hp, OPENSSL_RAW_DATA, $sample)
+    95   700x              : openssl_encrypt($sample, $this->suite->headerProtection(), $this->hp, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));
     96
+    97   700x          return substr($mask, 0, 5);
     98             }
     99
+   100   700x      private function nonce(int $packetNumber): string
    101             {
+   102   700x          return $this->iv ^ str_pad(pack('J', $packetNumber), 12, "\0", STR_PAD_LEFT);
    103             }
    104         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
