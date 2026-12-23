[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Keys.php`

# `packages/http-client/src/Internal/Quic/Php/Keys.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/packages/http-client/src/Internal/Quic/Php/Keys.php) at `bc864b6`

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
+    19   858x      private function __construct(
     20                 public CipherSuite $suite,
     21                 public string $secret,
     22                 public string $key,
     23                 public string $iv,
     24                 public string $hp,
+    25   858x      ) {}
     26
+    27   858x      public static function derive(CipherSuite $suite, string $secret): self
     28             {
+    29   858x          $hash = $suite->hash();
     30
+    31   858x          return new self(
+    32   858x              $suite,
+    33   858x              $secret,
+    34   858x              Hkdf::expandLabel($hash, $secret, 'quic key', '', $suite->keyLength()),
+    35   858x              Hkdf::expandLabel($hash, $secret, 'quic iv', '', 12),
+    36   858x              Hkdf::expandLabel($hash, $secret, 'quic hp', '', $suite->keyLength()),
+    37   858x          );
     38             }
     39
+    40   480x      public function next(): self
     41             {
+    42   480x          $next = self::derive(
+    43   480x              $this->suite,
+    44   480x              Hkdf::expandLabel($this->suite->hash(), $this->secret, 'quic ku', '', $this->suite->hashLength()),
+    45   480x          );
     46
+    47   480x          return new self($next->suite, $next->secret, $next->key, $next->iv, $this->hp);
     48             }
     49
+    50   574x      public function seal(int $packetNumber, string $header, string $payload): string
     51             {
+    52   574x          $tag = '';
+    53   574x          $ciphertext = (string) openssl_encrypt(
+    54   574x              $payload,
+    55   574x              $this->suite->aead(),
+    56   574x              $this->key,
+    57   574x              OPENSSL_RAW_DATA,
+    58   574x              $this->nonce($packetNumber),
+    59   574x              $tag,
+    60   574x              $header,
+    61   574x              self::TAG_LENGTH,
+    62   574x          );
     63
+    64   574x          return $ciphertext . $tag;
     65             }
     66
+    67   614x      public function open(int $packetNumber, string $header, string $ciphertext): ?string
     68             {
+    69   614x          if (\strlen($ciphertext) < self::TAG_LENGTH) {
+    70     3x              return null;
     71                 }
     72
+    73   614x          $plaintext = openssl_decrypt(
+    74   614x              substr($ciphertext, 0, -self::TAG_LENGTH),
+    75   614x              $this->suite->aead(),
+    76   614x              $this->key,
+    77   614x              OPENSSL_RAW_DATA,
+    78   614x              $this->nonce($packetNumber),
+    79   614x              substr($ciphertext, -self::TAG_LENGTH),
+    80   614x              $header,
+    81   614x          );
+    82   614x          OpenSslErrors::drain();
     83
+    84   614x          return $plaintext === false ? null : $plaintext;
     85             }
     86
+    87   652x      public function mask(string $sample): string
     88             {
+    89   652x          if (\strlen($sample) !== 16) {
+    90     4x              throw new LogicException(sprintf('A header protection sample is exactly 16 bytes, got %d; check that the packet is long enough before sampling it.', \strlen($sample)));
     91                 }
     92
+    93   648x          $mask = (string) ($this->suite === CipherSuite::ChaCha20Poly1305Sha256
+    94    12x              ? openssl_encrypt("\0\0\0\0\0", 'chacha20', $this->hp, OPENSSL_RAW_DATA, $sample)
+    95   648x              : openssl_encrypt($sample, $this->suite->headerProtection(), $this->hp, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING));
     96
+    97   648x          return substr($mask, 0, 5);
     98             }
     99
+   100   648x      private function nonce(int $packetNumber): string
    101             {
+   102   648x          return $this->iv ^ str_pad(pack('J', $packetNumber), 12, "\0", STR_PAD_LEFT);
    103             }
    104         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
