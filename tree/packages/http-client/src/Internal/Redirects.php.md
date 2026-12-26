[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Redirects.php`

# `packages/http-client/src/Internal/Redirects.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/a76a3c9ba03ce54dff632f941d398fa7aca397dd/packages/http-client/src/Internal/Redirects.php) at `a76a3c9`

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
+    21   683x      public function __construct(private StreamFactoryInterface $streams, private array $credentials = []) {}
     22
+    23   297x      public function next(RequestInterface $original, RequestInterface $current, ResponseInterface $response): ?RequestInterface
     24             {
+    25   297x          $status = $response->getStatusCode();
+    26   297x          $location = $response->getHeaderLine('Location');
     27
+    28   297x          if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
+    29   237x              return null;
     30                 }
     31
+    32    70x          $uri = $this->resolve($current->getUri(), $location);
     33
+    34    70x          if (!$uri instanceof UriInterface || (strtolower($current->getUri()->getScheme()) === 'https' && $uri->getScheme() === 'http')) {
+    35    12x              return null;
     36                 }
     37
+    38    59x          $method = strtoupper($current->getMethod());
+    39    59x          $toGet = ($status === 303 && $method !== 'HEAD') || (in_array($status, [301, 302], true) && $method === 'POST');
     40
+    41    59x          if (!$toGet && $method !== 'HEAD' && !Safety::resendable($current)) {
+    42     5x              return null;
     43                 }
     44
+    45    54x          $sameOrigin = Connector::origin($uri) === Connector::origin($original->getUri());
+    46    54x          $userInfo = explode(':', $current->getUri()->getUserInfo(), 2);
+    47    54x          $next = $current->withUri(
+    48    54x              $sameOrigin ? $uri->withUserInfo(rawurldecode($userInfo[0]), isset($userInfo[1]) ? rawurldecode($userInfo[1]) : null) : $uri,
+    49    54x              $sameOrigin && Connector::origin($uri) === Connector::origin($current->getUri()),
+    50    54x          );
     51
+    52    54x          if ($current->getRequestTarget() !== self::target($current->getUri())) {
+    53     1x              $next = $next->withRequestTarget(self::target($next->getUri()));
     54                 }
     55
+    56    54x          if (!$sameOrigin) {
+    57    19x              foreach (array_keys($next->getHeaders()) as $name) {
+    58    19x                  if (Redaction::sensitive((string) $name) || in_array(strtolower((string) $name), $this->credentials, true)) {
+    59     8x                      $next = $next->withoutHeader((string) $name);
     60                         }
     61                     }
     62                 }
     63
+    64    54x          if ($toGet) {
+    65     5x              $next = $next->withMethod('GET')->withBody($this->streams->createStream(''))->withoutHeader('Transfer-Encoding');
     66
+    67     5x              foreach (array_keys($next->getHeaders()) as $name) {
+    68     5x                  if (str_starts_with(strtolower((string) $name), 'content-')) {
+    69     4x                      $next = $next->withoutHeader((string) $name);
     70                         }
     71                     }
     72                 }
     73
+    74    54x          return $next;
     75             }
     76
+    77    70x      private function resolve(UriInterface $current, string $location): ?UriInterface
     78             {
+    79    70x          $base = Uri::parse((string) $current->withUserInfo('')->withFragment(''));
+    80    70x          $target = $base instanceof Uri ? Uri::parse($location, $base) : null;
+    81    70x          $scheme = $target?->getScheme();
+    82    70x          $host = $target?->getRawHost();
     83
+    84    70x          if (!$target instanceof Uri || ($scheme !== 'http' && $scheme !== 'https') || $host === null || $host === '') {
+    85     7x              return null;
     86                 }
     87
     88                 try {
+    89    63x              return $current
+    90    63x                  ->withFragment('')
+    91    63x              ->withScheme($scheme)
+    92    63x              ->withUserInfo('')
+    93    63x              ->withHost($host)
+    94    63x              ->withPort($target->getPort())
+    95    63x              ->withPath($target->getRawPath())
+    96    63x              ->withQuery($target->getRawQuery() ?? '');
+    97     2x          } catch (InvalidArgumentException) {
+    98     2x              return null;
     99                 }
    100             }
    101
+   102    54x      private static function target(UriInterface $uri): string
    103             {
+   104    54x          $path = $uri->getPath();
+   105    54x          $query = $uri->getQuery();
    106
+   107    54x          return ($path === '' ? '/' : $path) . ($query === '' ? '' : "?{$query}");
    108             }
    109         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
