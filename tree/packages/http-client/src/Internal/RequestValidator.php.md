[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `RequestValidator.php`

# `packages/http-client/src/Internal/RequestValidator.php`

**100.0%** of lines covered: 40 of 40.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/RequestValidator.php) at `393411d`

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
      7         use Psr\Http\Message\RequestInterface;
      8         use PsrComponents\Http\Client\Exceptions\RequestError;
      9         use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
     10
     11         /**
     12          * @internal
     13          */
     14         final class RequestValidator
     15         {
     16             private const string ABSOLUTE = 'Use an absolute URI such as https://api.example.com/users';
     17
     18             private const string TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';
     19
+    20   863x      public static function check(RequestInterface $request): string
     21             {
+    22   863x          $method = $request->getMethod();
     23
+    24   863x          if (preg_match(self::TOKEN, $method) !== 1) {
+    25     1x              throw new RequestError($request, sprintf('the method "%s" is not a valid token. Use a method such as GET or POST', $method));
     26                 }
     27
+    28   862x          $target = RequestWriter::target($request);
     29
+    30   862x          if (preg_match('/^[\x21-\x7E]+$/D', $target) !== 1) {
+    31     3x              throw new RequestError($request, sprintf('the request target has a space or control character at byte %d. Percent-encode it', strspn($target, implode('', array_map(chr(...), range(0x21, 0x7E))))));
     32                 }
     33
+    34   859x          $uri = $request->getUri();
+    35   859x          $scheme = strtolower($uri->getScheme());
     36
+    37   859x          if ($scheme === '') {
+    38    11x              throw new RequestError($request, 'the URI has no scheme. ' . self::ABSOLUTE);
     39                 }
     40
+    41   848x          if ($scheme !== 'http' && $scheme !== 'https') {
+    42     3x              throw new RequestError($request, sprintf('the scheme %s is not supported. Use http or https', $scheme));
     43                 }
     44
+    45   845x          $host = $uri->getHost();
     46
+    47   845x          if ($host === '') {
+    48     1x              throw new RequestError($request, 'the URI has no host. ' . self::ABSOLUTE);
     49                 }
     50
+    51   844x          if (strpbrk($host, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x20\x7f/?#@\\") !== false) {
+    52     2x              throw new RequestError($request, sprintf('the host "%s" contains a character a host name cannot hold. Check the URI', $host));
     53                 }
     54
+    55   842x          foreach ($request->getHeaders() as $name => $values) {
+    56   842x              $name = (string) $name;
     57
+    58   842x              if (preg_match(self::TOKEN, $name) !== 1) {
+    59     1x                  throw new RequestError($request, sprintf("the header name \"%s\" is not a valid token. Use only letters, digits and !#$%%&'*+-.^_`|~", $name));
     60                     }
     61
+    62   842x              foreach ($values as $value) {
+    63   842x                  if (strpbrk($value, "\r\n\0") !== false) {
+    64     2x                      throw new RequestError($request, sprintf('the value of the header %s contains a line break or NUL byte. Remove it; a header value is a single line', $name));
     65                         }
     66                     }
     67                 }
     68
+    69   839x          self::framing($request);
     70
+    71   831x          return $target;
     72             }
     73
+    74   839x      private static function framing(RequestInterface $request): void
     75             {
+    76   839x          $length = $request->hasHeader('Content-Length');
+    77   839x          $coding = $request->hasHeader('Transfer-Encoding');
     78
+    79   839x          if ($length && $coding) {
+    80     2x              throw new RequestError($request, 'it sets both Content-Length and Transfer-Encoding. Remove both and the client frames the body itself');
     81                 }
     82
+    83   837x          if ($length && preg_match('/^\d{1,18}$/D', $request->getHeaderLine('Content-Length')) !== 1) {
+    84     2x              throw new RequestError($request, sprintf('the Content-Length "%s" is not a number of bytes. Remove it and the client sets it from the body', $request->getHeaderLine('Content-Length')));
     85                 }
     86
+    87   835x          $size = RequestWriter::size($request->getBody());
     88
+    89   835x          if ($length && $size !== null && (int) $request->getHeaderLine('Content-Length') !== $size) {
+    90     1x              throw new RequestError($request, sprintf('the Content-Length "%s" does not match the body, which has %d bytes. Remove it and the client sets it from the body', $request->getHeaderLine('Content-Length'), $size));
     91                 }
     92
+    93   834x          if ($coding) {
+    94     6x              $codings = array_map(static fn(string $coding): string => strtolower(trim($coding)), explode(',', $request->getHeaderLine('Transfer-Encoding')));
     95
+    96     6x              if (array_pop($codings) !== 'chunked' || in_array('chunked', $codings, true)) {
+    97     3x                  throw new RequestError($request, sprintf('the Transfer-Encoding "%s" does not end with chunked. Remove it and the client frames the body itself', $request->getHeaderLine('Transfer-Encoding')));
     98                     }
     99                 }
    100             }
    101
+   102   288x      public static function describe(RequestInterface $request): string
    103             {
+   104   288x          return addcslashes($request->getMethod() . ' ' . $request->getUri()->withUserInfo('')->withQuery('')->withFragment('')->__toString(), "\0..\37\177");
    105             }
    106         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
