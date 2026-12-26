[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http1](README.md) / `RequestWriter.php`

# `packages/http-client/src/Internal/Http1/RequestWriter.php`

**100.0%** of lines covered: 55 of 55.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Http1/RequestWriter.php) at `393411d`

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
+    18   271x      public static function head(RequestInterface $request, bool $decompress, ?string $target = null): string
     19             {
+    20   271x          $head = sprintf("%s %s HTTP/1.1\r\nHost: %s\r\n", $request->getMethod(), $target ?? self::target($request), self::host($request));
     21
+    22   271x          foreach ($request->getHeaders() as $name => $values) {
+    23   269x              if (strcasecmp((string) $name, 'Host') === 0) {
+    24   265x                  continue;
     25                     }
     26
+    27    92x              foreach ($values as $value) {
+    28    92x                  $head .= $name . ': ' . $value . "\r\n";
     29                     }
     30                 }
     31
+    32   271x          if (!$request->hasHeader('User-Agent')) {
+    33   238x              $head .= "User-Agent: psr-components/http-client\r\n";
     34                 }
     35
+    36   271x          if ($decompress && !$request->hasHeader('Accept-Encoding')) {
+    37   234x              $head .= "Accept-Encoding: gzip, deflate\r\n";
     38                 }
     39
+    40   271x          $userInfo = $request->getUri()->getUserInfo();
     41
+    42   271x          if ($userInfo !== '' && !$request->hasHeader('Authorization')) {
+    43     2x              $head .= 'Authorization: Basic ' . base64_encode(rawurldecode($userInfo)) . "\r\n";
     44                 }
     45
+    46   271x          if (!$request->hasHeader('Content-Length') && !$request->hasHeader('Transfer-Encoding')) {
+    47   233x              $framing = self::framing($request);
     48
+    49   233x              $head .= match ($framing->kind) {
+    50   233x                  FramingKind::Length => 'Content-Length: ' . $framing->length . "\r\n",
+    51   198x                  FramingKind::Chunked => "Transfer-Encoding: chunked\r\n",
+    52   233x                  default => '',
     53                     };
     54                 }
     55
+    56   271x          return $head . "\r\n";
     57             }
     58
+    59   648x      public static function framing(RequestInterface $request): Framing
     60             {
+    61   648x          if ($request->hasHeader('Transfer-Encoding')) {
+    62     4x              return Framing::chunked();
     63                 }
     64
+    65   644x          if ($request->hasHeader('Content-Length')) {
+    66   106x              return Framing::length((int) $request->getHeaderLine('Content-Length'));
     67                 }
     68
+    69   538x          $size = self::size($request->getBody());
     70
+    71   538x          if ($size === null) {
+    72    45x              return Safety::presumedEmpty($request) ? Framing::none() : Framing::chunked();
     73                 }
     74
+    75   498x          if ($size === 0 && in_array(strtoupper($request->getMethod()), self::BODILESS, true)) {
+    76   402x              return Framing::none();
     77                 }
     78
+    79   106x          return Framing::length($size);
     80             }
     81
+    82   883x      public static function size(StreamInterface $body): ?int
     83             {
+    84   883x          $size = $body->getSize();
     85
+    86   883x          return $size === null || $size < 0 || ($size === 0 && !$body->isSeekable()) ? null : $size;
     87             }
     88
+    89   911x      public static function target(RequestInterface $request): string
     90             {
+    91   911x          $target = $request->getRequestTarget();
+    92   911x          $uri = $request->getUri();
+    93   911x          $path = $uri->getPath();
+    94   911x          $query = $uri->getQuery() === '' ? '' : '?' . $uri->getQuery();
     95
+    96   911x          if ($target === '' || !str_starts_with($path, '/') || $target !== $path . $query) {
+    97     7x              return $target === '' ? '/' : $target;
     98                 }
     99
+   100   904x          $string = (string) $uri;
+   101   904x          $start = $uri->getScheme() === '' ? 0 : strlen($uri->getScheme()) + 1;
    102
+   103   904x          if (substr($string, $start, 2) !== '//') {
+   104    12x              return $target;
    105                 }
    106
+   107   892x          $start += 2 + strcspn($string, '/?#', $start + 2);
+   108   892x          $raw = substr($string, $start, strcspn($string, '?#', $start));
    109
+   110   892x          return str_starts_with($raw, '//') ? $raw . $query : $target;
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
+   123   638x      public static function host(RequestInterface $request): string
    124             {
+   125   638x          if ($request->hasHeader('Host')) {
+   126   632x              return $request->getHeaderLine('Host');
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
