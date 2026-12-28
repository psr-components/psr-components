[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-message](../../README.md) / [src](../README.md) / [Internal](README.md) / `Message.php`

# `packages/http-message/src/Internal/Message.php`

**100.0%** of lines covered: 61 of 61.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-message/src/Internal/Message.php) at `4bbf6c8`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Message\Internal;
      6
      7         use Error;
      8         use NoDiscard;
      9         use Override;
     10         use Psr\Http\Message\StreamInterface;
     11         use PsrComponents\Http\Message\Exceptions\InvalidProtocolVersion;
     12         use PsrComponents\Http\Message\Stream;
     13
     14         /**
     15          * @internal
     16          */
     17         trait Message
     18         {
     19             #[Override]
+    20   135x      public function getProtocolVersion(): string
     21             {
+    22   135x          return $this->protocol;
     23             }
     24
     25             #[Override]
     26             #[NoDiscard]
+    27   549x      public function withProtocolVersion(string $version): static
     28             {
+    29   549x          $new = clone $this;
+    30   549x          $new->protocol = self::protocol($version);
     31
+    32   548x          return $new;
     33             }
     34
     35             /** @return array<string, list<string>> */
     36             #[Override]
+    37  1020x      public function getHeaders(): array
     38             {
+    39  1020x          return $this->headers;
     40             }
     41
     42             #[Override]
+    43   973x      public function hasHeader(string $name): bool
     44             {
+    45   973x          return isset($this->headerNames[strtolower($name)]);
     46             }
     47
     48             /** @return list<string> */
     49             #[Override]
+    50    35x      public function getHeader(string $name): array
     51             {
+    52    35x          $existing = $this->headerNames[strtolower($name)] ?? null;
     53
+    54    35x          return $existing === null ? [] : $this->headers[$existing];
     55             }
     56
     57             #[Override]
+    58   890x      public function getHeaderLine(string $name): string
     59             {
+    60   890x          $existing = $this->headerNames[strtolower($name)] ?? null;
     61
+    62   890x          return $existing === null ? '' : implode(', ', $this->headers[$existing]);
     63             }
     64
     65             #[Override]
     66             #[NoDiscard]
+    67   116x      public function withHeader(string $name, mixed $value): static
     68             {
+    69   116x          $list = Headers::values($name, $value);
+    70    88x          $lower = strtolower($name);
+    71    88x          $new = clone $this;
     72
+    73    88x          if (isset($new->headerNames[$lower])) {
+    74    17x              unset($new->headers[$new->headerNames[$lower]]);
     75                 }
     76
+    77    88x          $new->headerNames[$lower] = $name;
+    78    88x          $new->headers[$name] = $list;
     79
+    80    88x          return $new;
     81             }
     82
     83             #[Override]
     84             #[NoDiscard]
+    85   444x      public function withAddedHeader(string $name, mixed $value): static
     86             {
+    87   444x          $list = Headers::values($name, $value);
+    88   421x          $lower = strtolower($name);
+    89   421x          $existing = $this->headerNames[$lower] ?? null;
     90
+    91   421x          $headers = $this->headers;
     92
+    93   421x          if ($existing !== null) {
+    94    28x              $headers[$existing] = array_merge($headers[$existing], $list);
     95
+    96    28x              $new = clone $this;
+    97    28x              $new->headers = $headers;
     98
+    99    28x              return $new;
    100                 }
    101
+   102   420x          $names = $this->headerNames;
+   103   420x          $headers[$name] = $list;
+   104   420x          $names[$lower] = $name;
    105
+   106   420x          $new = clone $this;
+   107   420x          $new->headers = $headers;
+   108   420x          $new->headerNames = $names;
    109
+   110   420x          return $new;
    111             }
    112
    113             #[Override]
    114             #[NoDiscard]
+   115    42x      public function withoutHeader(string $name): static
    116             {
+   117    42x          $lower = strtolower($name);
+   118    42x          $existing = $this->headerNames[$lower] ?? null;
    119
+   120    42x          if ($existing === null) {
+   121    23x              return clone $this;
    122                 }
    123
+   124    41x          $headers = $this->headers;
+   125    41x          $names = $this->headerNames;
+   126    41x          unset($headers[$existing], $names[$lower]);
    127
+   128    41x          $new = clone $this;
+   129    41x          $new->headers = $headers;
+   130    41x          $new->headerNames = $names;
    131
+   132    41x          return $new;
    133             }
    134
    135             #[Override]
+   136  1028x      public function getBody(): StreamInterface
    137             {
+   138  1028x          return $this->body ??= new Stream('');
    139             }
    140
    141             #[Override]
    142             #[NoDiscard]
+   143   544x      public function withBody(StreamInterface $body): static
    144             {
+   145   544x          $new = clone $this;
+   146   544x          $new->body = $body;
    147
+   148   544x          return $new;
    149             }
    150
    151             /**
    152              * @param array<array-key, mixed> $data
    153              */
+   154     4x      private function restoreMessage(array $data): void
    155             {
+   156     4x          $headers = $data['headers'] ?? null;
+   157     4x          $body = $data['body'] ?? null;
+   158     4x          $protocol = $data['protocol'] ?? null;
    159
+   160     4x          if (!is_array($headers) || !is_string($protocol) || ($body !== null && !$body instanceof StreamInterface)) {
+   161     1x              throw self::invalidSerialization();
    162                 }
    163
+   164     3x          [$this->headers, $this->headerNames] = Headers::parse($headers);
+   165     3x          $this->body = $body;
+   166     3x          $this->protocol = self::protocol($protocol);
    167             }
    168
+   169     4x      private static function invalidSerialization(): Error
    170             {
+   171     4x          return new Error(sprintf('Invalid serialization data for %s object', self::class));
    172             }
    173
+   174   557x      private static function protocol(string $version): string
    175             {
+   176   557x          if ($version !== '1.1' && preg_match('/^\d(?:\.\d)?$/D', $version) !== 1) {
+   177     6x              throw new InvalidProtocolVersion($version);
    178                 }
    179
+   180   557x          return $version;
    181             }
    182
    183         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
