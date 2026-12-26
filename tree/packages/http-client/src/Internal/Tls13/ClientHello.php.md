[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ClientHello.php`

# `packages/http-client/src/Internal/Tls13/ClientHello.php`

**100.0%** of lines covered: 24 of 24.

[View on GitHub](https://github.com/psr-components/psr-components/blob/5ff0aaf89540e8647b1a402976094ffea830cc80/packages/http-client/src/Internal/Tls13/ClientHello.php) at `5ff0aaf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#80 fix\(http-client\): fail the handshake, not the caller, on a cookie it cannot echo](https://github.com/psr-components/psr-components/pull/80) |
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
      7         use LogicException;
      8
      9         /**
     10          * @internal
     11          */
     12         final class ClientHello
     13         {
     14             public const int TLS13 = 0x0304;
     15
     16             private const int LEGACY_VERSION = 0x0303;
     17
+    18   682x      public static function namesServer(string $serverName): bool
     19             {
+    20   682x          return inet_pton(trim($serverName, '[]')) === false;
     21             }
     22
     23             /**
     24              * @param list<NamedGroup> $groups
     25              * @param list<array{NamedGroup, string}> $shares
     26              * @param list<SignatureScheme> $schemes
     27              * @param list<string> $alpn
     28              */
+    29   682x      public static function extensions(string $serverName, array $groups, array $shares, array $schemes, array $alpn, string $transportParameters, ?string $cookie): string
     30             {
+    31   682x          $extensions = '';
     32
+    33   682x          if (self::namesServer($serverName)) {
+    34   244x              $extensions .= Encoder::extension(ExtensionType::SERVER_NAME, Encoder::vector(2, "\0" . Encoder::vector(2, $serverName)));
     35                 }
     36
+    37   682x          $extensions .= Encoder::extension(ExtensionType::SUPPORTED_GROUPS, Encoder::vector(2, implode('', array_map(static fn(NamedGroup $group): string => pack('n', $group->value), $groups))))
+    38   682x              . Encoder::extension(ExtensionType::SIGNATURE_ALGORITHMS, Encoder::vector(2, implode('', array_map(static fn(SignatureScheme $scheme): string => pack('n', $scheme->value), $schemes))))
+    39   682x              . Encoder::extension(ExtensionType::SUPPORTED_VERSIONS, Encoder::vector(1, pack('n', self::TLS13)))
+    40   682x              . Encoder::extension(ExtensionType::KEY_SHARE, Encoder::vector(2, implode('', array_map(static fn(array $share): string => pack('n', $share[0]->value) . Encoder::vector(2, $share[1]), $shares))))
+    41   682x              . Encoder::extension(ExtensionType::ALPN, Encoder::vector(2, implode('', array_map(static fn(string $protocol): string => Encoder::vector(1, $protocol), $alpn))));
     42
+    43   681x          if ($cookie !== null) {
+    44    12x              $extensions .= Encoder::extension(ExtensionType::COOKIE, Encoder::vector(2, $cookie));
     45                 }
     46
+    47   681x          return $extensions . Encoder::extension(ExtensionType::TRANSPORT_PARAMETERS, $transportParameters);
     48             }
     49
     50             /**
     51              * @param list<CipherSuite> $suites
     52              * @param list<NamedGroup> $groups
     53              * @param list<array{NamedGroup, string}> $shares
     54              * @param list<SignatureScheme> $schemes
     55              * @param list<string> $alpn
     56              */
+    57   685x      public static function encode(string $random, string $serverName, array $suites, array $groups, array $shares, array $schemes, array $alpn, string $transportParameters, ?string $cookie): string
     58             {
+    59   685x          if (\strlen($random) !== 32) {
+    60     2x              throw new LogicException(\sprintf('A ClientHello random is 32 bytes, not %d.', \strlen($random)));
     61                 }
     62
+    63   683x          if ($alpn === []) {
+    64     1x              throw new LogicException('Offer at least one application protocol.');
     65                 }
     66
+    67   682x          $extensions = self::extensions($serverName, $groups, $shares, $schemes, $alpn, $transportParameters, $cookie);
+    68   681x          $body = pack('n', self::LEGACY_VERSION)
+    69   681x              . $random
+    70   681x              . Encoder::vector(1, '')
+    71   681x              . Encoder::vector(2, implode('', array_map(static fn(CipherSuite $suite): string => pack('n', $suite->value), $suites)))
+    72   681x              . Encoder::vector(1, "\0")
+    73   681x              . Encoder::vector(2, $extensions);
     74
+    75   681x          return Encoder::message(HandshakeType::ClientHello, $body);
     76             }
     77         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
