[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Exchange.php`

# `packages/http-client/src/Internal/Exchange.php`

**100.0%** of lines covered: 174 of 174.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Exchange.php) at `ec97527`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use Closure;
      8         use Generator;
      9         use Psr\Http\Message\RequestInterface;
     10         use Psr\Http\Message\ResponseFactoryInterface;
     11         use Psr\Http\Message\ResponseInterface;
     12         use Psr\Http\Message\StreamFactoryInterface;
     13         use Psr\Http\Message\StreamInterface;
     14         use PsrComponents\Http\Client\Exceptions\NetworkError;
     15         use PsrComponents\Http\Client\Exceptions\RequestError;
     16         use PsrComponents\Http\Client\Exceptions\ResponseError;
     17         use PsrComponents\Http\Client\Internal\Fields\RequestFields;
     18         use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
     19         use PsrComponents\Http\Client\Internal\Http1\Framing;
     20         use PsrComponents\Http\Client\Internal\Http1\FramingKind;
     21         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     22         use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
     23         use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
     24         use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
     25         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     26         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     27         use PsrComponents\Http\Client\Internal\Http2\Session;
     28         use PsrComponents\Http\Client\Internal\Http3\ProtocolError as Http3ProtocolError;
     29         use PsrComponents\Http\Client\Internal\Io\Connection;
     30         use PsrComponents\Http\Client\Internal\Io\Deadline;
     31         use PsrComponents\Http\Client\Internal\Io\Failure;
     32         use PsrComponents\Http\Client\NetworkFailure;
     33         use Throwable;
     34
     35         /**
     36          * @internal
     37          */
     38         final readonly class Exchange
     39         {
     40             private const int CHUNK = 65_536;
     41
     42             /**
     43              * @param list<string> $credentials
     44              */
+    45   597x      public function __construct(
     46                 private ResponseFactoryInterface $responseFactory,
     47                 private StreamFactoryInterface $streamFactory,
     48                 private bool $decompress,
     49                 private ?int $maxBodySize = null,
     50                 private ?int $maxCompressionRatio = null,
     51                 private array $credentials = [],
+    52   597x      ) {}
     53
+    54   543x      public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null): ResponseInterface
     55             {
+    56   543x          $target ??= RequestWriter::target($request);
     57
+    58   543x          if ($connection->shared()) {
+    59   316x              return $this->stream($request, $target, $connection, $deadline);
     60                 }
     61
     62                 try {
+    63   227x              return $this->exchange($request, $target, $connection, $deadline);
+    64    57x          } catch (Failure $failure) {
+    65    23x              $connection->reusable = false;
     66
+    67    23x              throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
+    68    35x          } catch (Malformed $malformed) {
+    69    17x              $connection->reusable = false;
     70
+    71    17x              throw new ResponseError($request, $malformed->getMessage());
     72                 }
     73             }
     74
+    75   316x      private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
     76             {
+    77   316x          $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
+    78   316x          $decompress = $this->decompress && !$request->hasHeader('Range');
+    79   316x          $head = strtoupper($request->getMethod()) === 'HEAD';
+    80   316x          $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
+    81   316x          $chunks = self::chunks($request, RequestWriter::framing($request));
+    82   316x          $body = static function () use ($chunks): ?string {
+    83   315x              if (!$chunks->valid()) {
+    84   309x                  return null;
     85                     }
     86
+    87    75x              $chunk = $chunks->current();
+    88    75x              $chunks->next();
     89
+    90    74x              return $chunk;
+    91   316x          };
+    92   316x          $sinkFor = function (int $status, array $fields) use ($decode): BodySink {
     93                     /** @var list<array{string, string}> $fields */
+    94   279x              $codings = [];
     95
+    96   279x              foreach ($fields as [$name, $value]) {
+    97   135x                  if ($name === 'content-encoding') {
+    98     2x                      $codings[] = $value;
     99                         }
    100                     }
    101
+   102   279x              return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null);
+   103   316x          };
    104
    105                 try {
+   106   316x              [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);
    107
+   108   269x              return $this->response($request, new ResponseHead($status, '', $connection->protocol, ...self::headers($fields)), $sink->finish(), $sink->decodes());
+   109    98x          } catch (Unprocessed $unprocessed) {
+   110    15x              throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
+   111    83x          } catch (Failure $failure) {
+   112    15x              $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());
    113
+   114    15x              throw $failure->stale ? new Retryable($error, false) : $error;
+   115    69x          } catch (Oversized $oversized) {
+   116     1x              throw new RequestError($request, $oversized->getMessage());
+   117    68x          } catch (Malformed|ProtocolError|Http3ProtocolError $error) {
+   118    59x              throw new ResponseError($request, $error->getMessage());
    119                 }
    120             }
    121
    122             /**
    123              * @param list<array{string, string}> $fields
    124              * @return array{array<string, list<string>>, array<string, string>}
    125              */
+   126   269x      private static function headers(array $fields): array
    127             {
+   128   269x          $headers = [];
+   129   269x          $names = [];
    130
+   131   269x          foreach ($fields as [$name, $value]) {
+   132   130x              $headers[$name][] = $value;
+   133   130x              $names[$name] = $name;
    134                 }
    135
+   136   269x          return [$headers, $names];
    137             }
    138
+   139   227x      private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    140             {
+   141   227x          $framing = RequestWriter::framing($request);
+   142   227x          $decompress = $this->decompress && !$request->hasHeader('Range');
+   143   227x          $chunks = self::chunks($request, $framing);
+   144   227x          $chunks->current();
+   145   218x          $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
+   146   218x          $buffer = '';
+   147   218x          $head = null;
    148
+   149   218x          if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
+   150     4x              $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);
    151
+   152     3x              if ($head instanceof ResponseHead && $head->status >= 200) {
+   153     1x                  $connection->reusable = false;
    154                     } else {
+   155     2x                  $head = null;
+   156     2x                  $this->writeBody($chunks, $framing, $connection, $deadline);
    157                     }
    158                 } else {
+   159   214x              $this->writeBody($chunks, $framing, $connection, $deadline);
    160                 }
    161
+   162   213x          $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
+   163   209x          $bodyFraming = Framing::forResponse($head, $request->getMethod());
+   164   208x          $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
+   165   191x              ? Decoder::for(implode(',', $head->header('Content-Encoding')))
+   166    20x              : null;
    167
+   168   208x          $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder);
+   169   206x          $this->readBody($bodyFraming, $connection, $buffer, $sink->push(...), $deadline);
+   170   198x          $body = $sink->finish();
    171
+   172   196x          $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
+   173   196x          $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];
    174
+   175   196x          if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
+   176    41x              $connection->reusable = false;
    177                 }
    178
+   179   196x          return $this->response($request, $head, $body, $decoder instanceof Decoder);
    180             }
    181
+   182     4x      private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    183             {
    184                 try {
+   185     4x              $head = $this->nextHead($connection, $buffer, $wait);
+   186     2x          } catch (Failure $failure) {
+   187     2x              if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
+   188     1x                  return null;
    189                     }
    190
+   191     1x              throw $failure;
    192                 }
    193
+   194     2x          return $head->status === 100 ? null : $head;
    195             }
    196
+   197   212x      private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    198             {
+   199   212x          while (true) {
+   200   212x              $head = $this->nextHead($connection, $buffer, $deadline);
    201
+   202   209x              if ($head->status === 101) {
+   203     1x                  throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
    204                     }
    205
+   206   208x              if ($head->status >= 200) {
+   207   208x                  return $head;
    208                     }
    209                 }
    210             }
    211
+   212   214x      private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    213             {
+   214   214x          while (true) {
+   215   214x              $head = ResponseParser::head($buffer);
    216
+   217   214x              if ($head instanceof ResponseHead) {
+   218   210x                  return $head;
    219                     }
    220
+   221   214x              $data = $connection->read($deadline);
    222
+   223   212x              if ($data === '') {
+   224    15x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
    225                     }
    226
+   227   211x              $buffer .= $data;
    228                 }
    229             }
    230
    231             /** @param Generator<int, string> $chunks */
+   232   216x      private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    233             {
    234                 try {
+   235   216x              if ($chunks->valid()) {
+   236   216x                  foreach ($chunks as $bytes) {
+   237    44x                      $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
    238                         }
    239                     }
+   240     4x          } catch (RequestError $error) {
+   241     3x              $connection->close();
    242
+   243     3x              throw $error;
    244                 }
    245
+   246   212x          if ($framing->kind === FramingKind::Chunked) {
+   247     7x              $connection->write(RequestWriter::lastChunk(), $deadline);
    248                 }
    249             }
    250
    251             /** @return Generator<int, string> */
+   252   542x      private static function chunks(RequestInterface $request, Framing $framing): Generator
    253             {
+   254   542x          if ($framing->kind === FramingKind::None) {
+   255   335x              return;
    256                 }
    257
+   258   216x          $body = $request->getBody();
+   259   216x          $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);
    260
+   261   215x          if ($position !== null) {
+   262   187x              self::fromBody($request, static fn() => $body->rewind());
    263                 }
    264
    265                 try {
+   266   214x              if ($framing->kind === FramingKind::Chunked) {
+   267    16x                  while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
+   268    11x                      yield $bytes;
    269                         }
    270
+   271    14x                  return;
    272                     }
    273
+   274   198x              $remaining = $framing->length;
+   275   198x              $declared = $request->hasHeader('Content-Length');
    276
    277                     do {
+   278   198x                  $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';
    279
+   280   197x                  if ($bytes === '' && $remaining > 0) {
+   281     2x                      throw new RequestError($request, $declared
+   282     1x                          ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
+   283     2x                          : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
    284                         }
    285
+   286   197x                  $remaining -= strlen($bytes);
    287
+   288   197x                  if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
+   289    11x                      throw new RequestError($request, $declared
+   290     6x                          ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
+   291    11x                          : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
    292                         }
    293
+   294   189x                  if ($bytes !== '') {
+   295   110x                      yield $bytes;
    296                         }
+   297   187x              } while ($remaining > 0);
    298                 } finally {
+   299   214x              if ($position !== null) {
    300                         try {
+   301   186x                      $body->seek($position);
+   302     1x                  } catch (Throwable) {
    303                         }
    304                     }
    305                 }
    306             }
    307
    308             /**
    309              * @template T
    310              * @param Closure(): T $call
    311              * @return T
    312              */
+   313   216x      private static function fromBody(RequestInterface $request, Closure $call): mixed
    314             {
    315                 try {
+   316   216x              return $call();
+   317     5x          } catch (Throwable $error) {
+   318     5x              throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
    319                 }
    320             }
    321
    322             /** @param Closure(string): void $body */
+   323   206x      private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
    324             {
+   325   206x          switch ($framing->kind) {
+   326   206x              case FramingKind::None:
+   327    17x                  break;
    328
+   329   191x              case FramingKind::Length:
+   330   180x                  $remaining = $framing->length;
    331
+   332   180x                  while ($remaining > 0) {
+   333   148x                      if ($buffer === '') {
+   334     5x                          $buffer = $connection->read($deadline);
    335
+   336     5x                          if ($buffer === '') {
+   337     1x                              throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
    338                                 }
    339                             }
    340
+   341   148x                      $take = substr($buffer, 0, $remaining);
+   342   148x                      $body($take);
+   343   145x                      $remaining -= strlen($take);
+   344   145x                      $buffer = substr($buffer, strlen($take));
    345                         }
    346
+   347   176x                  break;
    348
+   349    13x              case FramingKind::Chunked:
+   350     9x                  $decoder = new ChunkedDecoder();
+   351     9x                  $body($decoder->feed($buffer));
    352
+   353     7x                  while (!$decoder->done()) {
+   354     3x                      $data = $connection->read($deadline);
    355
+   356     3x                      if ($data === '') {
+   357     1x                          throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
    358                             }
    359
+   360     2x                      $body($decoder->feed($data));
    361                         }
    362
+   363     6x                  $buffer = $decoder->rest();
    364
+   365     6x                  break;
    366
+   367     4x              case FramingKind::UntilClose:
+   368     4x                  $body($buffer);
+   369     3x                  $buffer = '';
    370
+   371     3x                  while (($data = $connection->read($deadline)) !== '') {
+   372     1x                      $body($data);
    373                         }
    374                 }
    375
+   376   198x          if ($buffer !== '') {
+   377     5x              $connection->reusable = false;
    378                 }
    379             }
    380
+   381   464x      private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    382             {
    383                 try {
+   384   464x              $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);
    385
+   386   463x              foreach ($head->headers as $name => $values) {
+   387   323x                  foreach ($values as $value) {
+   388   323x                      $response = $response->withAddedHeader($name, $value);
    389                         }
    390                     }
    391
+   392   463x              if ($decoded) {
+   393    13x                  $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
    394                     }
    395
+   396   463x              return $response->withBody($body);
+   397     1x          } catch (Throwable $error) {
+   398     1x              throw new ResponseError($request, $error->getMessage());
    399                 }
    400             }
    401         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
