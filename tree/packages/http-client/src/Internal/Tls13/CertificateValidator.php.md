[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `CertificateValidator.php`

# `packages/http-client/src/Internal/Tls13/CertificateValidator.php`

**100.0%** of lines covered: 152 of 152.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/packages/http-client/src/Internal/Tls13/CertificateValidator.php) at `bc864b6`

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
+    36   731x      public function __construct(private readonly Tls $tls) {}
     37
     38             /** @param list<string> $chainDer */
+    39   638x      public function validate(array $chainDer, string $host): void
     40             {
+    41   638x          if (!$this->tls->verify) {
+    42    32x              return;
     43                 }
     44
+    45   606x          $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
+    46   600x          $certificates = array_map(self::certificate(...), $chainDer);
+    47   595x          $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');
+    48   591x          $names = self::names($chainDer[0], $leaf);
     49
+    50   581x          foreach ($certificates as $index => $certificate) {
+    51   581x              self::inspect($certificate, $chainDer[$index], $index === 0);
     52                 }
     53
+    54   559x          self::checkChain($leaf, $chainDer, $store);
+    55   531x          self::checkHost($names, $host);
     56             }
     57
     58             /** @return list<array{int, string}> */
+    59    17x      public static function subjectAltNames(string $der): array
     60             {
+    61    17x          return self::names($der, self::certificate($der));
     62             }
     63
+    64   611x      private static function certificate(string $der): OpenSSLCertificate
     65             {
+    66   611x          $pem = self::pem($der);
+    67   611x          [$certificate] = Quietly::run(static fn(): false|OpenSSLCertificate => openssl_x509_read($pem));
+    68   611x          $exported = $certificate !== false && openssl_x509_export($certificate, $roundTrip) && $roundTrip === $pem;
+    69   611x          OpenSslErrors::drain();
     70
+    71   611x          if ($certificate === false || !$exported) {
+    72     5x              throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
     73                 }
     74
+    75   608x          return $certificate;
     76             }
     77
+    78   581x      private static function inspect(OpenSSLCertificate $certificate, string $der, bool $leaf): void
     79             {
+    80   581x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+    81   581x          $key = openssl_pkey_get_public($certificate);
+    82   581x          $details = $key === false ? false : openssl_pkey_get_details($key);
+    83   581x          $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
+    84   581x          OpenSslErrors::drain();
     85
+    86   581x          $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
+    87   581x          $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
+    88   581x          $from = \is_array($parsed) && \is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
+    89   581x          $to = \is_array($parsed) && \is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
+    90   581x          $type = \is_array($details) && \is_int($details['type'] ?? null) ? $details['type'] : null;
+    91   581x          $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;
     92
+    93   581x          if ($signature === null || $type === null || $bits === null) {
+    94     1x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
     95                 }
     96
+    97   580x          [$minimum, $algorithm] = self::MINIMUM_BITS[$type] ?? [0, ''];
     98
+    99   580x          if ($bits < $minimum) {
+   100     5x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
    101                 }
    102
+   103   577x          $weakness = $signature === 'RSASSA-PSS' ? self::weakPssHash($der) : (preg_match('/SHA1|MD[245]/i', $signature) === 1 ? $signature : null);
    104
+   105   577x          if (!$selfSigned && $weakness !== null) {
+   106    10x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which is too weak to rely on; this client refuses it, as it does over TCP. Ask the server operator to reissue it with SHA-256 or stronger', $name, $weakness));
    107                 }
    108
+   109   571x          if ($leaf) {
+   110   571x              self::checkDates($name, $from, $to);
    111                 }
    112             }
    113
+   114   571x      private static function checkDates(string $name, ?int $from, ?int $to): void
    115             {
+   116   571x          $now = time();
    117
+   118   571x          if ($from !== null && $now < $from) {
+   119     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate %s is not valid until %s UTC. Check that this system's clock is right, or ask the server operator for a certificate that is valid now", $name, gmdate('Y-m-d H:i:s', $from)));
    120                 }
    121
+   122   568x          if ($to !== null && $now > $to) {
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
+   143   559x      private static function checkChain(OpenSSLCertificate $leaf, array $chainDer, array $store): void
    144             {
+   145   559x          $untrusted = self::created(tempnam(sys_get_temp_dir(), 'psr-tls13-'), 'a temporary file in ' . sys_get_temp_dir());
+   146   559x          $directory = $untrusted . '.trust';
+   147   559x          $anchor = $directory . '/placeholder.pem';
+   148   559x          $config = $directory . '/placeholder.cnf';
    149
    150                 try {
+   151   559x              chmod($untrusted, 0o600);
+   152   559x              $chain = implode('', array_map(self::pem(...), $chainDer));
+   153   559x              self::written(Quietly::run(static fn(): false|int => file_put_contents($untrusted, $chain))[0], $untrusted);
+   154   559x              self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
+   155   559x              $placeholder = self::$placeholder ??= self::placeholder($config);
+   156   559x              self::written(Quietly::run(static fn(): false|int => openssl_x509_export($placeholder, $pem) ? file_put_contents($anchor, $pem) : false)[0], $anchor);
+   157   559x              [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
+   158   559x              $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...OpenSslErrors::drain()];
    159                 } finally {
+   160   559x              unlink($untrusted);
    161
+   162   559x              foreach ([$anchor, $config] as $path) {
+   163   559x                  if (is_file($path)) {
+   164   559x                      unlink($path);
    165                         }
    166                     }
    167
+   168   559x              if (is_dir($directory)) {
+   169   559x                  rmdir($directory);
    170                     }
    171                 }
    172
+   173   559x          if ($verified !== true) {
+   174    28x              throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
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
+   216   560x      private static function written(bool|int $result, string $path): bool|int
    217             {
+   218   560x          OpenSslErrors::drain();
    219
+   220   560x          return $result === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not write %s to check the server certificate chain. Make the temporary directory writable and give it free space', $path)) : $result;
    221             }
    222
+   223   559x      private static function created(false|string $path, string $what): string
    224             {
+   225   559x          return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    226             }
    227
    228             /** @param list<array{int, string}> $names */
+   229   531x      private static function checkHost(array $names, string $host): void
    230             {
+   231   531x          $address = inet_pton(trim($host, '[]'));
+   232   531x          $expected = strtolower($host);
    233
+   234   531x          foreach ($names as [$tag, $value]) {
+   235   529x              if ($address !== false ? $tag === 0x87 && $value === $address : $tag === 0x82 && self::dnsMatches(strtolower($value), $expected)) {
+   236   513x                  return;
    237                     }
    238                 }
    239
+   240    19x          $listed = array_map(static fn(array $name): string => $name[0] === 0x82 ? 'DNS:' . $name[1] : 'IP:' . self::address($name[1]), $names);
    241
+   242    19x          throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. Connect with a host name or IP address the certificate lists', $host, $listed === [] ? 'no subjectAltName entries' : implode(', ', $listed)));
    243             }
    244
+   245   206x      private static function dnsMatches(string $name, string $host): bool
    246             {
+   247   206x          $pattern = \strlen($name) > 1 && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
    248
+   249   206x          if ($pattern === $host) {
+   250   194x              return true;
    251                 }
    252
+   253    13x          $dot = strpos($host, '.');
    254
+   255    13x          return str_starts_with($pattern, '*.') && substr_count($pattern, '.') >= 2 && $dot !== false && $dot > 0 && substr($pattern, 1) === substr($host, $dot);
    256             }
    257
    258             /** @return list<array{int, string}> */
+   259   607x      private static function names(string $der, OpenSSLCertificate $certificate): array
    260             {
+   261   607x          [, $tbs] = self::element(self::whole($der, self::NOT_DER)[1], 0, self::NOT_DER);
+   262   607x          $names = [];
    263
+   264   607x          foreach (self::elements($tbs, self::NOT_DER) as [$tag, $field]) {
+   265   606x              if ($tag !== 0xA3) {
+   266   606x                  continue;
    267                     }
    268
+   269   606x              foreach (self::elements(self::whole($field, self::NOT_DER)[1], self::NOT_DER) as [, $extension]) {
+   270   606x                  $parts = self::elements($extension, self::NOT_DER);
    271
+   272   606x                  if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
+   273   603x                      [, $generalNames] = self::whole($parts[\count($parts) - 1][1], self::NAMES_NOT_DER);
+   274   585x                      $names = [...$names, ...array_values(array_filter(self::elements($generalNames, self::NAMES_NOT_DER), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
    275                         }
    276                     }
    277                 }
    278
+   279   585x          $read = array_column($names, 0);
+   280   585x          $reported = self::reportedTypes($certificate);
    281
+   282   585x          if ($reported !== $read) {
+   283     3x              throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate's DNS and IP subjectAltName entries read as %s here but as %s by OpenSSL, so its names cannot be trusted. Ask the server operator to reissue the certificate", self::kinds($read), $reported === null ? 'something it cannot decode' : self::kinds($reported)));
    284                 }
    285
+   286   583x          return $names;
    287             }
    288
    289             /** @return list<int>|null */
+   290   585x      private static function reportedTypes(OpenSSLCertificate $certificate): ?array
    291             {
+   292   585x          [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
+   293   585x          OpenSslErrors::drain();
+   294   585x          $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;
    295
+   296   585x          if (!\is_string($listed)) {
+   297     2x              return null;
    298                 }
    299
+   300   584x          $types = [];
    301
+   302   584x          foreach (explode(', ', $listed) as $entry) {
+   303   584x              if (str_starts_with($entry, 'DNS:')) {
+   304   572x                  $types[] = 0x82;
+   305   328x              } elseif (str_starts_with($entry, 'IP Address:')) {
+   306   325x                  $types[] = 0x87;
    307                     }
    308                 }
    309
+   310   584x          return $types;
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
+   327   607x      private static function elements(string $der, string $malformed): array
    328             {
+   329   607x          $elements = [];
    330
+   331   607x          for ($offset = 0; $offset < \strlen($der); $offset = $next) {
+   332   607x              [$tag, $content, $next] = self::element($der, $offset, $malformed);
+   333   607x              $elements[] = [$tag, $content];
    334                 }
    335
+   336   606x          return $elements;
    337             }
    338
    339             /** @return array{int, string} */
+   340   607x      private static function whole(string $der, string $malformed): array
    341             {
+   342   607x          [$tag, $content, $end] = self::element($der, 0, $malformed);
    343
+   344   607x          return $end === \strlen($der) ? [$tag, $content] : throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    345             }
    346
    347             /** @return array{int, string, int} */
+   348   607x      private static function element(string $der, int $offset, string $malformed): array
    349             {
+   350   607x          $header = substr($der, $offset, 2);
    351
+   352   607x          if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
+   353     3x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    354                 }
    355
+   356   607x          $length = \ord($header[1]);
+   357   607x          $start = $offset + 2;
    358
+   359   607x          if ($length >= 0x80) {
+   360   607x              $size = $length & 0x7F;
+   361   607x              $bytes = substr($der, $start, $size);
    362
+   363   607x              if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
+   364    12x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    365                     }
    366
+   367   607x              $length = (int) hexdec(bin2hex($bytes));
+   368   607x              $start += $size;
    369
+   370   607x              if ($length < 0x80) {
+   371     2x                  throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    372                     }
    373                 }
    374
+   375   607x          if ($length > \strlen($der) - $start) {
+   376     5x              throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    377                 }
    378
+   379   607x          return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    380             }
    381
+   382   611x      private static function pem(string $der): string
    383             {
+   384   611x          return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    385             }
    386         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
