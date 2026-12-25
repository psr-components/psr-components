[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `CertificateValidator.php`

# `packages/http-client/src/Internal/Tls13/CertificateValidator.php`

**100.0%** of lines covered: 164 of 164.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Tls13/CertificateValidator.php) at `e0a16b1`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    77   769x      public function __construct(private readonly Tls $tls) {}
     78
     79             /** @param list<string> $chainDer */
+    80   668x      public function validate(array $chainDer, string $host): void
     81             {
+    82   668x          if (!$this->tls->verify) {
+    83    32x              return;
     84                 }
     85
+    86   636x          $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
+    87   630x          $certificates = array_map(self::certificate(...), $chainDer);
+    88   625x          $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');
+    89   621x          $names = self::names($chainDer[0], $leaf);
     90
+    91   609x          foreach ($certificates as $index => $certificate) {
+    92   609x              self::inspect($certificate, $chainDer[$index], $index === 0);
     93                 }
     94
+    95   571x          self::checkChain($leaf, $chainDer, $store);
+    96   543x          self::checkHost($names, $host);
     97             }
     98
     99             /** @return list<array{int, string}> */
+   100    22x      public static function subjectAltNames(string $der): array
    101             {
+   102    22x          return self::names($der, self::certificate($der));
    103             }
    104
+   105   646x      private static function certificate(string $der): OpenSSLCertificate
    106             {
+   107   646x          $pem = self::pem($der);
+   108   646x          [$certificate] = Quietly::run(static fn(): false|OpenSSLCertificate => openssl_x509_read($pem));
+   109   646x          $exported = $certificate !== false && openssl_x509_export($certificate, $roundTrip) && $roundTrip === $pem;
+   110   646x          OpenSslErrors::drain();
    111
+   112   646x          if ($certificate === false || !$exported) {
+   113     5x              throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
    114                 }
    115
+   116   643x          return $certificate;
    117             }
    118
+   119   609x      private static function inspect(OpenSSLCertificate $certificate, string $der, bool $leaf): void
    120             {
+   121   609x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   122   609x          $key = openssl_pkey_get_public($certificate);
+   123   609x          $details = $key === false ? false : openssl_pkey_get_details($key);
+   124   609x          $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
+   125   609x          OpenSslErrors::drain();
    126
+   127   609x          $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
+   128   609x          $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
+   129   609x          $from = \is_array($parsed) && \is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
+   130   609x          $to = \is_array($parsed) && \is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
+   131   609x          $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;
+   132   609x          [$keyType, $signatureType, $parameters] = self::algorithms($der);
+   133   609x          [$minimum, $algorithm] = self::KEYS[$keyType] ?? throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a key of a type this client does not accept (%s): it accepts RSA and RSA-PSS keys of 2048 bits or more, EC keys of 256 bits or more, and Ed25519 and Ed448 keys. Ask the server operator for a certificate with one of those', $name, self::dotted($keyType)));
    134
+   135   607x          if ($signature === null || $bits === null) {
+   136     1x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
    137                 }
    138
+   139   606x          if ($bits < $minimum) {
+   140     9x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
    141                 }
    142
+   143   603x          $refused = $signatureType === self::RSA_PSS ? self::refusedPssHash($parameters) : (\in_array($signatureType, self::SIGNATURES, true) ? null : $signature);
    144
+   145   603x          if (!$selfSigned && $refused !== null) {
+   146    20x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which this client does not accept because it is too weak or not an algorithm it knows: it accepts SHA-2 from SHA-224 up, SHA-3, Ed25519 and Ed448. Ask the server operator to reissue it with SHA-256 or stronger', $name, $refused));
    147                 }
    148
+   149   587x          if ($leaf) {
+   150   587x              self::checkDates($name, $from, $to);
    151                 }
    152             }
    153
+   154   587x      private static function checkDates(string $name, ?int $from, ?int $to): void
    155             {
+   156   587x          $now = time();
    157
+   158   587x          if ($from !== null && $now < $from) {
+   159     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate %s is not valid until %s UTC. Check that this system's clock is right, or ask the server operator for a certificate that is valid now", $name, gmdate('Y-m-d H:i:s', $from)));
    160                 }
    161
+   162   584x          if ($to !== null && $now > $to) {
+   163     3x              throw new HandshakeFailure(Alert::CertificateExpired, sprintf("the server certificate %s expired on %s UTC. Ask the server operator to renew it, or check that this system's clock is right", $name, gmdate('Y-m-d H:i:s', $to)));
    164                 }
    165             }
    166
    167             /** @return array{string, string, string} */
+   168   609x      private static function algorithms(string $der): array
    169             {
+   170   609x          $certificate = self::elements(self::whole($der, self::NOT_DER)[1], self::NOT_DER);
+   171   609x          $fields = self::elements($certificate[0][1] ?? '', self::NOT_DER);
+   172   609x          $key = self::elements($fields[($fields[0][0] ?? 0) === 0xA0 ? 6 : 5][1] ?? '', self::NOT_DER);
+   173   609x          $signature = self::elements($certificate[1][1] ?? '', self::NOT_DER);
    174
+   175   609x          return [self::elements($key[0][1] ?? '', self::NOT_DER)[0][1] ?? '', $signature[0][1] ?? '', $signature[1][1] ?? ''];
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
+   209   571x      private static function checkChain(OpenSSLCertificate $leaf, array $chainDer, array $store): void
    210             {
+   211   571x          $untrusted = self::created(tempnam(sys_get_temp_dir(), 'psr-tls13-'), 'a temporary file in ' . sys_get_temp_dir());
+   212   571x          $directory = $untrusted . '.trust';
+   213   571x          $anchor = $directory . '/placeholder.pem';
+   214   571x          $config = $directory . '/placeholder.cnf';
    215
    216                 try {
+   217   571x              chmod($untrusted, 0o600);
+   218   571x              $chain = implode('', array_map(self::pem(...), $chainDer));
+   219   571x              self::written(Quietly::run(static fn(): false|int => file_put_contents($untrusted, $chain))[0], $untrusted);
+   220   571x              self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
+   221   571x              $placeholder = self::$placeholder ??= self::placeholder($config);
+   222   571x              self::written(Quietly::run(static fn(): false|int => openssl_x509_export($placeholder, $pem) ? file_put_contents($anchor, $pem) : false)[0], $anchor);
+   223   571x              [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
+   224   571x              $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...OpenSslErrors::drain()];
    225                 } finally {
+   226   571x              unlink($untrusted);
    227
+   228   571x              foreach ([$anchor, $config] as $path) {
+   229   571x                  if (is_file($path)) {
+   230   571x                      unlink($path);
    231                         }
    232                     }
    233
+   234   571x              if (is_dir($directory)) {
+   235   571x                  rmdir($directory);
    236                     }
    237                 }
    238
+   239   571x          if ($verified !== true) {
+   240    28x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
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
+   282   572x      private static function written(bool|int $result, string $path): bool|int
    283             {
+   284   572x          OpenSslErrors::drain();
    285
+   286   572x          return $result === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not write %s to check the server certificate chain. Make the temporary directory writable and give it free space', $path)) : $result;
    287             }
    288
+   289   571x      private static function created(false|string $path, string $what): string
    290             {
+   291   571x          return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    292             }
    293
    294             /** @param list<array{int, string}> $names */
+   295   543x      private static function checkHost(array $names, string $host): void
    296             {
+   297   543x          $address = inet_pton(trim($host, '[]'));
+   298   543x          $expected = strtolower($host);
    299
+   300   543x          foreach ($names as [$tag, $value]) {
+   301   541x              if ($address !== false ? $tag === 0x87 && $value === $address : $tag === 0x82 && self::dnsMatches(strtolower($value), $expected)) {
+   302   523x                  return;
    303                     }
    304                 }
    305
+   306    21x          $listed = array_map(static fn(array $name): string => $name[0] === 0x82 ? 'DNS:' . $name[1] : 'IP:' . self::address($name[1]), $names);
    307
+   308    21x          throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. Connect with a host name or IP address the certificate lists', $host, $listed === [] ? 'no subjectAltName entries' : implode(', ', $listed)));
    309             }
    310
+   311   215x      private static function dnsMatches(string $name, string $host): bool
    312             {
+   313   215x          $pattern = \strlen($name) > 1 && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    314
+   315   215x          if ($pattern === $host) {
+   316   201x              return true;
    317                 }
    318
+   319    15x          $dot = strpos($host, '.');
    320
+   321    15x          return str_starts_with($pattern, '*.') && substr_count($pattern, '.') >= 2 && $dot !== false && $dot > 0 && substr($pattern, 1) === substr($host, $dot);
    322             }
    323
    324             /** @return list<array{int, string}> */
+   325   642x      private static function names(string $der, OpenSSLCertificate $certificate): array
    326             {
+   327   642x          [, $tbs] = self::element(self::whole($der, self::NOT_DER)[1], 0, self::NOT_DER);
+   328   642x          $names = [];
    329
+   330   642x          foreach (self::elements($tbs, self::NOT_DER) as [$tag, $field]) {
+   331   641x              if ($tag !== 0xA3) {
+   332   641x                  continue;
    333                     }
    334
+   335   641x              foreach (self::elements(self::whole($field, self::NOT_DER)[1], self::NOT_DER) as [, $extension]) {
+   336   641x                  $parts = self::elements($extension, self::NOT_DER);
    337
+   338   641x                  if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
+   339   637x                      [$string, $value] = $parts[\count($parts) - 1];
+   340   637x                      [$sequence, $generalNames] = self::whole($value, self::NAMES_NOT_DER);
    341
+   342   619x                      if ($string !== 0x04 || $sequence !== 0x30) {
+   343     6x                          throw new HandshakeFailure(Alert::BadCertificate, self::NAMES_NOT_DER);
    344                             }
    345
+   346   614x                      $names = [...$names, ...array_values(array_filter(self::elements($generalNames, self::NAMES_NOT_DER), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
    347                         }
    348                     }
    349                 }
    350
+   351   615x          $read = array_map(self::entry(...), $names);
+   352   615x          $reported = self::reported($certificate);
    353
+   354   615x          if ($reported !== $read) {
+   355     5x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate's DNS and IP subjectAltName entries read as %s here but as %s by OpenSSL, so its names cannot be trusted. Ask the server operator to reissue the certificate", self::quoted($read), $reported === null ? 'something it cannot decode' : self::quoted($reported)));
    356                 }
    357
+   358   611x          return $names;
    359             }
    360
    361             /** @param array{int, string} $name */
+   362   610x      private static function entry(array $name): string
    363             {
+   364   610x          [$tag, $value] = $name;
    365
+   366   610x          return $tag === 0x82 ? 'DNS:' . $value : 'IP Address:' . match (\strlen($value)) {
+   367   328x              4 => self::address($value),
+   368    11x              16 => implode(':', array_map(static fn(string $group): string => strtoupper(dechex((int) hexdec($group))), str_split(bin2hex($value), 4))),
+   369   610x              default => sprintf('<invalid length=%d>', \strlen($value)),
    370                 };
    371             }
    372
    373             /** @return list<string>|null */
+   374   615x      private static function reported(OpenSSLCertificate $certificate): ?array
    375             {
+   376   615x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   377   615x          OpenSslErrors::drain();
+   378   615x          $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;
    379
+   380   615x          if (!\is_string($listed)) {
+   381     2x              return null;
    382                 }
    383
+   384   614x          return array_values(array_filter(explode(', ', $listed), static fn(string $entry): bool => str_starts_with($entry, 'DNS:') || str_starts_with($entry, 'IP Address:')));
    385             }
    386
    387             /** @param list<string> $entries */
+   388     5x      private static function quoted(array $entries): string
    389             {
+   390     5x          return $entries === [] ? 'nothing' : implode(', ', array_map(static fn(string $entry): string => '"' . addcslashes($entry, "\0..\37\"\\\177..\377") . '"', $entries));
    391             }
    392
+   393   328x      private static function address(string $bytes): string
    394             {
+   395   328x          $text = inet_ntop($bytes);
    396
+   397   328x          return $text === false ? bin2hex($bytes) : $text;
    398             }
    399
    400             /** @return list<array{int, string}> */
+   401   642x      private static function elements(string $der, string $malformed): array
    402             {
+   403   642x          $elements = [];
    404
+   405   642x          for ($offset = 0; $offset < \strlen($der); $offset = $next) {
+   406   642x              [$tag, $content, $next] = self::element($der, $offset, $malformed);
+   407   642x              $elements[] = [$tag, $content];
    408                 }
    409
+   410   641x          return $elements;
    411             }
    412
    413             /** @return array{int, string} */
+   414   642x      private static function whole(string $der, string $malformed): array
    415             {
+   416   642x          [$tag, $content, $end] = self::element($der, 0, $malformed);
    417
+   418   642x          return $end === \strlen($der) ? [$tag, $content] : throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    419             }
    420
    421             /** @return array{int, string, int} */
+   422   642x      private static function element(string $der, int $offset, string $malformed): array
    423             {
+   424   642x          $header = substr($der, $offset, 2);
    425
+   426   642x          if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
+   427     3x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    428                 }
    429
+   430   642x          $length = \ord($header[1]);
+   431   642x          $start = $offset + 2;
    432
+   433   642x          if ($length >= 0x80) {
+   434   642x              $size = $length & 0x7F;
+   435   642x              $bytes = substr($der, $start, $size);
    436
+   437   642x              if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
+   438    12x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    439                     }
    440
+   441   642x              $length = (int) hexdec(bin2hex($bytes));
+   442   642x              $start += $size;
    443
+   444   642x              if ($length < 0x80) {
+   445     2x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    446                     }
    447                 }
    448
+   449   642x          if ($length > \strlen($der) - $start) {
+   450     5x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    451                 }
    452
+   453   642x          return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    454             }
    455
+   456   646x      private static function pem(string $der): string
    457             {
+   458   646x          return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    459             }
    460         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
