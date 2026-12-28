[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Redirects.php`

# `packages/http-client/src/Internal/Redirects.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Redirects.php) at `4bbf6c8`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use InvalidArgumentException;
      8         use Psr\Http\Message\RequestInterface;
      9         use Psr\Http\Message\ResponseInterface;
     10         use Psr\Http\Message\StreamFactoryInterface;
     11         use Psr\Http\Message\UriInterface;
     12         use PsrComponents\Http\Client\Internal\Io\Connector;
     13         use Uri\Rfc3986\Uri;
     14
     15         /**
     16          * @internal
     17          */
     18         final readonly class Redirects
     19         {
     20             /** @param list<string> $credentials */
+    21   728x      public function __construct(private StreamFactoryInterface $streams, private array $credentials = []) {}
     22
+    23   321x      public function next(RequestInterface $original, RequestInterface $current, ResponseInterface $response): ?RequestInterface
     24             {
+    25   321x          $status = $response->getStatusCode();
+    26   321x          $location = $response->getHeaderLine('Location');
     27
+    28   321x          if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
+    29   260x              return null;
     30                 }
     31
+    32    71x          $uri = $this->resolve($current->getUri(), $location);
     33
+    34    71x          if (!$uri instanceof UriInterface || (strtolower($current->getUri()->getScheme()) === 'https' && $uri->getScheme() === 'http')) {
+    35    12x              return null;
     36                 }
     37
+    38    60x          $method = strtoupper($current->getMethod());
+    39    60x          $toGet = ($status === 303 && $method !== 'HEAD') || (in_array($status, [301, 302], true) && $method === 'POST');
     40
+    41    60x          if (!$toGet && $method !== 'HEAD' && !Safety::resendable($current)) {
+    42     5x              return null;
     43                 }
     44
+    45    55x          $sameOrigin = Connector::origin($uri) === Connector::origin($original->getUri());
+    46    55x          $userInfo = explode(':', $current->getUri()->getUserInfo(), 2);
+    47    55x          $next = $current->withUri(
+    48    55x              $sameOrigin ? $uri->withUserInfo(rawurldecode($userInfo[0]), isset($userInfo[1]) ? rawurldecode($userInfo[1]) : null) : $uri,
+    49    55x              $sameOrigin && Connector::origin($uri) === Connector::origin($current->getUri()),
+    50    55x          );
     51
+    52    55x          if ($current->getRequestTarget() !== self::target($current->getUri())) {
+    53     1x              $next = $next->withRequestTarget(self::target($next->getUri()));
     54                 }
     55
+    56    55x          if (!$sameOrigin) {
+    57    20x              foreach (array_keys($next->getHeaders()) as $name) {
+    58    20x                  if (Redaction::sensitive((string) $name) || in_array(strtolower((string) $name), $this->credentials, true)) {
+    59     8x                      $next = $next->withoutHeader((string) $name);
     60                         }
     61                     }
     62                 }
     63
+    64    55x          if ($toGet) {
+    65     5x              $next = $next->withMethod('GET')->withBody($this->streams->createStream(''))->withoutHeader('Transfer-Encoding');
     66
+    67     5x              foreach (array_keys($next->getHeaders()) as $name) {
+    68     5x                  if (str_starts_with(strtolower((string) $name), 'content-')) {
+    69     4x                      $next = $next->withoutHeader((string) $name);
     70                         }
     71                     }
     72                 }
     73
+    74    55x          return $next;
     75             }
     76
+    77    71x      private function resolve(UriInterface $current, string $location): ?UriInterface
     78             {
+    79    71x          $base = Uri::parse((string) $current->withUserInfo('')->withFragment(''));
+    80    71x          $target = $base instanceof Uri ? Uri::parse($location, $base) : null;
+    81    71x          $scheme = $target?->getScheme();
+    82    71x          $host = $target?->getRawHost();
     83
+    84    71x          if (!$target instanceof Uri || ($scheme !== 'http' && $scheme !== 'https') || $host === null || $host === '') {
+    85     7x              return null;
     86                 }
     87
     88                 try {
+    89    64x              return $current
+    90    64x                  ->withFragment('')
+    91    64x              ->withScheme($scheme)
+    92    64x              ->withUserInfo('')
+    93    64x              ->withHost($host)
+    94    64x              ->withPort($target->getPort())
+    95    64x              ->withPath($target->getRawPath())
+    96    64x              ->withQuery($target->getRawQuery() ?? '');
+    97     2x          } catch (InvalidArgumentException) {
+    98     2x              return null;
     99                 }
    100             }
    101
+   102    55x      private static function target(UriInterface $uri): string
    103             {
+   104    55x          $path = $uri->getPath();
+   105    55x          $query = $uri->getQuery();
    106
+   107    55x          return ($path === '' ? '/' : $path) . ($query === '' ? '' : "?{$query}");
    108             }
    109         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
