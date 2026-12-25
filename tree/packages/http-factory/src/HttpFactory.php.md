[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-factory](../README.md) / [src](README.md) / `HttpFactory.php`

# `packages/http-factory/src/HttpFactory.php`

**100.0%** of lines covered: 39 of 39.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c7ba8172daf529ca251b13a078ff06439fe92171/packages/http-factory/src/HttpFactory.php) at `c7ba817`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Factory;
      6
      7         use Override;
      8         use Psr\Http\Message\RequestFactoryInterface;
      9         use Psr\Http\Message\RequestInterface;
     10         use Psr\Http\Message\ResponseFactoryInterface;
     11         use Psr\Http\Message\ResponseInterface;
     12         use Psr\Http\Message\ServerRequestFactoryInterface;
     13         use Psr\Http\Message\ServerRequestInterface;
     14         use Psr\Http\Message\StreamFactoryInterface;
     15         use Psr\Http\Message\StreamInterface;
     16         use Psr\Http\Message\UploadedFileFactoryInterface;
     17         use Psr\Http\Message\UploadedFileInterface;
     18         use Psr\Http\Message\UriFactoryInterface;
     19         use Psr\Http\Message\UriInterface;
     20         use PsrComponents\Http\Factory\Exceptions\FileNotOpened;
     21         use PsrComponents\Http\Factory\Exceptions\InvalidFileMode;
     22         use PsrComponents\Http\Factory\Exceptions\InvalidResource;
     23         use PsrComponents\Http\Factory\Exceptions\InvalidUriType;
     24         use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
     25         use PsrComponents\Http\Message\Request;
     26         use PsrComponents\Http\Message\Response;
     27         use PsrComponents\Http\Message\ServerRequest;
     28         use PsrComponents\Http\Message\Stream;
     29         use PsrComponents\Http\Message\UploadedFile;
     30         use PsrComponents\Http\Message\Uri;
     31         use ValueError;
     32
     33         final readonly class HttpFactory implements RequestFactoryInterface, ResponseFactoryInterface, ServerRequestFactoryInterface, StreamFactoryInterface, UploadedFileFactoryInterface, UriFactoryInterface
     34         {
     35             private const array MODES = ['r' => true, 'rb' => true, 'r+' => true, 'r+b' => true, 'w' => true, 'wb' => true, 'w+' => true, 'w+b' => true, 'a' => true, 'ab' => true, 'a+' => true, 'x' => true, 'c' => true];
     36
     37             private Response $response;
     38
+    39   920x      public function __construct()
     40             {
+    41   920x          $this->response = new Response();
     42             }
     43
     44             #[Override]
+    45    11x      public function createRequest(string $method, mixed $uri): RequestInterface
     46             {
+    47    11x          return new Request($method, self::uri($uri));
     48             }
     49
     50             #[Override]
+    51   500x      public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
     52             {
+    53   500x          return $this->response->withStatus($code, $reasonPhrase);
     54             }
     55
     56             /** @param array<array-key, mixed> $serverParams */
     57             #[Override]
+    58    27x      public function createServerRequest(string $method, mixed $uri, array $serverParams = []): ServerRequestInterface
     59             {
+    60    27x          return new ServerRequest($method, self::uri($uri), serverParams: $serverParams);
     61             }
     62
     63             #[Override]
+    64    16x      public function createStream(string $content = ''): StreamInterface
     65             {
+    66    16x          return new Stream($content);
     67             }
     68
     69             #[Override]
+    70   651x      public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
     71             {
+    72   651x          if (!isset(self::MODES[$mode]) && preg_match('/^[rwaxc][bten]*\+?[bten]*$/D', $mode) !== 1) {
+    73     8x              throw new InvalidFileMode($mode);
     74                 }
     75
+    76   643x          if ($filename === '') {
+    77     2x              throw new FileNotOpened($filename, $mode, 'the filename is empty');
     78                 }
     79
+    80   641x          $error = null;
+    81   641x          set_error_handler(static function (int $level, string $message) use (&$error): bool {
+    82     6x              $error ??= $message;
     83
+    84     6x              return true;
+    85   641x          });
     86
     87                 try {
+    88   641x              if (is_dir($filename)) {
+    89     1x                  throw new FileNotOpened($filename, $mode, 'it is a directory');
     90                     }
     91
+    92   640x              $resource = fopen($filename, $mode);
+    93     2x          } catch (ValueError $exception) {
+    94     1x              $error ??= $exception->getMessage();
+    95     1x              $resource = false;
     96                 } finally {
+    97   641x              restore_error_handler();
     98                 }
     99
+   100   640x          if ($resource === false) {
+   101     7x              throw new FileNotOpened($filename, $mode, self::reason($filename, $error ?? 'fopen() failed'));
    102                 }
    103
+   104   633x          return new Stream($resource);
    105             }
    106
    107             /** @psalm-param mixed $resource */
    108             #[Override]
+   109    17x      public function createStreamFromResource(mixed $resource): StreamInterface
    110             {
+   111    17x          if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
+   112     2x              throw new InvalidResource(get_debug_type($resource));
    113                 }
    114
+   115    16x          return new Stream($resource);
    116             }
    117
    118             #[Override]
+   119     8x      public function createUploadedFile(
    120                 StreamInterface $stream,
    121                 ?int $size = null,
    122                 int $error = UPLOAD_ERR_OK,
    123                 ?string $clientFilename = null,
    124                 ?string $clientMediaType = null,
    125             ): UploadedFileInterface {
+   126     8x          if (!$stream->isReadable()) {
+   127     1x              throw new InvalidUploadedFile('stream', 'An uploaded file needs a readable stream; open it with a readable mode such as "r" or "r+".');
    128                 }
    129
+   130     7x          return new UploadedFile($stream, $size ?? $stream->getSize(), $error, $clientFilename, $clientMediaType);
    131             }
    132
    133             #[Override]
+   134    15x      public function createUri(string $uri = ''): UriInterface
    135             {
+   136    15x          return new Uri($uri);
    137             }
    138
+   139     7x      private static function reason(string $filename, string $error): string
    140             {
+   141     7x          foreach (['is_dir(): ', 'fopen(): ', "fopen({$filename}): "] as $prefix) {
+   142     7x              if (str_starts_with($error, $prefix)) {
+   143     7x                  $error = substr($error, strlen($prefix));
    144
+   145     7x                  break;
    146                     }
    147                 }
    148
+   149     7x          return str_starts_with($error, 'Failed to open stream: ') ? substr($error, 23) : $error;
    150             }
    151
+   152    36x      private static function uri(mixed $uri): UriInterface|string
    153             {
+   154    36x          if (!is_string($uri) && !$uri instanceof UriInterface) {
+   155     2x              throw new InvalidUriType(get_debug_type($uri));
    156                 }
    157
+   158    34x          return $uri;
    159             }
    160         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
