[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `KeyShare.php`

# `packages/http-client/src/Internal/Tls13/KeyShare.php`

**100.0%** of lines covered: 35 of 35.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Tls13/KeyShare.php) at `393411d`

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
      7         use LogicException;
      8         use OpenSSLAsymmetricKey;
      9
     10         /**
     11          * @internal
     12          */
     13         final readonly class KeyShare
     14         {
+    15   695x      private function __construct(
     16                 public NamedGroup $group,
     17                 public string $public,
     18                 private OpenSSLAsymmetricKey $key,
+    19   695x      ) {}
     20
+    21   692x      public static function generate(NamedGroup $group): self
     22             {
+    23   692x          $key = self::expect(openssl_pkey_new(match ($group) {
+    24   692x              NamedGroup::X25519 => ['private_key_type' => OPENSSL_KEYTYPE_X25519],
+    25   692x              NamedGroup::Secp256r1 => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
+    26   692x          }), 'OpenSSL cannot generate a ' . $group->name . ' key.');
+    27   692x          OpenSslErrors::drain();
     28
+    29   692x          return self::wrap($group, $key);
     30             }
     31
+    32     8x      public static function fromPrivate(NamedGroup $group, string $private): self
     33             {
+    34     8x          if (NamedGroup::X25519 !== $group || 32 !== \strlen($private)) {
+    35     2x              throw new LogicException('fromPrivate() takes 32 raw bytes for X25519 only.');
     36                 }
     37
+    38     6x          $key = self::expect(openssl_pkey_new(['x25519' => ['priv_key' => $private]]), 'OpenSSL cannot import the X25519 private key.');
     39
+    40     6x          return self::wrap($group, $key);
     41             }
     42
+    43   636x      public function agree(string $peerPublic): string
     44             {
+    45   636x          $peer = $this->importPeer($peerPublic);
+    46   627x          $secret = openssl_pkey_derive($peer, $this->key);
+    47   627x          OpenSslErrors::drain();
     48
+    49   627x          if (false === $secret || (NamedGroup::X25519 === $this->group && hash_equals(str_repeat("\0", 32), $secret))) {
+    50     4x              throw new HandshakeFailure(Alert::IllegalParameter, false === $secret ? 'OpenSSL could not derive a shared secret from the peer key share; it is a low-order or otherwise unusable point.' : 'The peer key share is a low-order point: the shared secret is all zeros.');
     51                 }
     52
+    53   623x          return $secret;
     54             }
     55
+    56   695x      private static function wrap(NamedGroup $group, OpenSSLAsymmetricKey $key): self
     57             {
+    58   695x          $details = self::expect(openssl_pkey_get_details($key), 'OpenSSL cannot describe the generated key.');
     59
+    60   695x          if (NamedGroup::X25519 === $group) {
     61                     /** @var array{x25519: array{pub_key: string}} $details */
+    62   685x              return new self($group, $details['x25519']['pub_key'], $key);
     63                 }
     64
     65                 /** @var array{ec: array{x: string, y: string}} $details */
+    66    17x          $public = "\x04"
+    67    17x              . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)
+    68    17x              . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
     69
+    70    17x          return new self($group, $public, $key);
     71             }
     72
+    73   636x      private function importPeer(string $peerPublic): OpenSSLAsymmetricKey
     74             {
+    75   636x          $options = match ($this->group) {
+    76   636x              NamedGroup::X25519 => 32 === \strlen($peerPublic) ? ['x25519' => ['pub_key' => $peerPublic]] : null,
+    77    12x              NamedGroup::Secp256r1 => 65 === \strlen($peerPublic) && "\x04" === $peerPublic[0]
+    78     8x                  ? ['ec' => ['curve_name' => 'prime256v1', 'x' => substr($peerPublic, 1, 32), 'y' => substr($peerPublic, 33, 32)]]
+    79    12x                  : null,
     80                 };
     81
+    82   636x          $peer = null === $options ? false : @openssl_pkey_new($options);
+    83   636x          OpenSslErrors::drain();
     84
+    85   636x          if (false === $peer) {
+    86     9x              throw new HandshakeFailure(Alert::IllegalParameter, 'The peer key share is not a valid ' . $this->group->name . ' public value.');
     87                 }
     88
+    89   627x          return $peer;
     90             }
     91
     92             /**
     93              * @template T of object|array<array-key, mixed>
     94              *
     95              * @param T|false $value
     96              *
     97              * @return T
     98              */
+    99   695x      private static function expect(object|array|false $value, string $message): object|array
    100             {
+   101   695x          return false === $value ? throw new LogicException($message) : $value;
    102             }
    103         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
