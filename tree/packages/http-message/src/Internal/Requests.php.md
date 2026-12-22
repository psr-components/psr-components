[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-message](../../README.md) / [src](../README.md) / [Internal](README.md) / `Requests.php`

# `packages/http-message/src/Internal/Requests.php`

**100.0%** of lines covered: 53 of 53.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-message/src/Internal/Requests.php) at `ec97527`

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
      7         use NoDiscard;
      8         use Override;
      9         use Psr\Http\Message\UriInterface;
     10         use PsrComponents\Http\Message\Exceptions\InvalidMethod;
     11         use PsrComponents\Http\Message\Exceptions\InvalidRequestTarget;
     12         use PsrComponents\Http\Message\Uri;
     13
     14         /**
     15          * @internal
     16          */
     17         trait Requests
     18         {
     19             private const array METHODS = ['GET' => true, 'POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true, 'HEAD' => true, 'OPTIONS' => true];
     20
     21             #[Override]
+    22   887x      public function getRequestTarget(): string
     23             {
+    24   887x          if ($this->target !== null) {
+    25     7x              return $this->target;
     26                 }
     27
+    28   884x          $path = $this->uri->getPath();
+    29   884x          $query = $this->uri->getQuery();
     30
+    31   884x          return ($path === '' ? '/' : $path) . ($query === '' ? '' : '?' . $query);
     32             }
     33
     34             #[Override]
     35             #[NoDiscard]
+    36    11x      public function withRequestTarget(string $requestTarget): static
     37             {
+    38    11x          $new = clone $this;
+    39    11x          $new->target = self::requestTarget($requestTarget);
     40
+    41     6x          return $new;
     42             }
     43
     44             #[Override]
+    45   960x      public function getMethod(): string
     46             {
+    47   960x          return $this->method;
     48             }
     49
     50             #[Override]
     51             #[NoDiscard]
+    52    15x      public function withMethod(string $method): static
     53             {
+    54    15x          $new = clone $this;
+    55    15x          $new->method = self::method($method);
     56
+    57    12x          return $new;
     58             }
     59
     60             #[Override]
+    61   977x      public function getUri(): UriInterface
     62             {
+    63   977x          return $this->uri;
     64             }
     65
     66             #[Override]
     67             #[NoDiscard]
+    68    71x      public function withUri(UriInterface $uri, bool $preserveHost = false): static
     69             {
+    70    71x          $host = self::hostLine($uri);
     71
+    72    71x          if ($host === '' || ($preserveHost && $this->getHeaderLine('Host') !== '')) {
+    73    43x              $new = clone $this;
+    74    43x              $new->uri = $uri;
     75
+    76    43x              return $new;
     77                 }
     78
+    79    34x          [$headers, $names] = Headers::withHost($this->headers, $this->headerNames, $host);
     80
+    81    34x          $new = clone $this;
+    82    34x          $new->uri = $uri;
+    83    34x          $new->headers = $headers;
+    84    34x          $new->headerNames = $names;
     85
+    86    34x          return $new;
     87             }
     88
     89             /**
     90              * @param array<array-key, mixed> $headers
     91              */
+    92  1108x      private function seedHeaders(array $headers): void
     93             {
+    94  1108x          $host = self::hostLine($this->uri);
     95
+    96  1108x          if ($headers !== []) {
+    97   349x              [$this->headers, $this->headerNames] = Headers::parse($headers, $host);
     98
+    99   339x              return;
    100                 }
    101
+   102   768x          if ($host === '') {
+   103   170x              $this->headers = [];
+   104   170x              $this->headerNames = [];
    105
+   106   170x              return;
    107                 }
    108
+   109   605x          $this->headers = ['Host' => [$this->uri instanceof Uri ? $host : Headers::host($host)]];
+   110   605x          $this->headerNames = ['host' => 'Host'];
    111             }
    112
    113             /**
    114              * @param array<array-key, mixed> $data
    115              */
+   116     3x      private function restoreRequest(array $data): void
    117             {
+   118     3x          $method = $data['method'] ?? null;
+   119     3x          $uri = $data['uri'] ?? null;
+   120     3x          $target = $data['target'] ?? null;
    121
+   122     3x          if (!is_string($method) || !$uri instanceof UriInterface || ($target !== null && !is_string($target))) {
+   123     2x              throw self::invalidSerialization();
    124                 }
    125
+   126     3x          $this->method = self::method($method);
+   127     3x          $this->uri = $uri;
+   128     3x          $this->target = $target === null ? null : self::requestTarget($target);
+   129     3x          $this->restoreMessage($data);
    130             }
    131
+   132    11x      private static function requestTarget(string $target): string
    133             {
+   134    11x          if (preg_match('/^[\x21-\x7E]+$/D', $target) !== 1) {
+   135     6x              throw new InvalidRequestTarget($target);
    136                 }
    137
+   138     6x          return $target;
    139             }
    140
+   141  1110x      private static function method(string $method): string
    142             {
+   143  1110x          if (!isset(self::METHODS[$method]) && !Headers::isToken($method)) {
+   144     7x              throw new InvalidMethod($method);
    145                 }
    146
+   147  1109x          return $method;
    148             }
    149
+   150  1109x      private static function uri(UriInterface|string $uri): UriInterface
    151             {
+   152  1109x          return is_string($uri) ? new Uri($uri) : $uri;
    153             }
    154
+   155  1108x      private static function hostLine(UriInterface $uri): string
    156             {
+   157  1108x          $host = $uri->getHost();
+   158  1108x          $port = $uri->getPort();
    159
+   160  1108x          return $host === '' || $port === null ? $host : $host . ':' . $port;
    161             }
    162         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
