[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `CertificateValidator.php`

# `packages/http-client/src/Internal/Tls13/CertificateValidator.php`

**100.0%** of lines covered: 168 of 168.

[View on GitHub](https://github.com/psr-components/psr-components/blob/01e106bcd634cb750b5b3bd62604ba6210bdccf6/packages/http-client/src/Internal/Tls13/CertificateValidator.php) at `01e106b`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
| 2026-12-25 | no change | 100.0% | [#79 fix\(http-client\): refuse certificate key types and signature hashes it does not know](https://github.com/psr-components/psr-components/pull/79) |
| 2026-12-25 | no change | 100.0% | [#78 fix\(http-client\): read subjectAltName only from a primitive OCTET STRING](https://github.com/psr-components/psr-components/pull/78) |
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
      8         use OpenSSLCertificate;
      9         use PsrComponents\Http\Client\Internal\Io\Quietly;
     10         use PsrComponents\Http\Client\Tls;
     11
     12         /**
     13          * @internal
     14          */
     15         final class CertificateValidator
     16         {
     17             private const string SUBJECT_ALT_NAME = "\x06\x03\x55\x1d\x11";
     18
     19             private const string RSA_PSS = "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0a";
     20
     21             private const string SHA1 = "\x2b\x0e\x03\x02\x1a";
     22
     23             private const array KEYS = [
     24                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" => [2048, 'RSA'],
     25                 self::RSA_PSS => [2048, 'RSA-PSS'],
     26                 "\x2a\x86\x48\xce\x3d\x02\x01" => [256, 'EC'],
     27                 "\x2b\x65\x70" => [0, 'Ed25519'],
     28                 "\x2b\x65\x71" => [0, 'Ed448'],
     29             ];
     30
     31             private const array SIGNATURES = [
     32                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0b",
     33                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0c",
     34                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0d",
     35                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0e",
     36                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x10",
     37                 "\x2a\x86\x48\xce\x3d\x04\x03\x01",
     38                 "\x2a\x86\x48\xce\x3d\x04\x03\x02",
     39                 "\x2a\x86\x48\xce\x3d\x04\x03\x03",
     40                 "\x2a\x86\x48\xce\x3d\x04\x03\x04",
     41                 "\x60\x86\x48\x01\x65\x03\x04\x03\x09",
     42                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0a",
     43                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0b",
     44                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0c",
     45                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0d",
     46                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0e",
     47                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0f",
     48                 "\x60\x86\x48\x01\x65\x03\x04\x03\x10",
     49                 "\x2b\x65\x70",
     50                 "\x2b\x65\x71",
     51             ];
     52
     53             private const array PSS_HASHES = [
     54                 "\x60\x86\x48\x01\x65\x03\x04\x02\x01",
     55                 "\x60\x86\x48\x01\x65\x03\x04\x02\x02",
     56                 "\x60\x86\x48\x01\x65\x03\x04\x02\x03",
     57                 "\x60\x86\x48\x01\x65\x03\x04\x02\x04",
     58                 "\x60\x86\x48\x01\x65\x03\x04\x02\x06",
     59                 "\x60\x86\x48\x01\x65\x03\x04\x02\x07",
     60                 "\x60\x86\x48\x01\x65\x03\x04\x02\x08",
     61                 "\x60\x86\x48\x01\x65\x03\x04\x02\x09",
     62                 "\x60\x86\x48\x01\x65\x03\x04\x02\x0a",
     63             ];
     64
     65             private const array REFUSED_HASH_NAMES = [
     66                 self::SHA1 => 'SHA-1',
     67                 "\x2a\x86\x48\x86\xf7\x0d\x02\x05" => 'MD5',
     68                 "\x2b\x24\x03\x02\x01" => 'RIPEMD-160',
     69             ];
     70
     71             private const string NOT_DER = 'the server certificate is not DER-encoded, so its names and signature algorithm cannot be read reliably. Ask the server operator to reissue the certificate';
     72
     73             private const string NAMES_NOT_DER = 'the server certificate has a subjectAltName extension that is not valid DER, so its names cannot be trusted. Ask the server operator to reissue the certificate';
     74
     75             private static ?OpenSSLCertificate $placeholder = null;
     76
+    77   830x      public function __construct(private readonly Tls $tls) {}
     78
     79             /** @param list<string> $chainDer */
+    80   725x      public function validate(array $chainDer, string $host): void
     81             {
+    82   725x          if (!$this->tls->verify) {
+    83    35x              return;
     84                 }
     85
+    86   690x          $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
+    87   683x          $certificates = array_map(self::certificate(...), $chainDer);
+    88   678x          $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');
+    89   674x          $names = self::names($chainDer[0], $leaf);
     90
+    91   662x          foreach ($certificates as $index => $certificate) {
+    92   662x              self::inspect($certificate, $chainDer[$index], $index === 0);
     93                 }
     94
+    95   624x          self::checkChain($leaf, $chainDer, $store);
+    96   595x          self::checkHost($names, $host);
     97             }
     98
     99             /** @return list<array{int, string}> */
+   100    22x      public static function subjectAltNames(string $der): array
    101             {
+   102    22x          return self::names($der, self::certificate($der));
    103             }
    104
+   105   699x      private static function certificate(string $der): OpenSSLCertificate
    106             {
+   107   699x          $pem = self::pem($der);
+   108   699x          [$certificate] = Quietly::run(static fn(): false|OpenSSLCertificate => openssl_x509_read($pem));
+   109   699x          $exported = $certificate !== false && openssl_x509_export($certificate, $roundTrip) && $roundTrip === $pem;
+   110   699x          OpenSslErrors::drain();
    111
+   112   699x          if ($certificate === false || !$exported) {
+   113     5x              throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
    114                 }
    115
+   116   696x          return $certificate;
    117             }
    118
+   119   662x      private static function inspect(OpenSSLCertificate $certificate, string $der, bool $leaf): void
    120             {
+   121   662x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   122   662x          $key = openssl_pkey_get_public($certificate);
+   123   662x          $details = $key === false ? false : openssl_pkey_get_details($key);
+   124   662x          $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
+   125   662x          OpenSslErrors::drain();
    126
+   127   662x          $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
+   128   662x          $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
+   129   662x          $from = \is_array($parsed) && \is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
+   130   662x          $to = \is_array($parsed) && \is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
+   131   662x          $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;
+   132   662x          [$keyType, $signatureType, $parameters] = self::algorithms($der);
+   133   662x          [$minimum, $algorithm] = self::KEYS[$keyType] ?? throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a key of a type this client does not accept (%s): it accepts RSA and RSA-PSS keys of 2048 bits or more, EC keys of 256 bits or more, and Ed25519 and Ed448 keys. Ask the server operator for a certificate with one of those', $name, self::dotted($keyType)));
    134
+   135   660x          if ($signature === null || $bits === null) {
+   136     1x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
    137                 }
    138
+   139   659x          if ($bits < $minimum) {
+   140     9x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
    141                 }
    142
+   143   656x          $refused = $signatureType === self::RSA_PSS ? self::refusedPssHash($parameters) : (\in_array($signatureType, self::SIGNATURES, true) ? null : $signature);
    144
+   145   656x          if (!$selfSigned && $refused !== null) {
+   146    20x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which this client does not accept because it is too weak or not an algorithm it knows: it accepts SHA-2 from SHA-224 up, SHA-3, Ed25519 and Ed448. Ask the server operator to reissue it with SHA-256 or stronger', $name, $refused));
    147                 }
    148
+   149   640x          if ($leaf) {
+   150   640x              self::checkDates($name, $from, $to);
    151                 }
    152             }
    153
+   154   640x      private static function checkDates(string $name, ?int $from, ?int $to): void
    155             {
+   156   640x          $now = time();
    157
+   158   640x          if ($from !== null && $now < $from) {
+   159     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate %s is not valid until %s UTC. Check that this system's clock is right, or ask the server operator for a certificate that is valid now", $name, gmdate('Y-m-d H:i:s', $from)));
    160                 }
    161
+   162   637x          if ($to !== null && $now > $to) {
+   163     3x              throw new HandshakeFailure(Alert::CertificateExpired, sprintf("the server certificate %s expired on %s UTC. Ask the server operator to renew it, or check that this system's clock is right", $name, gmdate('Y-m-d H:i:s', $to)));
    164                 }
    165             }
    166
    167             /** @return array{string, string, string} */
+   168   662x      private static function algorithms(string $der): array
    169             {
+   170   662x          $certificate = self::elements(self::whole($der, self::NOT_DER)[1], self::NOT_DER);
+   171   662x          $fields = self::elements($certificate[0][1] ?? '', self::NOT_DER);
+   172   662x          $key = self::elements($fields[($fields[0][0] ?? 0) === 0xA0 ? 6 : 5][1] ?? '', self::NOT_DER);
+   173   662x          $signature = self::elements($certificate[1][1] ?? '', self::NOT_DER);
    174
+   175   662x          return [self::elements($key[0][1] ?? '', self::NOT_DER)[0][1] ?? '', $signature[0][1] ?? '', $signature[1][1] ?? ''];
    176             }
    177
+   178    24x      private static function refusedPssHash(string $parameters): ?string
    179             {
+   180    24x          $hash = array_first(array_filter(self::elements($parameters, self::NOT_DER), static fn(array $parameter): bool => $parameter[0] === 0xA0))[1] ?? null;
+   181    24x          $oid = $hash === null ? self::SHA1 : (self::elements(self::whole($hash, self::NOT_DER)[1], self::NOT_DER)[0][1] ?? '');
    182
+   183    24x          return \in_array($oid, self::PSS_HASHES, true) ? null : 'RSASSA-PSS with ' . (self::REFUSED_HASH_NAMES[$oid] ?? 'the hash ' . self::dotted($oid));
    184             }
    185
+   186     8x      private static function dotted(string $oid): string
    187             {
+   188     8x          $arcs = [];
+   189     8x          $arc = 0;
    190
+   191     8x          foreach (array_map(\ord(...), str_split(substr($oid, 0, 16))) as $byte) {
+   192     8x              $arc = $arc << 7 | $byte & 0x7F;
    193
+   194     8x              if ($byte < 0x80) {
+   195     8x                  $arcs[] = $arc;
+   196     8x                  $arc = 0;
    197                     }
    198                 }
    199
+   200     8x          $first = min(2, intdiv($arcs[0] ?? 0, 40));
    201
+   202     8x          return implode('.', [$first, ($arcs[0] ?? 0) - 40 * $first, ...\array_slice($arcs, 1)]);
    203             }
    204
    205             /**
    206              * @param list<string> $chainDer
    207              * @param array{files: list<string>, dirs: list<string>} $store
    208              */
+   209   624x      private static function checkChain(OpenSSLCertificate $leaf, array $chainDer, array $store): void
    210             {
+   211   624x          $untrusted = self::created(tempnam(sys_get_temp_dir(), 'psr-tls13-'), 'a temporary file in ' . sys_get_temp_dir());
+   212   624x          $directory = $untrusted . '.trust';
+   213   624x          $anchor = $directory . '/placeholder.pem';
+   214   624x          $config = $directory . '/placeholder.cnf';
    215
    216                 try {
+   217   624x              chmod($untrusted, 0o600);
+   218   624x              $chain = implode('', array_map(self::pem(...), $chainDer));
+   219   624x              self::written(Quietly::run(static fn(): false|int => file_put_contents($untrusted, $chain))[0], $untrusted);
+   220   624x              self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
+   221   624x              $placeholder = self::$placeholder ??= self::placeholder($config);
+   222   624x              self::written(Quietly::run(static fn(): false|int => openssl_x509_export($placeholder, $pem) ? file_put_contents($anchor, $pem) : false)[0], $anchor);
+   223   624x              [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
+   224   624x              $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...OpenSslErrors::drain()];
    225                 } finally {
+   226   624x              unlink($untrusted);
    227
+   228   624x              foreach ([$anchor, $config] as $path) {
+   229   624x                  if (is_file($path)) {
+   230   624x                      unlink($path);
    231                         }
    232                     }
    233
+   234   624x              if (is_dir($directory)) {
+   235   624x                  rmdir($directory);
    236                     }
    237                 }
    238
+   239   624x          if ($verified !== true) {
+   240    29x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
    241                 }
    242             }
    243
+   244     2x      private static function placeholder(string $config): OpenSSLCertificate
    245             {
+   246     2x          $options = self::configuration($config);
    247
+   248     2x          return self::issue(self::made(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]), 'a placeholder key'), $options);
    249             }
    250
    251             /** @return array{config: string, digest_alg: string, x509_extensions: string} */
+   252     4x      private static function configuration(string $config): array
    253             {
+   254     4x          self::written(Quietly::run(static fn(): false|int => file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[placeholder]', 'basicConstraints = critical, CA:FALSE', 'keyUsage = critical, digitalSignature', ''])))[0], $config);
    255
+   256     4x          return ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'placeholder'];
    257             }
    258
    259             /** @param array{config: string, digest_alg: string, x509_extensions: string} $options */
+   260     4x      private static function issue(OpenSSLAsymmetricKey $key, array $options): OpenSSLCertificate
    261             {
+   262     4x          $requestKey = $key;
+   263     4x          $request = self::made(openssl_csr_new(['commonName' => 'psr-components placeholder, trusted for nothing'], $requestKey, $options), 'a placeholder certificate request');
+   264     4x          $certificate = self::made(openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX)), 'a placeholder certificate');
+   265     4x          OpenSslErrors::drain();
    266
+   267     4x          return $certificate;
    268             }
    269
    270             /**
    271              * @template T of object
    272              *
    273              * @param T|bool $value
    274              *
    275              * @return T
    276              */
+   277     4x      private static function made(bool|object $value, string $what): object
    278             {
+   279     4x          return \is_object($value) ? $value : throw new HandshakeFailure(Alert::InternalError, sprintf('OpenSSL could not create %s for the certificate check', $what));
    280             }
    281
+   282   625x      private static function written(bool|int $result, string $path): bool|int
    283             {
+   284   625x          OpenSslErrors::drain();
    285
+   286   625x          return $result === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not write %s to check the server certificate chain. Make the temporary directory writable and give it free space', $path)) : $result;
    287             }
    288
+   289   624x      private static function created(false|string $path, string $what): string
    290             {
+   291   624x          return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    292             }
    293
    294             /** @param list<array{int, string}> $names */
+   295   595x      private static function checkHost(array $names, string $host): void
    296             {
+   297   595x          $address = inet_pton(trim($host, '[]'));
+   298   595x          $expected = strtolower($host);
    299
+   300   595x          foreach ($names as [$tag, $value]) {
+   301   593x              if ($address !== false ? $tag === 0x87 && $value === $address : $tag === 0x82 && self::dnsMatches(strtolower($value), $expected)) {
+   302   567x                  return;
    303                     }
    304                 }
    305
+   306    29x          $listed = array_map(static fn(array $name): string => $name[0] === 0x82 ? 'DNS:' . $name[1] : 'IP:' . self::address($name[1]), $names);
+   307    29x          $advice = self::ascii($host) ? 'Connect with a host name or IP address the certificate lists' : 'A host name is matched only when it and the name the certificate lists are ASCII: connect with the xn-- form of an internationalised name';
    308
+   309    29x          throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. %s', $host, $listed === [] ? 'no subjectAltName entries' : implode(', ', $listed), $advice));
    310             }
    311
+   312   239x      private static function ascii(string $value): bool
    313             {
+   314   239x          return preg_match('/[^\x21-\x7e]/', $value) !== 1;
    315             }
    316
+   317   231x      private static function dnsMatches(string $name, string $host): bool
    318             {
+   319   231x          if (!self::ascii($name) || !self::ascii($host)) {
+   320    10x              return false;
    321                 }
    322
+   323   221x          $pattern = \strlen($name) > 1 && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    324
+   325   221x          if ($pattern === $host) {
+   326   209x              return true;
    327                 }
    328
+   329    13x          $dot = strpos($host, '.');
    330
+   331    13x          return str_starts_with($pattern, '*.') && substr_count($pattern, '.') >= 2 && $dot !== false && $dot > 0 && substr($pattern, 1) === substr($host, $dot);
    332             }
    333
    334             /** @return list<array{int, string}> */
+   335   695x      private static function names(string $der, OpenSSLCertificate $certificate): array
    336             {
+   337   695x          [, $tbs] = self::element(self::whole($der, self::NOT_DER)[1], 0, self::NOT_DER);
+   338   695x          $names = [];
    339
+   340   695x          foreach (self::elements($tbs, self::NOT_DER) as [$tag, $field]) {
+   341   694x              if ($tag !== 0xA3) {
+   342   694x                  continue;
    343                     }
    344
+   345   694x              foreach (self::elements(self::whole($field, self::NOT_DER)[1], self::NOT_DER) as [, $extension]) {
+   346   694x                  $parts = self::elements($extension, self::NOT_DER);
    347
+   348   694x                  if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
+   349   690x                      [$string, $value] = $parts[\count($parts) - 1];
+   350   690x                      [$sequence, $generalNames] = self::whole($value, self::NAMES_NOT_DER);
    351
+   352   672x                      if ($string !== 0x04 || $sequence !== 0x30) {
+   353     6x                          throw new HandshakeFailure(Alert::BadCertificate, self::NAMES_NOT_DER);
    354                             }
    355
+   356   667x                      $names = [...$names, ...array_values(array_filter(self::elements($generalNames, self::NAMES_NOT_DER), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
    357                         }
    358                     }
    359                 }
    360
+   361   668x          $read = array_map(self::entry(...), $names);
+   362   668x          $reported = self::reported($certificate);
    363
+   364   668x          if ($reported !== $read) {
+   365     5x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate's DNS and IP subjectAltName entries read as %s here but as %s by OpenSSL, so its names cannot be trusted. Ask the server operator to reissue the certificate", self::quoted($read), $reported === null ? 'something it cannot decode' : self::quoted($reported)));
    366                 }
    367
+   368   664x          return $names;
    369             }
    370
    371             /** @param array{int, string} $name */
+   372   663x      private static function entry(array $name): string
    373             {
+   374   663x          [$tag, $value] = $name;
    375
+   376   663x          return $tag === 0x82 ? 'DNS:' . $value : 'IP Address:' . match (\strlen($value)) {
+   377   364x              4 => self::address($value),
+   378    11x              16 => implode(':', array_map(static fn(string $group): string => strtoupper(dechex((int) hexdec($group))), str_split(bin2hex($value), 4))),
+   379   663x              default => sprintf('<invalid length=%d>', \strlen($value)),
    380                 };
    381             }
    382
    383             /** @return list<string>|null */
+   384   668x      private static function reported(OpenSSLCertificate $certificate): ?array
    385             {
+   386   668x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   387   668x          OpenSslErrors::drain();
+   388   668x          $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;
    389
+   390   668x          if (!\is_string($listed)) {
+   391     2x              return null;
    392                 }
    393
+   394   667x          return array_values(array_filter(explode(', ', $listed), static fn(string $entry): bool => str_starts_with($entry, 'DNS:') || str_starts_with($entry, 'IP Address:')));
    395             }
    396
    397             /** @param list<string> $entries */
+   398     5x      private static function quoted(array $entries): string
    399             {
+   400     5x          return $entries === [] ? 'nothing' : implode(', ', array_map(static fn(string $entry): string => '"' . addcslashes($entry, "\0..\37\"\\\177..\377") . '"', $entries));
    401             }
    402
+   403   364x      private static function address(string $bytes): string
    404             {
+   405   364x          $text = inet_ntop($bytes);
    406
+   407   364x          return $text === false ? bin2hex($bytes) : $text;
    408             }
    409
    410             /** @return list<array{int, string}> */
+   411   695x      private static function elements(string $der, string $malformed): array
    412             {
+   413   695x          $elements = [];
    414
+   415   695x          for ($offset = 0; $offset < \strlen($der); $offset = $next) {
+   416   695x              [$tag, $content, $next] = self::element($der, $offset, $malformed);
+   417   695x              $elements[] = [$tag, $content];
    418                 }
    419
+   420   694x          return $elements;
    421             }
    422
    423             /** @return array{int, string} */
+   424   695x      private static function whole(string $der, string $malformed): array
    425             {
+   426   695x          [$tag, $content, $end] = self::element($der, 0, $malformed);
    427
+   428   695x          return $end === \strlen($der) ? [$tag, $content] : throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    429             }
    430
    431             /** @return array{int, string, int} */
+   432   695x      private static function element(string $der, int $offset, string $malformed): array
    433             {
+   434   695x          $header = substr($der, $offset, 2);
    435
+   436   695x          if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
+   437     3x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    438                 }
    439
+   440   695x          $length = \ord($header[1]);
+   441   695x          $start = $offset + 2;
    442
+   443   695x          if ($length >= 0x80) {
+   444   695x              $size = $length & 0x7F;
+   445   695x              $bytes = substr($der, $start, $size);
    446
+   447   695x              if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
+   448    12x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    449                     }
    450
+   451   695x              $length = (int) hexdec(bin2hex($bytes));
+   452   695x              $start += $size;
    453
+   454   695x              if ($length < 0x80) {
+   455     2x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    456                     }
    457                 }
    458
+   459   695x          if ($length > \strlen($der) - $start) {
+   460     5x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    461                 }
    462
+   463   695x          return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    464             }
    465
+   466   699x      private static function pem(string $der): string
    467             {
+   468   699x          return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    469             }
    470         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
