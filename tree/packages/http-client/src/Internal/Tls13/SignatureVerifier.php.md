[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `SignatureVerifier.php`

# `packages/http-client/src/Internal/Tls13/SignatureVerifier.php`

**100.0%** of lines covered: 40 of 40.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c7ba8172daf529ca251b13a078ff06439fe92171/packages/http-client/src/Internal/Tls13/SignatureVerifier.php) at `c7ba817`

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
      7         use OpenSSLAsymmetricKey;
      8
      9         /**
     10          * @internal
     11          */
     12         final class SignatureVerifier
     13         {
     14             private const string CONTEXT = "TLS 1.3, server CertificateVerify\x00";
     15
+    16   568x      public static function verify(SignatureScheme $scheme, string $leafDer, string $transcriptHash, string $signature): void
     17             {
+    18   568x          [$type, $curve, $algorithm, $padding] = match ($scheme) {
+    19   568x              SignatureScheme::EcdsaSecp256r1Sha256 => [OPENSSL_KEYTYPE_EC, 'prime256v1', OPENSSL_ALGO_SHA256, 0],
+    20    19x              SignatureScheme::EcdsaSecp384r1Sha384 => [OPENSSL_KEYTYPE_EC, 'secp384r1', OPENSSL_ALGO_SHA384, 0],
+    21    15x              SignatureScheme::RsaPssRsaeSha256 => [OPENSSL_KEYTYPE_RSA, null, OPENSSL_ALGO_SHA256, OPENSSL_PKCS1_PSS_PADDING],
+    22    11x              SignatureScheme::RsaPssRsaeSha384 => [OPENSSL_KEYTYPE_RSA, null, OPENSSL_ALGO_SHA384, OPENSSL_PKCS1_PSS_PADDING],
+    23     9x              SignatureScheme::RsaPssRsaeSha512 => [OPENSSL_KEYTYPE_RSA, null, OPENSSL_ALGO_SHA512, OPENSSL_PKCS1_PSS_PADDING],
+    24   568x              SignatureScheme::Ed25519 => [OPENSSL_KEYTYPE_ED25519, null, 0, 0],
     25                 };
     26
+    27   568x          $key = self::publicKey($leafDer);
     28
+    29   565x          if (!self::keyMatches($key, $type, $curve)) {
+    30    12x              throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server signed with %s, which the key in its certificate cannot produce', $scheme->name));
     31                 }
     32
+    33   553x          if ($curve !== null && !self::isMinimalDer($signature)) {
+    34    13x              throw new HandshakeFailure(Alert::DecryptError, 'the server sent an ECDSA signature that is not minimal DER');
     35                 }
     36
+    37   553x          $verified = openssl_verify(str_repeat("\x20", 64) . self::CONTEXT . $transcriptHash, $signature, $key, $algorithm, $padding);
+    38   553x          OpenSslErrors::drain();
     39
+    40   553x          if ($verified !== 1) {
+    41     8x              throw new HandshakeFailure(Alert::DecryptError, 'the server CertificateVerify signature does not verify against the key in its certificate');
     42                 }
     43             }
     44
+    45   568x      private static function publicKey(string $leafDer): OpenSSLAsymmetricKey
     46             {
+    47   568x          $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($leafDer), 64, "\n") . "-----END CERTIFICATE-----\n";
+    48   568x          $key = openssl_pkey_get_public($pem);
+    49   568x          OpenSslErrors::drain();
     50
+    51   568x          if ($key === false) {
+    52     3x              throw new HandshakeFailure(Alert::BadCertificate, 'the server certificate is not an X.509 certificate with a public key OpenSSL can read');
     53                 }
     54
+    55   565x          return $key;
     56             }
     57
+    58   565x      private static function keyMatches(OpenSSLAsymmetricKey $key, int $type, ?string $curve): bool
     59             {
+    60   565x          $details = openssl_pkey_get_details($key);
+    61   565x          OpenSslErrors::drain();
     62
+    63   565x          if ($details === false || $details['type'] !== $type) {
+    64     9x              return false;
     65                 }
     66
+    67   556x          return (isset($details['ec']) && \is_array($details['ec']) ? $details['ec']['curve_name'] ?? null : null) === $curve;
     68             }
     69
+    70   548x      private static function isMinimalDer(string $signature): bool
     71             {
+    72   548x          $length = \strlen($signature);
     73
+    74   548x          if ($length < 2 || $signature[0] !== "\x30" || \ord($signature[1]) !== $length - 2 || $length - 2 >= 0x80) {
+    75     6x              return false;
     76                 }
     77
+    78   548x          $sOffset = self::integerEnd($signature, 2);
     79
+    80   548x          return $sOffset !== null && self::integerEnd($signature, $sOffset) === $length;
     81             }
     82
+    83   548x      private static function integerEnd(string $der, int $offset): ?int
     84             {
+    85   548x          $header = substr($der, $offset, 4);
     86
+    87   548x          if (\strlen($header) < 3 || $header[0] !== "\x02") {
+    88     2x              return null;
     89                 }
     90
+    91   548x          $size = \ord($header[1]);
+    92   548x          $first = \ord($header[2]);
+    93   548x          $end = $offset + 2 + $size;
+    94   548x          $minimal = $size >= 1 && $end <= \strlen($der) && $first < 0x80 && ($first !== 0 || ($size > 1 && \ord($header[3]) >= 0x80));
     95
+    96   548x          return $minimal ? $end : null;
     97             }
     98         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
