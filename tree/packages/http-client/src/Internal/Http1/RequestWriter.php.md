[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http1](README.md) / `RequestWriter.php`

# `packages/http-client/src/Internal/Http1/RequestWriter.php`

**100.0%** of lines covered: 55 of 55.

[View on GitHub](https://github.com/psr-components/psr-components/blob/a76a3c9ba03ce54dff632f941d398fa7aca397dd/packages/http-client/src/Internal/Http1/RequestWriter.php) at `a76a3c9`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http1;
      6
      7         use Psr\Http\Message\RequestInterface;
      8         use Psr\Http\Message\StreamInterface;
      9         use PsrComponents\Http\Client\Internal\Safety;
     10
     11         /**
     12          * @internal
     13          */
     14         final class RequestWriter
     15         {
     16             private const array BODILESS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'DELETE'];
     17
+    18   260x      public static function head(RequestInterface $request, bool $decompress, ?string $target = null): string
     19             {
+    20   260x          $head = sprintf("%s %s HTTP/1.1\r\nHost: %s\r\n", $request->getMethod(), $target ?? self::target($request), self::host($request));
     21
+    22   260x          foreach ($request->getHeaders() as $name => $values) {
+    23   258x              if (strcasecmp((string) $name, 'Host') === 0) {
+    24   254x                  continue;
     25                     }
     26
+    27    88x              foreach ($values as $value) {
+    28    88x                  $head .= $name . ': ' . $value . "\r\n";
     29                     }
     30                 }
     31
+    32   260x          if (!$request->hasHeader('User-Agent')) {
+    33   227x              $head .= "User-Agent: psr-components/http-client\r\n";
     34                 }
     35
+    36   260x          if ($decompress && !$request->hasHeader('Accept-Encoding')) {
+    37   223x              $head .= "Accept-Encoding: gzip, deflate\r\n";
     38                 }
     39
+    40   260x          $userInfo = $request->getUri()->getUserInfo();
     41
+    42   260x          if ($userInfo !== '' && !$request->hasHeader('Authorization')) {
+    43     2x              $head .= 'Authorization: Basic ' . base64_encode(rawurldecode($userInfo)) . "\r\n";
     44                 }
     45
+    46   260x          if (!$request->hasHeader('Content-Length') && !$request->hasHeader('Transfer-Encoding')) {
+    47   222x              $framing = self::framing($request);
     48
+    49   222x              $head .= match ($framing->kind) {
+    50   222x                  FramingKind::Length => 'Content-Length: ' . $framing->length . "\r\n",
+    51   187x                  FramingKind::Chunked => "Transfer-Encoding: chunked\r\n",
+    52   222x                  default => '',
     53                     };
     54                 }
     55
+    56   260x          return $head . "\r\n";
     57             }
     58
+    59   626x      public static function framing(RequestInterface $request): Framing
     60             {
+    61   626x          if ($request->hasHeader('Transfer-Encoding')) {
+    62     4x              return Framing::chunked();
     63                 }
     64
+    65   622x          if ($request->hasHeader('Content-Length')) {
+    66   106x              return Framing::length((int) $request->getHeaderLine('Content-Length'));
     67                 }
     68
+    69   516x          $size = self::size($request->getBody());
     70
+    71   516x          if ($size === null) {
+    72    45x              return Safety::presumedEmpty($request) ? Framing::none() : Framing::chunked();
     73                 }
     74
+    75   476x          if ($size === 0 && in_array(strtoupper($request->getMethod()), self::BODILESS, true)) {
+    76   380x              return Framing::none();
     77                 }
     78
+    79   106x          return Framing::length($size);
     80             }
     81
+    82   861x      public static function size(StreamInterface $body): ?int
     83             {
+    84   861x          $size = $body->getSize();
     85
+    86   861x          return $size === null || $size < 0 || ($size === 0 && !$body->isSeekable()) ? null : $size;
     87             }
     88
+    89   889x      public static function target(RequestInterface $request): string
     90             {
+    91   889x          $target = $request->getRequestTarget();
+    92   889x          $uri = $request->getUri();
+    93   889x          $path = $uri->getPath();
+    94   889x          $query = $uri->getQuery() === '' ? '' : '?' . $uri->getQuery();
     95
+    96   889x          if ($target === '' || !str_starts_with($path, '/') || $target !== $path . $query) {
+    97     7x              return $target === '' ? '/' : $target;
     98                 }
     99
+   100   882x          $string = (string) $uri;
+   101   882x          $start = $uri->getScheme() === '' ? 0 : strlen($uri->getScheme()) + 1;
    102
+   103   882x          if (substr($string, $start, 2) !== '//') {
+   104    12x              return $target;
    105                 }
    106
+   107   870x          $start += 2 + strcspn($string, '/?#', $start + 2);
+   108   870x          $raw = substr($string, $start, strcspn($string, '?#', $start));
    109
+   110   870x          return str_starts_with($raw, '//') ? $raw . $query : $target;
    111             }
    112
+   113     6x      public static function chunk(string $bytes): string
    114             {
+   115     6x          return $bytes === '' ? '' : dechex(strlen($bytes)) . "\r\n" . $bytes . "\r\n";
    116             }
    117
+   118     8x      public static function lastChunk(): string
    119             {
+   120     8x          return "0\r\n\r\n";
    121             }
    122
+   123   616x      public static function host(RequestInterface $request): string
    124             {
+   125   616x          if ($request->hasHeader('Host')) {
+   126   610x              return $request->getHeaderLine('Host');
    127                 }
    128
+   129     6x          $uri = $request->getUri();
+   130     6x          $host = $uri->getHost();
    131
+   132     6x          if (str_contains($host, ':') && !str_starts_with($host, '[')) {
+   133     1x              $host = '[' . $host . ']';
    134                 }
    135
+   136     6x          $port = $uri->getPort();
    137
+   138     6x          return $port === null ? $host : $host . ':' . $port;
    139             }
    140         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
