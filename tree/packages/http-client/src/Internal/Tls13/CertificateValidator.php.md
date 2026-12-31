[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `CertificateValidator.php`

# `packages/http-client/src/Internal/Tls13/CertificateValidator.php`

**100.0%** of lines covered: 168 of 168.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Tls13/CertificateValidator.php) at `7d2aeea`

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
     10         use PsrComponents\Http\Client\Internal\Quote;
     11         use PsrComponents\Http\Client\Tls;
     12
     13         /**
     14          * @internal
     15          */
     16         final class CertificateValidator
     17         {
     18             private const string SUBJECT_ALT_NAME = "\x06\x03\x55\x1d\x11";
     19
     20             private const string RSA_PSS = "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0a";
     21
     22             private const string SHA1 = "\x2b\x0e\x03\x02\x1a";
     23
     24             private const array KEYS = [
     25                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" => [2048, 'RSA'],
     26                 self::RSA_PSS => [2048, 'RSA-PSS'],
     27                 "\x2a\x86\x48\xce\x3d\x02\x01" => [256, 'EC'],
     28                 "\x2b\x65\x70" => [0, 'Ed25519'],
     29                 "\x2b\x65\x71" => [0, 'Ed448'],
     30             ];
     31
     32             private const array SIGNATURES = [
     33                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0b",
     34                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0c",
     35                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0d",
     36                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0e",
     37                 "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x10",
     38                 "\x2a\x86\x48\xce\x3d\x04\x03\x01",
     39                 "\x2a\x86\x48\xce\x3d\x04\x03\x02",
     40                 "\x2a\x86\x48\xce\x3d\x04\x03\x03",
     41                 "\x2a\x86\x48\xce\x3d\x04\x03\x04",
     42                 "\x60\x86\x48\x01\x65\x03\x04\x03\x09",
     43                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0a",
     44                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0b",
     45                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0c",
     46                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0d",
     47                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0e",
     48                 "\x60\x86\x48\x01\x65\x03\x04\x03\x0f",
     49                 "\x60\x86\x48\x01\x65\x03\x04\x03\x10",
     50                 "\x2b\x65\x70",
     51                 "\x2b\x65\x71",
     52             ];
     53
     54             private const array PSS_HASHES = [
     55                 "\x60\x86\x48\x01\x65\x03\x04\x02\x01",
     56                 "\x60\x86\x48\x01\x65\x03\x04\x02\x02",
     57                 "\x60\x86\x48\x01\x65\x03\x04\x02\x03",
     58                 "\x60\x86\x48\x01\x65\x03\x04\x02\x04",
     59                 "\x60\x86\x48\x01\x65\x03\x04\x02\x06",
     60                 "\x60\x86\x48\x01\x65\x03\x04\x02\x07",
     61                 "\x60\x86\x48\x01\x65\x03\x04\x02\x08",
     62                 "\x60\x86\x48\x01\x65\x03\x04\x02\x09",
     63                 "\x60\x86\x48\x01\x65\x03\x04\x02\x0a",
     64             ];
     65
     66             private const array REFUSED_HASH_NAMES = [
     67                 self::SHA1 => 'SHA-1',
     68                 "\x2a\x86\x48\x86\xf7\x0d\x02\x05" => 'MD5',
     69                 "\x2b\x24\x03\x02\x01" => 'RIPEMD-160',
     70             ];
     71
     72             private const string NOT_DER = 'the server certificate is not DER-encoded, so its names and signature algorithm cannot be read reliably. Ask the server operator to reissue the certificate';
     73
     74             private const string NAMES_NOT_DER = 'the server certificate has a subjectAltName extension that is not valid DER, so its names cannot be trusted. Ask the server operator to reissue the certificate';
     75
     76             private static ?OpenSSLCertificate $placeholder = null;
     77
+    78   875x      public function __construct(private readonly Tls $tls) {}
     79
     80             /** @param list<string> $chainDer */
+    81   749x      public function validate(array $chainDer, string $host): void
     82             {
+    83   749x          if (!$this->tls->verify) {
+    84    36x              return;
     85                 }
     86
+    87   713x          $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
+    88   706x          $certificates = array_map(self::certificate(...), $chainDer);
+    89   701x          $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');
+    90   697x          $names = self::names($chainDer[0], $leaf);
     91
+    92   685x          foreach ($certificates as $index => $certificate) {
+    93   685x              self::inspect($certificate, $chainDer[$index], $index === 0);
     94                 }
     95
+    96   647x          self::checkChain($leaf, $chainDer, $store);
+    97   618x          self::checkHost($names, $host);
     98             }
     99
    100             /** @return list<array{int, string}> */
+   101    22x      public static function subjectAltNames(string $der): array
    102             {
+   103    22x          return self::names($der, self::certificate($der));
    104             }
    105
+   106   722x      private static function certificate(string $der): OpenSSLCertificate
    107             {
+   108   722x          $pem = self::pem($der);
+   109   722x          [$certificate] = Quietly::run(static fn(): false|OpenSSLCertificate => openssl_x509_read($pem));
+   110   722x          $exported = $certificate !== false && openssl_x509_export($certificate, $roundTrip) && $roundTrip === $pem;
+   111   722x          OpenSslErrors::drain();
    112
+   113   722x          if ($certificate === false || !$exported) {
+   114     5x              throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
    115                 }
    116
+   117   719x          return $certificate;
    118             }
    119
+   120   685x      private static function inspect(OpenSSLCertificate $certificate, string $der, bool $leaf): void
    121             {
+   122   685x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   123   685x          $key = openssl_pkey_get_public($certificate);
+   124   685x          $details = $key === false ? false : openssl_pkey_get_details($key);
+   125   685x          $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
+   126   685x          OpenSslErrors::drain();
    127
+   128   685x          $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
+   129   685x          $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
+   130   685x          $from = \is_array($parsed) && \is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
+   131   685x          $to = \is_array($parsed) && \is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
+   132   685x          $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;
+   133   685x          [$keyType, $signatureType, $parameters] = self::algorithms($der);
+   134   685x          [$minimum, $algorithm] = self::KEYS[$keyType] ?? throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a key of a type this client does not accept (%s): it accepts RSA and RSA-PSS keys of 2048 bits or more, EC keys of 256 bits or more, and Ed25519 and Ed448 keys. Ask the server operator for a certificate with one of those', $name, self::dotted($keyType)));
    135
+   136   683x          if ($signature === null || $bits === null) {
+   137     1x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
    138                 }
    139
+   140   682x          if ($bits < $minimum) {
+   141     9x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
    142                 }
    143
+   144   679x          $refused = $signatureType === self::RSA_PSS ? self::refusedPssHash($parameters) : (\in_array($signatureType, self::SIGNATURES, true) ? null : $signature);
    145
+   146   679x          if (!$selfSigned && $refused !== null) {
+   147    20x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which this client does not accept because it is too weak or not an algorithm it knows: it accepts SHA-2 from SHA-224 up, SHA-3, Ed25519 and Ed448. Ask the server operator to reissue it with SHA-256 or stronger', $name, $refused));
    148                 }
    149
+   150   663x          if ($leaf) {
+   151   663x              self::checkDates($name, $from, $to);
    152                 }
    153             }
    154
+   155   663x      private static function checkDates(string $name, ?int $from, ?int $to): void
    156             {
+   157   663x          $now = time();
    158
+   159   663x          if ($from !== null && $now < $from) {
+   160     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate %s is not valid until %s UTC. Check that this system's clock is right, or ask the server operator for a certificate that is valid now", $name, gmdate('Y-m-d H:i:s', $from)));
    161                 }
    162
+   163   660x          if ($to !== null && $now > $to) {
+   164     3x              throw new HandshakeFailure(Alert::CertificateExpired, sprintf("the server certificate %s expired on %s UTC. Ask the server operator to renew it, or check that this system's clock is right", $name, gmdate('Y-m-d H:i:s', $to)));
    165                 }
    166             }
    167
    168             /** @return array{string, string, string} */
+   169   685x      private static function algorithms(string $der): array
    170             {
+   171   685x          $certificate = self::elements(self::whole($der, self::NOT_DER)[1], self::NOT_DER);
+   172   685x          $fields = self::elements($certificate[0][1] ?? '', self::NOT_DER);
+   173   685x          $key = self::elements($fields[($fields[0][0] ?? 0) === 0xA0 ? 6 : 5][1] ?? '', self::NOT_DER);
+   174   685x          $signature = self::elements($certificate[1][1] ?? '', self::NOT_DER);
    175
+   176   685x          return [self::elements($key[0][1] ?? '', self::NOT_DER)[0][1] ?? '', $signature[0][1] ?? '', $signature[1][1] ?? ''];
    177             }
    178
+   179    24x      private static function refusedPssHash(string $parameters): ?string
    180             {
+   181    24x          $hash = array_first(array_filter(self::elements($parameters, self::NOT_DER), static fn(array $parameter): bool => $parameter[0] === 0xA0))[1] ?? null;
+   182    24x          $oid = $hash === null ? self::SHA1 : (self::elements(self::whole($hash, self::NOT_DER)[1], self::NOT_DER)[0][1] ?? '');
    183
+   184    24x          return \in_array($oid, self::PSS_HASHES, true) ? null : 'RSASSA-PSS with ' . (self::REFUSED_HASH_NAMES[$oid] ?? 'the hash ' . self::dotted($oid));
    185             }
    186
+   187     8x      private static function dotted(string $oid): string
    188             {
+   189     8x          $arcs = [];
+   190     8x          $arc = 0;
    191
+   192     8x          foreach (array_map(\ord(...), str_split(substr($oid, 0, 16))) as $byte) {
+   193     8x              $arc = $arc << 7 | $byte & 0x7F;
    194
+   195     8x              if ($byte < 0x80) {
+   196     8x                  $arcs[] = $arc;
+   197     8x                  $arc = 0;
    198                     }
    199                 }
    200
+   201     8x          $first = min(2, intdiv($arcs[0] ?? 0, 40));
    202
+   203     8x          return implode('.', [$first, ($arcs[0] ?? 0) - 40 * $first, ...\array_slice($arcs, 1)]);
    204             }
    205
    206             /**
    207              * @param list<string> $chainDer
    208              * @param array{files: list<string>, dirs: list<string>} $store
    209              */
+   210   647x      private static function checkChain(OpenSSLCertificate $leaf, array $chainDer, array $store): void
    211             {
+   212   647x          $untrusted = self::created(tempnam(sys_get_temp_dir(), 'psr-tls13-'), 'a temporary file in ' . sys_get_temp_dir());
+   213   647x          $directory = $untrusted . '.trust';
+   214   647x          $anchor = $directory . '/placeholder.pem';
+   215   647x          $config = $directory . '/placeholder.cnf';
    216
    217                 try {
+   218   647x              chmod($untrusted, 0o600);
+   219   647x              $chain = implode('', array_map(self::pem(...), $chainDer));
+   220   647x              self::written(Quietly::run(static fn(): false|int => file_put_contents($untrusted, $chain))[0], $untrusted);
+   221   647x              self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
+   222   647x              $placeholder = self::$placeholder ??= self::placeholder($config);
+   223   647x              self::written(Quietly::run(static fn(): false|int => openssl_x509_export($placeholder, $pem) ? file_put_contents($anchor, $pem) : false)[0], $anchor);
+   224   647x              [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
+   225   647x              $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...OpenSslErrors::drain()];
    226                 } finally {
+   227   647x              unlink($untrusted);
    228
+   229   647x              foreach ([$anchor, $config] as $path) {
+   230   647x                  if (is_file($path)) {
+   231   647x                      unlink($path);
    232                         }
    233                     }
    234
+   235   647x              if (is_dir($directory)) {
+   236   647x                  rmdir($directory);
    237                     }
    238                 }
    239
+   240   647x          if ($verified !== true) {
+   241    29x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
    242                 }
    243             }
    244
+   245     2x      private static function placeholder(string $config): OpenSSLCertificate
    246             {
+   247     2x          $options = self::configuration($config);
    248
+   249     2x          return self::issue(self::made(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]), 'a placeholder key'), $options);
    250             }
    251
    252             /** @return array{config: string, digest_alg: string, x509_extensions: string} */
+   253     4x      private static function configuration(string $config): array
    254             {
+   255     4x          self::written(Quietly::run(static fn(): false|int => file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[placeholder]', 'basicConstraints = critical, CA:FALSE', 'keyUsage = critical, digitalSignature', ''])))[0], $config);
    256
+   257     4x          return ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'placeholder'];
    258             }
    259
    260             /** @param array{config: string, digest_alg: string, x509_extensions: string} $options */
+   261     4x      private static function issue(OpenSSLAsymmetricKey $key, array $options): OpenSSLCertificate
    262             {
+   263     4x          $requestKey = $key;
+   264     4x          $request = self::made(openssl_csr_new(['commonName' => 'psr-components placeholder, trusted for nothing'], $requestKey, $options), 'a placeholder certificate request');
+   265     4x          $certificate = self::made(openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX)), 'a placeholder certificate');
+   266     4x          OpenSslErrors::drain();
    267
+   268     4x          return $certificate;
    269             }
    270
    271             /**
    272              * @template T of object
    273              *
    274              * @param T|bool $value
    275              *
    276              * @return T
    277              */
+   278     4x      private static function made(bool|object $value, string $what): object
    279             {
+   280     4x          return \is_object($value) ? $value : throw new HandshakeFailure(Alert::InternalError, sprintf('OpenSSL could not create %s for the certificate check', $what));
    281             }
    282
+   283   648x      private static function written(bool|int $result, string $path): bool|int
    284             {
+   285   648x          OpenSslErrors::drain();
    286
+   287   648x          return $result === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not write %s to check the server certificate chain. Make the temporary directory writable and give it free space', $path)) : $result;
    288             }
    289
+   290   647x      private static function created(false|string $path, string $what): string
    291             {
+   292   647x          return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    293             }
    294
    295             /** @param list<array{int, string}> $names */
+   296   618x      private static function checkHost(array $names, string $host): void
    297             {
+   298   618x          $address = inet_pton(trim($host, '[]'));
+   299   618x          $expected = strtolower($host);
    300
+   301   618x          foreach ($names as [$tag, $value]) {
+   302   616x              if ($address !== false ? $tag === 0x87 && $value === $address : $tag === 0x82 && self::dnsMatches(strtolower($value), $expected)) {
+   303   588x                  return;
    304                     }
    305                 }
    306
+   307    31x          $listed = array_map(static fn(array $name): string => $name[0] === 0x82 ? 'DNS:' . $name[1] : 'IP:' . self::address($name[1]), $names);
+   308    31x          $advice = self::ascii($host) ? 'Connect with a host name or IP address the certificate lists' : 'A host name is matched only when it and the name the certificate lists are ASCII: connect with the xn-- form of an internationalised name';
    309
+   310    31x          throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. %s', Quote::text($host), $listed === [] ? 'no subjectAltName entries' : Quote::list($listed), $advice));
    311             }
    312
+   313   246x      private static function ascii(string $value): bool
    314             {
+   315   246x          return preg_match('/[^\x21-\x7e]/', $value) !== 1;
    316             }
    317
+   318   238x      private static function dnsMatches(string $name, string $host): bool
    319             {
+   320   238x          if (!self::ascii($name) || !self::ascii($host)) {
+   321    11x              return false;
    322                 }
    323
+   324   228x          $pattern = \strlen($name) > 1 && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    325
+   326   228x          if ($pattern === $host) {
+   327   214x              return true;
    328                 }
    329
+   330    15x          $dot = strpos($host, '.');
    331
+   332    15x          return str_starts_with($pattern, '*.') && substr_count($pattern, '.') >= 2 && $dot !== false && $dot > 0 && substr($pattern, 1) === substr($host, $dot);
    333             }
    334
    335             /** @return list<array{int, string}> */
+   336   718x      private static function names(string $der, OpenSSLCertificate $certificate): array
    337             {
+   338   718x          [, $tbs] = self::element(self::whole($der, self::NOT_DER)[1], 0, self::NOT_DER);
+   339   718x          $names = [];
    340
+   341   718x          foreach (self::elements($tbs, self::NOT_DER) as [$tag, $field]) {
+   342   717x              if ($tag !== 0xA3) {
+   343   717x                  continue;
    344                     }
    345
+   346   717x              foreach (self::elements(self::whole($field, self::NOT_DER)[1], self::NOT_DER) as [, $extension]) {
+   347   717x                  $parts = self::elements($extension, self::NOT_DER);
    348
+   349   717x                  if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
+   350   713x                      [$string, $value] = $parts[\count($parts) - 1];
+   351   713x                      [$sequence, $generalNames] = self::whole($value, self::NAMES_NOT_DER);
    352
+   353   695x                      if ($string !== 0x04 || $sequence !== 0x30) {
+   354     6x                          throw new HandshakeFailure(Alert::BadCertificate, self::NAMES_NOT_DER);
    355                             }
    356
+   357   690x                      $names = [...$names, ...array_values(array_filter(self::elements($generalNames, self::NAMES_NOT_DER), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
    358                         }
    359                     }
    360                 }
    361
+   362   691x          $read = array_map(self::entry(...), $names);
+   363   691x          $reported = self::reported($certificate);
    364
+   365   691x          if ($reported !== $read) {
+   366     5x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate's DNS and IP subjectAltName entries read as %s here but as %s by OpenSSL, so its names cannot be trusted. Ask the server operator to reissue the certificate", self::quoted($read), $reported === null ? 'something it cannot decode' : self::quoted($reported)));
    367                 }
    368
+   369   687x          return $names;
    370             }
    371
    372             /** @param array{int, string} $name */
+   373   686x      private static function entry(array $name): string
    374             {
+   375   686x          [$tag, $value] = $name;
    376
+   377   686x          return $tag === 0x82 ? 'DNS:' . $value : 'IP Address:' . match (\strlen($value)) {
+   378   382x              4 => self::address($value),
+   379   382x              16 => implode(':', array_map(static fn(string $group): string => strtoupper(dechex((int) hexdec($group))), str_split(bin2hex($value), 4))),
+   380   686x              default => sprintf('<invalid length=%d>', \strlen($value)),
    381                 };
    382             }
    383
    384             /** @return list<string>|null */
+   385   691x      private static function reported(OpenSSLCertificate $certificate): ?array
    386             {
+   387   691x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   388   691x          OpenSslErrors::drain();
+   389   691x          $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;
    390
+   391   691x          if (!\is_string($listed)) {
+   392     2x              return null;
    393                 }
    394
+   395   690x          return array_values(array_filter(explode(', ', $listed), static fn(string $entry): bool => str_starts_with($entry, 'DNS:') || str_starts_with($entry, 'IP Address:')));
    396             }
    397
    398             /** @param list<string> $entries */
+   399     5x      private static function quoted(array $entries): string
    400             {
+   401     5x          return $entries === [] ? 'nothing' : implode(', ', array_map(static fn(string $entry): string => '"' . addcslashes($entry, "\0..\37\"\\\177..\377") . '"', $entries));
    402             }
    403
+   404   382x      private static function address(string $bytes): string
    405             {
+   406   382x          $text = inet_ntop($bytes);
    407
+   408   382x          return $text === false ? bin2hex($bytes) : $text;
    409             }
    410
    411             /** @return list<array{int, string}> */
+   412   718x      private static function elements(string $der, string $malformed): array
    413             {
+   414   718x          $elements = [];
    415
+   416   718x          for ($offset = 0; $offset < \strlen($der); $offset = $next) {
+   417   718x              [$tag, $content, $next] = self::element($der, $offset, $malformed);
+   418   718x              $elements[] = [$tag, $content];
    419                 }
    420
+   421   717x          return $elements;
    422             }
    423
    424             /** @return array{int, string} */
+   425   718x      private static function whole(string $der, string $malformed): array
    426             {
+   427   718x          [$tag, $content, $end] = self::element($der, 0, $malformed);
    428
+   429   718x          return $end === \strlen($der) ? [$tag, $content] : throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    430             }
    431
    432             /** @return array{int, string, int} */
+   433   718x      private static function element(string $der, int $offset, string $malformed): array
    434             {
+   435   718x          $header = substr($der, $offset, 2);
    436
+   437   718x          if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
+   438     3x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    439                 }
    440
+   441   718x          $length = \ord($header[1]);
+   442   718x          $start = $offset + 2;
    443
+   444   718x          if ($length >= 0x80) {
+   445   718x              $size = $length & 0x7F;
+   446   718x              $bytes = substr($der, $start, $size);
    447
+   448   718x              if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
+   449    12x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    450                     }
    451
+   452   718x              $length = (int) hexdec(bin2hex($bytes));
+   453   718x              $start += $size;
    454
+   455   718x              if ($length < 0x80) {
+   456     2x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    457                     }
    458                 }
    459
+   460   718x          if ($length > \strlen($der) - $start) {
+   461     5x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    462                 }
    463
+   464   718x          return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    465             }
    466
+   467   722x      private static function pem(string $der): string
    468             {
+   469   722x          return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    470             }
    471         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
