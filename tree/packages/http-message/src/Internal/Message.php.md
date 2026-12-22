[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-message](../../README.md) / [src](../README.md) / [Internal](README.md) / `Message.php`

# `packages/http-message/src/Internal/Message.php`

**100.0%** of lines covered: 61 of 61.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-message/src/Internal/Message.php) at `ec97527`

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
+    20   113x      public function getProtocolVersion(): string
     21             {
+    22   113x          return $this->protocol;
     23             }
     24
     25             #[Override]
     26             #[NoDiscard]
+    27   478x      public function withProtocolVersion(string $version): static
     28             {
+    29   478x          $new = clone $this;
+    30   478x          $new->protocol = self::protocol($version);
     31
+    32   477x          return $new;
     33             }
     34
     35             /** @return array<string, list<string>> */
     36             #[Override]
+    37   903x      public function getHeaders(): array
     38             {
+    39   903x          return $this->headers;
     40             }
     41
     42             #[Override]
+    43   856x      public function hasHeader(string $name): bool
     44             {
+    45   856x          return isset($this->headerNames[strtolower($name)]);
     46             }
     47
     48             /** @return list<string> */
     49             #[Override]
+    50    20x      public function getHeader(string $name): array
     51             {
+    52    20x          $existing = $this->headerNames[strtolower($name)] ?? null;
     53
+    54    20x          return $existing === null ? [] : $this->headers[$existing];
     55             }
     56
     57             #[Override]
+    58   791x      public function getHeaderLine(string $name): string
     59             {
+    60   791x          $existing = $this->headerNames[strtolower($name)] ?? null;
     61
+    62   791x          return $existing === null ? '' : implode(', ', $this->headers[$existing]);
     63             }
     64
     65             #[Override]
     66             #[NoDiscard]
+    67   107x      public function withHeader(string $name, mixed $value): static
     68             {
+    69   107x          $list = Headers::values($name, $value);
+    70    79x          $lower = strtolower($name);
+    71    79x          $new = clone $this;
     72
+    73    79x          if (isset($new->headerNames[$lower])) {
+    74    11x              unset($new->headers[$new->headerNames[$lower]]);
     75                 }
     76
+    77    79x          $new->headerNames[$lower] = $name;
+    78    79x          $new->headers[$name] = $list;
     79
+    80    79x          return $new;
     81             }
     82
     83             #[Override]
     84             #[NoDiscard]
+    85   392x      public function withAddedHeader(string $name, mixed $value): static
     86             {
+    87   392x          $list = Headers::values($name, $value);
+    88   369x          $lower = strtolower($name);
+    89   369x          $existing = $this->headerNames[$lower] ?? null;
     90
+    91   369x          $headers = $this->headers;
     92
+    93   369x          if ($existing !== null) {
+    94    28x              $headers[$existing] = array_merge($headers[$existing], $list);
     95
+    96    28x              $new = clone $this;
+    97    28x              $new->headers = $headers;
     98
+    99    28x              return $new;
    100                 }
    101
+   102   368x          $names = $this->headerNames;
+   103   368x          $headers[$name] = $list;
+   104   368x          $names[$lower] = $name;
    105
+   106   368x          $new = clone $this;
+   107   368x          $new->headers = $headers;
+   108   368x          $new->headerNames = $names;
    109
+   110   368x          return $new;
    111             }
    112
    113             #[Override]
    114             #[NoDiscard]
+   115    36x      public function withoutHeader(string $name): static
    116             {
+   117    36x          $lower = strtolower($name);
+   118    36x          $existing = $this->headerNames[$lower] ?? null;
    119
+   120    36x          if ($existing === null) {
+   121    17x              return clone $this;
    122                 }
    123
+   124    35x          $headers = $this->headers;
+   125    35x          $names = $this->headerNames;
+   126    35x          unset($headers[$existing], $names[$lower]);
    127
+   128    35x          $new = clone $this;
+   129    35x          $new->headers = $headers;
+   130    35x          $new->headerNames = $names;
    131
+   132    35x          return $new;
    133             }
    134
    135             #[Override]
+   136   911x      public function getBody(): StreamInterface
    137             {
+   138   911x          return $this->body ??= new Stream('');
    139             }
    140
    141             #[Override]
    142             #[NoDiscard]
+   143   473x      public function withBody(StreamInterface $body): static
    144             {
+   145   473x          $new = clone $this;
+   146   473x          $new->body = $body;
    147
+   148   473x          return $new;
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
+   174   486x      private static function protocol(string $version): string
    175             {
+   176   486x          if ($version !== '1.1' && preg_match('/^\d(?:\.\d)?$/D', $version) !== 1) {
+   177     6x              throw new InvalidProtocolVersion($version);
    178                 }
    179
+   180   486x          return $version;
    181             }
    182
    183         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
