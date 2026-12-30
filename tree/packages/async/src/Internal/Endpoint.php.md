[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Endpoint.php`

# `packages/async/src/Internal/Endpoint.php`

**100.0%** of lines covered: 23 of 23.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Internal/Endpoint.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use PsrComponents\Async\Exceptions\InvalidOption;
      8
      9         /** @internal */
     10         final readonly class Endpoint
     11         {
     12             private const int PATH = 104;
     13
     14             private const string OCTET = '(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])';
     15
     16             private const string IPV4 = '(?:' . self::OCTET . '\.){3}' . self::OCTET;
     17
     18             public string $label;
     19
+    20  1364x      private function __construct(public Kind $kind, public string $address, public ?int $port)
     21             {
+    22  1364x          if ($kind === Kind::Unix) {
+    23   419x              $this->label = $address;
     24                 } else {
+    25   977x              $this->label = str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";
     26                 }
     27             }
     28
+    29   848x      public static function tcp(string $address, int $port, string $option, bool $any = false): self
     30             {
+    31   848x          return self::ip(Kind::Tcp, $address, $port, $option, $any);
     32             }
     33
+    34   565x      public static function udp(string $address, int $port, string $option, bool $any = false): self
     35             {
+    36   565x          return self::ip(Kind::Udp, $address, $port, $option, $any);
     37             }
     38
+    39   332x      public static function peer(string $to): self
     40             {
+    41   332x          $bracketed = str_starts_with($to, '[');
     42
+    43   332x          if (preg_match('/\A(?:\[([^\[\]]+)\]|([^\[\]:]+)):([0-9]{1,5})\z/', $to, $match) !== 1 || str_contains($match[1] . $match[2], ':') !== $bracketed || (int) $match[3] < 1 || (int) $match[3] > 65_535) {
+    44    14x              throw new InvalidOption('to', sprintf('takes an address and a port as receiveFrom() reports them (127.0.0.1:53 or [::1]:53), and for a link-local address with the zone added, which receiveFrom() never reports ([fe80::1%%en0]:53), not %s', var_export($to, true)));
     45                 }
     46
+    47   322x          return self::ip(Kind::Udp, $match[1] . $match[2], (int) $match[3], 'to', false);
     48             }
     49
+    50   427x      public static function unix(string $path): self
     51             {
+    52   427x          if ($path === '' || str_contains($path, "\0") || strlen($path) >= self::PATH) {
+    53     8x              throw new InvalidOption('path', sprintf('must be a path of 1 to %d bytes with no NUL byte, so that it means the same on every system, not %s', self::PATH - 1, var_export($path, true)));
     54                 }
     55
+    56   419x          return new self(Kind::Unix, $path, null);
     57             }
     58
+    59  1004x      private static function ip(Kind $kind, string $address, int $port, string $option, bool $any): self
     60             {
+    61  1004x          $cut = strpos($address, '%');
     62
+    63  1004x          if ($cut === false
+    64   986x              ? preg_match('/\A' . self::IPV4 . '\z/', $address) !== 1 && !self::ipv6($address)
+    65  1004x              : !self::ipv6(substr($address, 0, $cut)) || preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', substr($address, $cut + 1)) !== 1) {
+    66    33x              throw new InvalidOption($option, sprintf('takes an IP address, optionally with a zone on IPv6 (fe80::1%%en0), not %s; resolve a host name to its addresses with psr-components/dns first', var_export($address, true)));
     67                 }
     68
+    69   980x          $lowest = $any ? 0 : 1;
     70
+    71   980x          if ($port < $lowest || $port > 65_535) {
+    72    11x              throw new InvalidOption('port', sprintf('must be from %d to 65535, not %d', $lowest, $port));
     73                 }
     74
+    75   977x          return new self($kind, $address, $port);
     76             }
     77
+    78    97x      private static function ipv6(string $address): bool
     79             {
+    80    97x          return preg_match('/\A(?:[0-9A-Fa-f:]*:[0-9A-Fa-f:]*|[0-9A-Fa-f:]*:' . self::IPV4 . ')\z/', $address) === 1 && strlen((string) inet_pton($address)) === 16;
     81             }
     82
+    83  1269x      public function uri(): string
     84             {
+    85  1269x          return $this->kind === Kind::Unix ? 'unix://' . $this->address : strtolower($this->kind->name) . '://' . $this->label;
     86             }
     87         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
