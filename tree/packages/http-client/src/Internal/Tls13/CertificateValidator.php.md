[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `CertificateValidator.php`

# `packages/http-client/src/Internal/Tls13/CertificateValidator.php`

**100.0%** of lines covered: 152 of 152.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Tls13/CertificateValidator.php) at `999cced`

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
     19             private const array WEAK_PSS_HASHES = [
     20                 "\x2b\x0e\x03\x02\x1a" => 'SHA-1',
     21                 "\x2a\x86\x48\x86\xf7\x0d\x02\x05" => 'MD5',
     22             ];
     23
     24             private const string NOT_DER = 'the server certificate is not DER-encoded, so its names and signature algorithm cannot be read reliably. Ask the server operator to reissue the certificate';
     25
     26             private const string NAMES_NOT_DER = 'the server certificate has a subjectAltName extension that is not valid DER, so its names cannot be trusted. Ask the server operator to reissue the certificate';
     27
     28             private const array MINIMUM_BITS = [
     29                 OPENSSL_KEYTYPE_RSA => [2048, 'RSA'],
     30                 OPENSSL_KEYTYPE_DSA => [2048, 'DSA'],
     31                 OPENSSL_KEYTYPE_EC => [256, 'EC'],
     32             ];
     33
     34             private static ?OpenSSLCertificate $placeholder = null;
     35
+    36   333x      public function __construct(private readonly Tls $tls) {}
     37
     38             /** @param list<string> $chainDer */
+    39   285x      public function validate(array $chainDer, string $host): void
     40             {
+    41   285x          if (!$this->tls->verify) {
+    42     5x              return;
     43                 }
     44
+    45   280x          $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
+    46   274x          $certificates = array_map(self::certificate(...), $chainDer);
+    47   270x          $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');
+    48   269x          $names = self::names($chainDer[0], $leaf);
     49
+    50   259x          foreach ($certificates as $index => $certificate) {
+    51   259x              self::inspect($certificate, $chainDer[$index], $index === 0);
     52                 }
     53
+    54   237x          self::checkChain($leaf, $chainDer, $store);
+    55   217x          self::checkHost($names, $host);
     56             }
     57
     58             /** @return list<array{int, string}> */
+    59    17x      public static function subjectAltNames(string $der): array
     60             {
+    61    17x          return self::names($der, self::certificate($der));
     62             }
     63
+    64   289x      private static function certificate(string $der): OpenSSLCertificate
     65             {
+    66   289x          $pem = self::pem($der);
+    67   289x          [$certificate] = Quietly::run(static fn(): false|OpenSSLCertificate => openssl_x509_read($pem));
+    68   289x          $exported = $certificate !== false && openssl_x509_export($certificate, $roundTrip) && $roundTrip === $pem;
+    69   289x          OpenSslErrors::drain();
     70
+    71   289x          if ($certificate === false || !$exported) {
+    72     5x              throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
     73                 }
     74
+    75   286x          return $certificate;
     76             }
     77
+    78   259x      private static function inspect(OpenSSLCertificate $certificate, string $der, bool $leaf): void
     79             {
+    80   259x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+    81   259x          $key = openssl_pkey_get_public($certificate);
+    82   259x          $details = $key === false ? false : openssl_pkey_get_details($key);
+    83   259x          $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
+    84   259x          OpenSslErrors::drain();
     85
+    86   259x          $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
+    87   259x          $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
+    88   259x          $from = \is_array($parsed) && \is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
+    89   259x          $to = \is_array($parsed) && \is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
+    90   259x          $type = \is_array($details) && \is_int($details['type'] ?? null) ? $details['type'] : null;
+    91   259x          $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;
     92
+    93   259x          if ($signature === null || $type === null || $bits === null) {
+    94     1x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
     95                 }
     96
+    97   258x          [$minimum, $algorithm] = self::MINIMUM_BITS[$type] ?? [0, ''];
     98
+    99   258x          if ($bits < $minimum) {
+   100     5x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
    101                 }
    102
+   103   255x          $weakness = $signature === 'RSASSA-PSS' ? self::weakPssHash($der) : (preg_match('/SHA1|MD[245]/i', $signature) === 1 ? $signature : null);
    104
+   105   255x          if (!$selfSigned && $weakness !== null) {
+   106    10x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which is too weak to rely on; this client refuses it, as it does over TCP. Ask the server operator to reissue it with SHA-256 or stronger', $name, $weakness));
    107                 }
    108
+   109   249x          if ($leaf) {
+   110   249x              self::checkDates($name, $from, $to);
    111                 }
    112             }
    113
+   114   249x      private static function checkDates(string $name, ?int $from, ?int $to): void
    115             {
+   116   249x          $now = time();
    117
+   118   249x          if ($from !== null && $now < $from) {
+   119     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate %s is not valid until %s UTC. Check that this system's clock is right, or ask the server operator for a certificate that is valid now", $name, gmdate('Y-m-d H:i:s', $from)));
    120                 }
    121
+   122   246x          if ($to !== null && $now > $to) {
+   123     3x              throw new HandshakeFailure(Alert::CertificateExpired, sprintf("the server certificate %s expired on %s UTC. Ask the server operator to renew it, or check that this system's clock is right", $name, gmdate('Y-m-d H:i:s', $to)));
    124                 }
    125             }
    126
+   127     8x      private static function weakPssHash(string $der): ?string
    128             {
+   129     8x          $fields = self::elements(self::whole($der, self::NOT_DER)[1], self::NOT_DER);
+   130     8x          $algorithm = self::elements($fields[1][1] ?? '', self::NOT_DER);
+   131     8x          $parameters = self::elements($algorithm[1][1] ?? '', self::NOT_DER);
+   132     8x          $hash = array_first(array_filter($parameters, static fn(array $parameter): bool => $parameter[0] === 0xA0))[1] ?? null;
+   133     8x          $oid = $hash === null ? "\x2b\x0e\x03\x02\x1a" : (self::elements(self::whole($hash, self::NOT_DER)[1], self::NOT_DER)[0][1] ?? '');
+   134     8x          $weak = self::WEAK_PSS_HASHES[$oid] ?? null;
    135
+   136     8x          return $weak === null ? null : 'RSASSA-PSS with ' . $weak;
    137             }
    138
    139             /**
    140              * @param list<string> $chainDer
    141              * @param array{files: list<string>, dirs: list<string>} $store
    142              */
+   143   237x      private static function checkChain(OpenSSLCertificate $leaf, array $chainDer, array $store): void
    144             {
+   145   237x          $untrusted = self::created(tempnam(sys_get_temp_dir(), 'psr-tls13-'), 'a temporary file in ' . sys_get_temp_dir());
+   146   237x          $directory = $untrusted . '.trust';
+   147   237x          $anchor = $directory . '/placeholder.pem';
+   148   237x          $config = $directory . '/placeholder.cnf';
    149
    150                 try {
+   151   237x              chmod($untrusted, 0o600);
+   152   237x              $chain = implode('', array_map(self::pem(...), $chainDer));
+   153   237x              self::written(Quietly::run(static fn(): false|int => file_put_contents($untrusted, $chain))[0], $untrusted);
+   154   237x              self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
+   155   237x              $placeholder = self::$placeholder ??= self::placeholder($config);
+   156   237x              self::written(Quietly::run(static fn(): false|int => openssl_x509_export($placeholder, $pem) ? file_put_contents($anchor, $pem) : false)[0], $anchor);
+   157   237x              [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
+   158   237x              $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...OpenSslErrors::drain()];
    159                 } finally {
+   160   237x              unlink($untrusted);
    161
+   162   237x              foreach ([$anchor, $config] as $path) {
+   163   237x                  if (is_file($path)) {
+   164   237x                      unlink($path);
    165                         }
    166                     }
    167
+   168   237x              if (is_dir($directory)) {
+   169   237x                  rmdir($directory);
    170                     }
    171                 }
    172
+   173   237x          if ($verified !== true) {
+   174    20x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
    175                 }
    176             }
    177
+   178     2x      private static function placeholder(string $config): OpenSSLCertificate
    179             {
+   180     2x          $options = self::configuration($config);
    181
+   182     2x          return self::issue(self::made(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]), 'a placeholder key'), $options);
    183             }
    184
    185             /** @return array{config: string, digest_alg: string, x509_extensions: string} */
+   186     4x      private static function configuration(string $config): array
    187             {
+   188     4x          self::written(Quietly::run(static fn(): false|int => file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[placeholder]', 'basicConstraints = critical, CA:FALSE', 'keyUsage = critical, digitalSignature', ''])))[0], $config);
    189
+   190     4x          return ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'placeholder'];
    191             }
    192
    193             /** @param array{config: string, digest_alg: string, x509_extensions: string} $options */
+   194     4x      private static function issue(OpenSSLAsymmetricKey $key, array $options): OpenSSLCertificate
    195             {
+   196     4x          $requestKey = $key;
+   197     4x          $request = self::made(openssl_csr_new(['commonName' => 'psr-components placeholder, trusted for nothing'], $requestKey, $options), 'a placeholder certificate request');
+   198     4x          $certificate = self::made(openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX)), 'a placeholder certificate');
+   199     4x          OpenSslErrors::drain();
    200
+   201     4x          return $certificate;
    202             }
    203
    204             /**
    205              * @template T of object
    206              *
    207              * @param T|bool $value
    208              *
    209              * @return T
    210              */
+   211     4x      private static function made(bool|object $value, string $what): object
    212             {
+   213     4x          return \is_object($value) ? $value : throw new HandshakeFailure(Alert::InternalError, sprintf('OpenSSL could not create %s for the certificate check', $what));
    214             }
    215
+   216   238x      private static function written(bool|int $result, string $path): bool|int
    217             {
+   218   238x          OpenSslErrors::drain();
    219
+   220   238x          return $result === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not write %s to check the server certificate chain. Make the temporary directory writable and give it free space', $path)) : $result;
    221             }
    222
+   223   237x      private static function created(false|string $path, string $what): string
    224             {
+   225   237x          return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    226             }
    227
    228             /** @param list<array{int, string}> $names */
+   229   217x      private static function checkHost(array $names, string $host): void
    230             {
+   231   217x          $address = inet_pton(trim($host, '[]'));
+   232   217x          $expected = strtolower($host);
    233
+   234   217x          foreach ($names as [$tag, $value]) {
+   235   215x              if ($address !== false ? $tag === 0x87 && $value === $address : $tag === 0x82 && self::dnsMatches(strtolower($value), $expected)) {
+   236   199x                  return;
    237                     }
    238                 }
    239
+   240    19x          $listed = array_map(static fn(array $name): string => $name[0] === 0x82 ? 'DNS:' . $name[1] : 'IP:' . self::address($name[1]), $names);
    241
+   242    19x          throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. Connect with a host name or IP address the certificate lists', $host, $listed === [] ? 'no subjectAltName entries' : implode(', ', $listed)));
    243             }
    244
+   245   183x      private static function dnsMatches(string $name, string $host): bool
    246             {
+   247   183x          $pattern = \strlen($name) > 1 && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    248
+   249   183x          if ($pattern === $host) {
+   250   171x              return true;
    251                 }
    252
+   253    13x          $dot = strpos($host, '.');
    254
+   255    13x          return str_starts_with($pattern, '*.') && substr_count($pattern, '.') >= 2 && $dot !== false && $dot > 0 && substr($pattern, 1) === substr($host, $dot);
    256             }
    257
    258             /** @return list<array{int, string}> */
+   259   285x      private static function names(string $der, OpenSSLCertificate $certificate): array
    260             {
+   261   285x          [, $tbs] = self::element(self::whole($der, self::NOT_DER)[1], 0, self::NOT_DER);
+   262   285x          $names = [];
    263
+   264   285x          foreach (self::elements($tbs, self::NOT_DER) as [$tag, $field]) {
+   265   284x              if ($tag !== 0xA3) {
+   266   284x                  continue;
    267                     }
    268
+   269   284x              foreach (self::elements(self::whole($field, self::NOT_DER)[1], self::NOT_DER) as [, $extension]) {
+   270   284x                  $parts = self::elements($extension, self::NOT_DER);
    271
+   272   284x                  if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
+   273   281x                      [, $generalNames] = self::whole($parts[\count($parts) - 1][1], self::NAMES_NOT_DER);
+   274   263x                      $names = [...$names, ...array_values(array_filter(self::elements($generalNames, self::NAMES_NOT_DER), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
    275                         }
    276                     }
    277                 }
    278
+   279   263x          $read = array_column($names, 0);
+   280   263x          $reported = self::reportedTypes($certificate);
    281
+   282   263x          if ($reported !== $read) {
+   283     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate's DNS and IP subjectAltName entries read as %s here but as %s by OpenSSL, so its names cannot be trusted. Ask the server operator to reissue the certificate", self::kinds($read), $reported === null ? 'something it cannot decode' : self::kinds($reported)));
    284                 }
    285
+   286   261x          return $names;
    287             }
    288
    289             /** @return list<int>|null */
+   290   263x      private static function reportedTypes(OpenSSLCertificate $certificate): ?array
    291             {
+   292   263x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   293   263x          OpenSslErrors::drain();
+   294   263x          $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;
    295
+   296   263x          if (!\is_string($listed)) {
+   297     2x              return null;
    298                 }
    299
+   300   262x          $types = [];
    301
+   302   262x          foreach (explode(', ', $listed) as $entry) {
+   303   262x              if (str_starts_with($entry, 'DNS:')) {
+   304   250x                  $types[] = 0x82;
+   305    35x              } elseif (str_starts_with($entry, 'IP Address:')) {
+   306    32x                  $types[] = 0x87;
    307                     }
    308                 }
    309
+   310   262x          return $types;
    311             }
    312
    313             /** @param list<int> $types */
+   314     3x      private static function kinds(array $types): string
    315             {
+   316     3x          return $types === [] ? 'nothing' : '(' . implode(', ', array_map(static fn(int $type): string => $type === 0x82 ? 'DNS' : 'IP', $types)) . ')';
    317             }
    318
+   319     4x      private static function address(string $bytes): string
    320             {
+   321     4x          $text = inet_ntop($bytes);
    322
+   323     4x          return $text === false ? bin2hex($bytes) : $text;
    324             }
    325
    326             /** @return list<array{int, string}> */
+   327   285x      private static function elements(string $der, string $malformed): array
    328             {
+   329   285x          $elements = [];
    330
+   331   285x          for ($offset = 0; $offset < \strlen($der); $offset = $next) {
+   332   285x              [$tag, $content, $next] = self::element($der, $offset, $malformed);
+   333   285x              $elements[] = [$tag, $content];
    334                 }
    335
+   336   284x          return $elements;
    337             }
    338
    339             /** @return array{int, string} */
+   340   285x      private static function whole(string $der, string $malformed): array
    341             {
+   342   285x          [$tag, $content, $end] = self::element($der, 0, $malformed);
    343
+   344   285x          return $end === \strlen($der) ? [$tag, $content] : throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    345             }
    346
    347             /** @return array{int, string, int} */
+   348   285x      private static function element(string $der, int $offset, string $malformed): array
    349             {
+   350   285x          $header = substr($der, $offset, 2);
    351
+   352   285x          if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
+   353     3x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    354                 }
    355
+   356   285x          $length = \ord($header[1]);
+   357   285x          $start = $offset + 2;
    358
+   359   285x          if ($length >= 0x80) {
+   360   285x              $size = $length & 0x7F;
+   361   285x              $bytes = substr($der, $start, $size);
    362
+   363   285x              if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
+   364    12x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    365                     }
    366
+   367   285x              $length = (int) hexdec(bin2hex($bytes));
+   368   285x              $start += $size;
    369
+   370   285x              if ($length < 0x80) {
+   371     2x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    372                     }
    373                 }
    374
+   375   285x          if ($length > \strlen($der) - $start) {
+   376     5x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    377                 }
    378
+   379   285x          return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    380             }
    381
+   382   289x      private static function pem(string $der): string
    383             {
+   384   289x          return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    385             }
    386         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
