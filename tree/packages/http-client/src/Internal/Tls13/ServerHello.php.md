[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ServerHello.php`

# `packages/http-client/src/Internal/Tls13/ServerHello.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/3256b075d94a8ae6dbde304cbec6d291be940827/packages/http-client/src/Internal/Tls13/ServerHello.php) at `3256b07`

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
      7         /**
      8          * @internal
      9          */
     10         final readonly class ServerHello
     11         {
     12             private const string RETRY_RANDOM = "\xcf\x21\xad\x74\xe5\x9a\x61\x11\xbe\x1d\x8c\x02\x1e\x65\xb8\x91\xc2\xa2\x11\x16\x7a\xbb\x8c\x5e\x07\x9e\x09\xe2\xc8\xa8\x33\x9c";
     13
     14             /** @param ?array{NamedGroup, string} $share */
+    15   630x      private function __construct(
     16                 public string $random,
     17                 public CipherSuite $suite,
     18                 public bool $retry,
     19                 public ?NamedGroup $selectedGroup,
     20                 public ?array $share,
     21                 public ?string $cookie,
+    22   630x      ) {}
     23
     24             /** @param list<CipherSuite> $offered */
+    25   654x      public static function parse(string $body, array $offered): self
     26             {
+    27   654x          $reader = new Reader($body);
+    28   654x          $reader->u16();
+    29   654x          $random = $reader->bytes(32);
+    30   653x          $session = $reader->vector8();
+    31   653x          $code = $reader->u16();
+    32   653x          $compression = $reader->u8();
+    33   653x          $extensions = $reader->extensions();
+    34   651x          $reader->end();
     35
+    36   650x          self::version($extensions[ExtensionType::SUPPORTED_VERSIONS] ?? null);
     37
+    38   647x          if ($session !== '') {
+    39     1x              throw new HandshakeFailure(Alert::IllegalParameter, 'the server echoed a legacy session id, which the client never sends over QUIC');
     40                 }
     41
+    42   646x          $suite = CipherSuite::tryFrom($code);
     43
+    44   646x          if ($suite === null || !in_array($suite, $offered, true)) {
+    45     3x              throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server chose cipher suite 0x%04x, which the client did not offer', $code));
     46                 }
     47
+    48   643x          if ($compression !== 0) {
+    49     1x              throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server chose compression method %d; TLS 1.3 allows only 0', $compression));
     50                 }
     51
+    52   642x          $retry = $random === self::RETRY_RANDOM;
+    53   642x          $allowed = $retry ? [ExtensionType::SUPPORTED_VERSIONS, ExtensionType::KEY_SHARE, ExtensionType::COOKIE] : [ExtensionType::SUPPORTED_VERSIONS, ExtensionType::KEY_SHARE];
     54
+    55   642x          foreach (array_keys($extensions) as $type) {
+    56   642x              if (!in_array($type, $allowed, true)) {
+    57     3x                  throw ExtensionType::refuse($type, $retry ? 'a HelloRetryRequest' : 'a ServerHello');
     58                     }
     59                 }
     60
+    61   639x          $keyShare = $extensions[ExtensionType::KEY_SHARE] ?? null;
     62
+    63   639x          if (!$retry) {
+    64   622x              if ($keyShare === null) {
+    65     1x                  throw new HandshakeFailure(Alert::MissingExtension, 'the server sent a ServerHello without a key share, which the client needs because it offers no pre-shared key');
     66                     }
     67
+    68   621x              return new self($random, $suite, false, null, self::share($keyShare), null);
     69                 }
     70
+    71    22x          $group = $keyShare === null ? null : self::selectedGroup($keyShare);
+    72    20x          $cookie = array_key_exists(ExtensionType::COOKIE, $extensions) ? self::cookie($extensions[ExtensionType::COOKIE]) : null;
     73
+    74    19x          if (!$group instanceof NamedGroup && $cookie === null) {
+    75     1x              throw new HandshakeFailure(Alert::IllegalParameter, 'the server sent a HelloRetryRequest that asks for neither a key share nor a cookie');
     76                 }
     77
+    78    18x          return new self($random, $suite, true, $group, null, $cookie);
     79             }
     80
+    81   650x      private static function version(?string $data): void
     82             {
+    83   650x          if ($data === null) {
+    84     1x              throw new HandshakeFailure(Alert::ProtocolVersion, 'the server did not negotiate TLS 1.3, which QUIC requires');
     85                 }
     86
+    87   649x          $reader = new Reader($data);
+    88   649x          $version = $reader->u16();
+    89   649x          $reader->end();
     90
+    91   648x          if ($version !== ClientHello::TLS13) {
+    92     1x              throw new HandshakeFailure(Alert::ProtocolVersion, sprintf('the server chose TLS version 0x%04x, but QUIC requires TLS 1.3', $version));
     93                 }
     94             }
     95
     96             /** @return array{NamedGroup, string} */
+    97   621x      private static function share(string $data): array
     98             {
+    99   621x          $reader = new Reader($data);
+   100   621x          $group = self::group($reader->u16());
+   101   619x          $key = $reader->vector16();
+   102   619x          $reader->end();
    103
+   104   618x          if ($key === '') {
+   105     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent an empty key share');
    106                 }
    107
+   108   617x          return [$group, $key];
    109             }
    110
+   111    12x      private static function selectedGroup(string $data): NamedGroup
    112             {
+   113    12x          $reader = new Reader($data);
+   114    12x          $group = self::group($reader->u16());
+   115    10x          $reader->end();
    116
+   117    10x          return $group;
    118             }
    119
+   120    12x      private static function cookie(string $data): string
    121             {
+   122    12x          $reader = new Reader($data);
+   123    12x          $cookie = $reader->vector16();
+   124    12x          $reader->end();
    125
+   126    12x          if ($cookie === '') {
+   127     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent an empty cookie');
    128                 }
    129
+   130    11x          return $cookie;
    131             }
    132
+   133   629x      private static function group(int $code): NamedGroup
    134             {
+   135   629x          return NamedGroup::tryFrom($code) ?? throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server chose group 0x%04x, which the client does not support', $code));
    136             }
    137         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
