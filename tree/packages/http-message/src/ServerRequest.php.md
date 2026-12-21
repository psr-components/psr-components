[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-message](../README.md) / [src](README.md) / `ServerRequest.php`

# `packages/http-message/src/ServerRequest.php`

**100.0%** of lines covered: 128 of 128.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-message/src/ServerRequest.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Message;
      6
      7         use NoDiscard;
      8         use Override;
      9         use Psr\Http\Message\ServerRequestInterface;
     10         use Psr\Http\Message\StreamInterface;
     11         use Psr\Http\Message\UploadedFileInterface;
     12         use Psr\Http\Message\UriInterface;
     13         use PsrComponents\Http\Message\Exceptions\InvalidHeader;
     14         use PsrComponents\Http\Message\Exceptions\InvalidParsedBody;
     15         use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
     16         use PsrComponents\Http\Message\Exceptions\InvalidUri;
     17         use PsrComponents\Http\Message\Internal\Headers;
     18         use PsrComponents\Http\Message\Internal\Message;
     19         use PsrComponents\Http\Message\Internal\Requests;
     20
     21         final class ServerRequest implements ServerRequestInterface
     22         {
     23             use Message;
     24             use Requests;
     25
     26             private string $method;
     27
     28             private UriInterface $uri;
     29
     30             /** @var array<string, list<string>> */
     31             private array $headers;
     32
     33             /** @var array<string, string> */
     34             private array $headerNames;
     35
     36             private ?StreamInterface $body;
     37
     38             private string $protocol;
     39
     40             private ?string $target = null;
     41
     42             /** @var array<array-key, mixed> */
     43             private array $cookies = [];
     44
     45             /** @var array<array-key, mixed> */
     46             private array $query = [];
     47
     48             /** @var array<array-key, mixed> */
     49             private array $files = [];
     50
     51             /** @var array<array-key, mixed>|object|null */
     52             private array|object|null $parsedBody = null;
     53
     54             /** @var array<string, mixed> */
     55             private array $attributes = [];
     56
     57             /**
     58              * @param array<array-key, mixed> $headers
     59              * @param array<array-key, mixed> $serverParams
     60              */
+    61   156x      public function __construct(
     62                 string $method,
     63                 UriInterface|string $uri,
     64                 array $headers = [],
     65                 StreamInterface|string $body = '',
     66                 string $protocolVersion = '1.1',
     67                 private array $serverParams = [],
     68             ) {
+    69   156x          $this->method = self::method($method);
+    70   156x          $this->uri = self::uri($uri);
+    71   156x          $this->seedHeaders($headers);
+    72   156x          $this->body = $body === '' ? null : (is_string($body) ? new Stream($body) : $body);
+    73   156x          $this->protocol = $protocolVersion === '1.1' ? '1.1' : self::protocol($protocolVersion);
     74             }
     75
     76             /**
     77              * @param array<array-key, mixed>|null $server
     78              * @param array<array-key, mixed>|null $query
     79              * @param array<array-key, mixed>|null $body
     80              * @param array<array-key, mixed>|null $cookies
     81              * @param array<array-key, mixed>|null $files
     82              */
+    83    28x      public static function fromGlobals(?array $server = null, ?array $query = null, ?array $body = null, ?array $cookies = null, ?array $files = null): self
     84             {
+    85    28x          $server ??= $_SERVER;
+    86    28x          $keys = array_values(array_filter(
+    87    28x              array_map(strval(...), array_keys($server)),
+    88    28x              static fn(string $key): bool => (str_starts_with($key, 'HTTP_') || $key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') && self::holds(self::headerName($key), $server[$key]),
+    89    28x          ));
+    90    28x          $headers = array_combine(
+    91    28x              array_map(self::headerName(...), $keys),
+    92    28x              array_map(static fn(string $key): mixed => $server[$key], $keys),
+    93    28x          );
     94
+    95    28x          $method = self::server($server, 'REQUEST_METHOD') ?? 'GET';
+    96    28x          $protocol = preg_match('#^HTTP/(\d(?:\.\d)?)$#D', self::server($server, 'SERVER_PROTOCOL') ?? '', $matches) === 1 ? $matches[1] : '1.1';
+    97    28x          $type = strtolower(trim(explode(';', self::server($server, 'CONTENT_TYPE') ?? '', 2)[0]));
+    98    28x          $form = $method === 'POST' && in_array($type, ['application/x-www-form-urlencoded', 'multipart/form-data'], true);
     99
+   100    28x          $request = new self($method, self::requestUri($server), $headers, new Stream(fopen('php://input', 'rb')), $protocol, $server);
    101
+   102    28x          $request->query = $query ?? $_GET;
+   103    28x          $request->cookies = $cookies ?? $_COOKIE;
+   104    28x          $request->parsedBody = $form ? $body ?? $_POST : null;
+   105    28x          $request->files = self::normalizeFiles($files ?? $_FILES);
+   106    27x          self::validateFiles($request->files, '');
    107
+   108    25x          return $request;
    109             }
    110
    111             /**
    112              * @return array{method: string, uri: UriInterface, headers: array<string, list<string>>, body: ?StreamInterface, protocol: string, target: ?string, serverParams: array<array-key, mixed>, cookies: array<array-key, mixed>, query: array<array-key, mixed>, files: array<array-key, mixed>, parsedBody: array<array-key, mixed>|object|null, attributes: array<string, mixed>}
    113              */
+   114     2x      public function __serialize(): array
    115             {
+   116     2x          return [
+   117     2x              'method' => $this->method,
+   118     2x              'uri' => $this->uri,
+   119     2x              'headers' => $this->headers,
+   120     2x              'body' => $this->body,
+   121     2x              'protocol' => $this->protocol,
+   122     2x              'target' => $this->target,
+   123     2x              'serverParams' => $this->serverParams,
+   124     2x              'cookies' => $this->cookies,
+   125     2x              'query' => $this->query,
+   126     2x              'files' => $this->files,
+   127     2x              'parsedBody' => $this->parsedBody,
+   128     2x              'attributes' => $this->attributes,
+   129     2x          ];
    130             }
    131
    132             /**
    133              * @param array<array-key, mixed> $data
    134              */
+   135     1x      public function __unserialize(array $data): void
    136             {
+   137     1x          $serverParams = $data['serverParams'] ?? null;
+   138     1x          $cookies = $data['cookies'] ?? null;
+   139     1x          $query = $data['query'] ?? null;
+   140     1x          $files = $data['files'] ?? null;
+   141     1x          $attributes = $data['attributes'] ?? null;
    142
+   143     1x          if (!is_array($serverParams) || !is_array($cookies) || !is_array($query) || !is_array($files) || !is_array($attributes)) {
+   144     1x              throw self::invalidSerialization();
    145                 }
    146
+   147     1x          $this->restoreRequest($data);
+   148     1x          self::validateFiles($files, '');
+   149     1x          $this->serverParams = $serverParams;
+   150     1x          $this->cookies = $cookies;
+   151     1x          $this->query = $query;
+   152     1x          $this->files = $files;
+   153     1x          $this->parsedBody = self::parsedBody($data['parsedBody'] ?? null);
+   154     1x          $this->attributes = array_combine(array_map(strval(...), array_keys($attributes)), array_values($attributes));
    155             }
    156
    157             /** @return array<array-key, mixed> */
    158             #[Override]
+   159     9x      public function getServerParams(): array
    160             {
+   161     9x          return $this->serverParams;
    162             }
    163
    164             /** @return array<array-key, mixed> */
    165             #[Override]
+   166     8x      public function getCookieParams(): array
    167             {
+   168     8x          return $this->cookies;
    169             }
    170
    171             /** @param array<array-key, mixed> $cookies */
    172             #[Override]
    173             #[NoDiscard]
+   174     3x      public function withCookieParams(array $cookies): static
    175             {
+   176     3x          $new = clone $this;
+   177     3x          $new->cookies = $cookies;
    178
+   179     3x          return $new;
    180             }
    181
    182             /** @return array<array-key, mixed> */
    183             #[Override]
+   184     7x      public function getQueryParams(): array
    185             {
+   186     7x          return $this->query;
    187             }
    188
    189             /** @param array<array-key, mixed> $query */
    190             #[Override]
    191             #[NoDiscard]
+   192     3x      public function withQueryParams(array $query): static
    193             {
+   194     3x          $new = clone $this;
+   195     3x          $new->query = $query;
    196
+   197     3x          return $new;
    198             }
    199
    200             /** @return array<array-key, mixed> */
    201             #[Override]
+   202     8x      public function getUploadedFiles(): array
    203             {
+   204     8x          return $this->files;
    205             }
    206
    207             /** @param array<array-key, mixed> $uploadedFiles */
    208             #[Override]
    209             #[NoDiscard]
+   210     5x      public function withUploadedFiles(array $uploadedFiles): static
    211             {
+   212     5x          self::validateFiles($uploadedFiles, '');
    213
+   214     4x          $new = clone $this;
+   215     4x          $new->files = $uploadedFiles;
    216
+   217     4x          return $new;
    218             }
    219
    220             /** @return array<array-key, mixed>|object|null */
    221             #[Override]
+   222    16x      public function getParsedBody(): array|object|null
    223             {
+   224    16x          return $this->parsedBody;
    225             }
    226
    227             /** @param array<array-key, mixed>|object|null $data */
    228             #[Override]
    229             #[NoDiscard]
+   230    10x      public function withParsedBody(mixed $data): static
    231             {
+   232    10x          $new = clone $this;
+   233    10x          $new->parsedBody = self::parsedBody($data);
    234
+   235     5x          return $new;
    236             }
    237
    238             /** @return array<string, mixed> */
    239             #[Override]
+   240    16x      public function getAttributes(): array
    241             {
+   242    16x          return $this->attributes;
    243             }
    244
    245             #[Override]
+   246    36x      public function getAttribute(string $name, mixed $default = null): mixed
    247             {
+   248    36x          return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    249             }
    250
    251             #[Override]
    252             #[NoDiscard]
+   253    22x      public function withAttribute(string $name, mixed $value): static
    254             {
+   255    22x          $new = clone $this;
+   256    22x          $new->attributes = array_replace($this->attributes, [$name => $value]);
    257
+   258    22x          return $new;
    259             }
    260
    261             #[Override]
    262             #[NoDiscard]
+   263     2x      public function withoutAttribute(string $name): static
    264             {
+   265     2x          $new = clone $this;
+   266     2x          $new->attributes = array_diff_key($this->attributes, [$name => true]);
    267
+   268     2x          return $new;
    269             }
    270
+   271    18x      private static function headerName(string $key): string
    272             {
+   273    18x          return ucwords(strtolower(str_replace('_', '-', str_starts_with($key, 'HTTP_') ? substr($key, 5) : $key)), '-');
    274             }
    275
+   276    18x      private static function holds(string $name, mixed $value): bool
    277             {
    278                 try {
+   279    18x              Headers::values($name, $value);
+   280     1x          } catch (InvalidHeader) {
+   281     1x              return false;
    282                 }
    283
+   284    18x          return true;
    285             }
    286
    287             /** @param array<array-key, mixed> $server */
+   288    28x      private static function server(array $server, string $key): ?string
    289             {
+   290    28x          return isset($server[$key]) && is_string($server[$key]) ? $server[$key] : null;
    291             }
    292
    293             /** @param array<array-key, mixed> $server */
+   294    28x      private static function requestUri(array $server): UriInterface
    295             {
+   296    28x          $https = self::server($server, 'HTTPS');
+   297    28x          $uri = new Uri()->withScheme($https !== null && $https !== '' && strtolower($https) !== 'off' ? 'https' : 'http');
+   298    28x          $host = self::server($server, 'HTTP_HOST');
+   299    28x          $name = self::server($server, 'SERVER_NAME');
+   300    28x          $authority = null;
    301
+   302    28x          if ($host !== null && preg_match('/^(\[[^\]]*\]|[^:\[\]]*)(?::(\d+))?$/D', $host, $matches) === 1) {
+   303    10x              $authority = self::authority($uri, $matches[1], $matches[2] ?? null);
    304                 }
    305
+   306    28x          if (!$authority instanceof \Psr\Http\Message\UriInterface && $name !== null) {
+   307     7x              $authority = self::authority($uri, $name, self::server($server, 'SERVER_PORT'));
    308                 }
    309
+   310    28x          $uri = $authority ?? $uri;
    311
+   312    28x          $requestUri = self::server($server, 'REQUEST_URI');
    313
+   314    28x          if ($requestUri === null) {
+   315    18x              return $uri->withQuery(self::server($server, 'QUERY_STRING') ?? '');
    316                 }
    317
+   318    10x          $parts = explode('?', (string) preg_replace('#^[a-z][a-z0-9+.\-]*://[^/?]*#i', '', $requestUri), 2);
    319
+   320    10x          return $uri->withPath($parts[0])->withQuery($parts[1] ?? '');
    321             }
    322
+   323    16x      private static function authority(UriInterface $uri, string $host, ?string $port): ?UriInterface
    324             {
    325                 try {
+   326    16x              return $uri->withHost($host)->withPort($port === null || $port === '' ? null : (int) $port);
+   327     7x          } catch (InvalidUri) {
+   328     7x              return null;
    329                 }
    330             }
    331
    332             /**
    333              * @param array<array-key, mixed> $files
    334              * @return array<array-key, mixed>
    335              */
+   336    28x      private static function normalizeFiles(array $files): array
    337             {
+   338    28x          return array_map(static fn(mixed $spec): mixed => is_array($spec) && isset($spec['tmp_name']) ? self::upload($spec) : $spec, $files);
    339             }
    340
    341             /**
    342              * @param array<array-key, mixed> $spec
    343              * @return UploadedFile|array<array-key, mixed>
    344              */
+   345     2x      private static function upload(array $spec): UploadedFile|array
    346             {
+   347     2x          if (!is_array($spec['tmp_name'])) {
+   348     2x              $size = self::field($spec, 'size');
    349
+   350     2x              return new UploadedFile(
+   351     2x                  self::field($spec, 'tmp_name') ?? '',
+   352     2x                  $size === null ? null : (int) $size,
+   353     2x                  (int) (self::field($spec, 'error') ?? throw new InvalidUploadedFile('error', 'An uploaded file entry needs an "error" field, as $_FILES has; pass UPLOAD_ERR_OK for a successful upload.')),
+   354     2x                  self::field($spec, 'name'),
+   355     2x                  self::field($spec, 'type'),
+   356     2x              );
    357                 }
    358
+   359     1x          $tree = [];
    360
+   361     1x          foreach (array_keys($spec['tmp_name']) as $key) {
+   362     1x              $tree[$key] = self::upload(array_map(static fn(mixed $field): mixed => is_array($field) ? $field[$key] ?? null : null, $spec));
    363                 }
    364
+   365     1x          return $tree;
    366             }
    367
    368             /** @return array<array-key, mixed>|object|null */
+   369    10x      private static function parsedBody(mixed $data): array|object|null
    370             {
+   371    10x          if ($data !== null && !is_array($data) && !is_object($data)) {
+   372     6x              throw new InvalidParsedBody(get_debug_type($data));
    373                 }
    374
+   375     5x          return $data;
    376             }
    377
    378             /** @param array<array-key, mixed> $spec */
+   379     2x      private static function field(array $spec, string $key): ?string
    380             {
+   381     2x          return isset($spec[$key]) && is_scalar($spec[$key]) ? (string) $spec[$key] : null;
    382             }
    383
    384             /** @param array<array-key, mixed> $files */
+   385    32x      private static function validateFiles(array $files, string $path): void
    386             {
+   387    32x          foreach (array_keys($files) as $key) {
+   388     9x              self::validateFile($files[$key], $path === '' ? (string) $key : "{$path}.{$key}");
    389                 }
    390             }
    391
+   392     9x      private static function validateFile(mixed $file, string $at): void
    393             {
+   394     9x          if (is_array($file)) {
+   395     5x              self::validateFiles($file, $at);
+   396     9x          } elseif (!$file instanceof UploadedFileInterface) {
+   397     4x              throw new InvalidUploadedFile(get_debug_type($file), 'Uploaded files must be a tree of UploadedFileInterface; got ' . get_debug_type($file) . " at \"{$at}\".");
    398                 }
    399             }
    400         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
