[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-handlers](../README.md) / [src](README.md) / `Emitter.php`

# `packages/http-handlers/src/Emitter.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-handlers/src/Emitter.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Handlers;
      6
      7         use Psr\Http\Message\ResponseInterface;
      8         use PsrComponents\Http\Handlers\Exceptions\HeadersAlreadySent;
      9         use PsrComponents\Http\Handlers\Exceptions\InvalidChunkSize;
     10         use PsrComponents\Http\Handlers\Exceptions\InvalidResponse;
     11
     12         final readonly class Emitter
     13         {
     14             private const string TOKEN = "/^[!#$%&'*+\-.^_`|~0-9A-Za-z]+$/D";
     15
     16             private const string REASON = '/^[\x09\x20-\x7E\x80-\xFF]*$/D';
     17
+    18    37x      public function __construct(private int $chunkSize = 8192)
     19             {
+    20    37x          if ($chunkSize < 1) {
+    21     2x              throw new InvalidChunkSize($chunkSize);
     22                 }
     23             }
     24
+    25    35x      public function emit(ResponseInterface $response): void
     26             {
+    27    35x          if (headers_sent($file, $line)) {
+    28     1x              throw new HeadersAlreadySent($file, $line, \sprintf('output started at %s:%d, so headers were already sent', addcslashes($file, "\0..\37\177"), $line));
     29                 }
     30
     31                 /** @var list<array{name: string, flags: int, buffer_used: int}> $buffers */
+    32    34x          $buffers = ob_get_status(true);
     33
+    34    34x          foreach ($buffers as $buffer) {
+    35     3x              if ($buffer['buffer_used'] > 0) {
+    36     1x                  throw new HeadersAlreadySent(null, null, \sprintf('an output buffer holds %d bytes, which PHP would send before the response', $buffer['buffer_used']));
     37                     }
     38                 }
     39
+    40    33x          $headers = $response->getHeaders();
     41
+    42    33x          foreach ($headers as $name => $values) {
+    43    17x              if (preg_match(self::TOKEN, (string) $name) !== 1) {
+    44     5x                  throw new InvalidResponse($response, \sprintf('the header name "%s" is not a token; use only letters, digits and !#$%%&\'*+-.^_`|~', addcslashes((string) $name, "\0..\37\177")));
     45                     }
     46
+    47    16x              if (strcasecmp((string) $name, 'Status') === 0) {
+    48     3x                  throw new InvalidResponse($response, \sprintf('the %s header is not an HTTP field but a CGI one, which PHP-FPM and other CGI servers read as the response status in place of the status code; remove it and set the status with withStatus()', $name));
     49                     }
     50
+    51    16x              foreach ($values as $value) {
+    52    16x                  if (strpbrk($name . ': ' . $value, "\r\n\0") !== false) {
+    53     3x                      throw new InvalidResponse($response, \sprintf('the %s header holds a line break or NUL byte, which PHP refuses to send', $name));
     54                         }
     55                     }
     56                 }
     57
+    58    22x          $reason = $response->getReasonPhrase();
     59
+    60    22x          if (preg_match(self::REASON, $reason) !== 1) {
+    61     4x              throw new InvalidResponse($response, \sprintf('the reason phrase "%s" holds a control character, which would make PHP drop the status line', addcslashes($reason, "\0..\37\177")));
     62                 }
     63
+    64    18x          $status = $response->getStatusCode();
+    65    18x          $hasBody = $status >= 200 && $status !== 204 && $status !== 304;
+    66    18x          $body = $response->getBody();
     67
+    68    18x          if ($hasBody && !$body->isReadable()) {
+    69     1x              throw new InvalidResponse($response, 'its body is not readable');
     70                 }
     71
+    72    17x          foreach ($headers as $name => $values) {
+    73     2x              $replace = strcasecmp((string) $name, 'Set-Cookie') !== 0;
     74
+    75     2x              foreach ($values as $value) {
+    76     2x                  header($name . ': ' . $value, $replace);
+    77     2x                  $replace = false;
     78                     }
     79                 }
     80
+    81    17x          $version = $response->getProtocolVersion();
+    82    17x          header(\sprintf('HTTP/%s %d%s', $version === '1.0' ? '1.0' : '1.1', $status, $reason === '' ? '' : ' ' . $reason), true, $status);
     83
+    84    17x          if (!$hasBody) {
+    85     7x              return;
     86                 }
     87
+    88    10x          for ($level = \count($buffers) - 1; $level >= 0; $level--) {
+    89     1x              if ($buffers[$level]['name'] !== 'default output handler' || ($buffers[$level]['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
+    90     1x                  break;
     91                     }
     92
+    93     1x              ob_end_clean();
     94                 }
     95
+    96    10x          if ($body->isSeekable()) {
+    97     7x              $body->rewind();
     98                 }
     99
+   100    10x          while (!$body->eof()) {
+   101     7x              $chunk = $body->read($this->chunkSize);
    102
+   103     7x              if ($chunk !== '') {
+   104     6x                  echo $chunk;
+   105     6x                  flush();
    106
+   107     6x                  continue;
    108                     }
    109
+   110     2x              if ($body->getMetadata('timed_out') === true) {
+   111     1x                  break;
    112                     }
    113
+   114     1x              usleep(1000);
    115                 }
    116             }
    117         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
