[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Exchange.php`

# `packages/http-client/src/Internal/Exchange.php`

**100.0%** of lines covered: 172 of 172.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Exchange.php) at `dafbbc2`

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
     17         use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
     18         use PsrComponents\Http\Client\Internal\Http1\Framing;
     19         use PsrComponents\Http\Client\Internal\Http1\FramingKind;
     20         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     21         use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
     22         use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
     23         use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
     24         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     25         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     26         use PsrComponents\Http\Client\Internal\Http2\RequestFields;
     27         use PsrComponents\Http\Client\Internal\Http2\Session;
     28         use PsrComponents\Http\Client\Internal\Http2\Unprocessed;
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
+    45   480x      public function __construct(
     46                 private ResponseFactoryInterface $responseFactory,
     47                 private StreamFactoryInterface $streamFactory,
     48                 private bool $decompress,
     49                 private ?int $maxBodySize = null,
     50                 private ?int $maxCompressionRatio = null,
     51                 private array $credentials = [],
+    52   480x      ) {}
     53
+    54   439x      public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null): ResponseInterface
     55             {
+    56   439x          $target ??= RequestWriter::target($request);
     57
+    58   439x          if ($connection->protocol === '2') {
+    59   212x              return $this->stream($request, $target, $connection, $deadline);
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
+    75   212x      private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
     76             {
+    77   212x          $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
+    78   212x          $decompress = $this->decompress && !$request->hasHeader('Range');
+    79   212x          $head = strtoupper($request->getMethod()) === 'HEAD';
+    80   212x          $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
+    81   212x          $chunks = self::chunks($request, RequestWriter::framing($request));
+    82   212x          $body = static function () use ($chunks): ?string {
+    83   212x              if (!$chunks->valid()) {
+    84   206x                  return null;
     85                     }
     86
+    87    46x              $chunk = $chunks->current();
+    88    46x              $chunks->next();
     89
+    90    45x              return $chunk;
+    91   212x          };
+    92   212x          $sinkFor = function (int $status, array $fields) use ($decode): BodySink {
     93                     /** @var list<array{string, string}> $fields */
+    94   179x              $codings = [];
     95
+    96   179x              foreach ($fields as [$name, $value]) {
+    97    69x                  if ($name === 'content-encoding') {
+    98     2x                      $codings[] = $value;
     99                         }
    100                     }
    101
+   102   179x              return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null);
+   103   212x          };
    104
    105                 try {
+   106   212x              [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);
    107
+   108   172x              return $this->response($request, new ResponseHead($status, '', '2', ...self::headers($fields)), $sink->finish(), $sink->decodes());
+   109    84x          } catch (Unprocessed $unprocessed) {
+   110    14x              throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
+   111    70x          } catch (Failure $failure) {
+   112    11x              $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());
    113
+   114    11x              throw $failure->stale ? new Retryable($error, false) : $error;
+   115    60x          } catch (Malformed|ProtocolError $error) {
+   116    52x              throw new ResponseError($request, $error->getMessage());
    117                 }
    118             }
    119
    120             /**
    121              * @param list<array{string, string}> $fields
    122              * @return array{array<string, list<string>>, array<string, string>}
    123              */
+   124   172x      private static function headers(array $fields): array
    125             {
+   126   172x          $headers = [];
+   127   172x          $names = [];
    128
+   129   172x          foreach ($fields as [$name, $value]) {
+   130    67x              $headers[$name][] = $value;
+   131    67x              $names[$name] = $name;
    132                 }
    133
+   134   172x          return [$headers, $names];
    135             }
    136
+   137   227x      private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    138             {
+   139   227x          $framing = RequestWriter::framing($request);
+   140   227x          $decompress = $this->decompress && !$request->hasHeader('Range');
+   141   227x          $chunks = self::chunks($request, $framing);
+   142   227x          $chunks->current();
+   143   218x          $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
+   144   218x          $buffer = '';
+   145   218x          $head = null;
    146
+   147   218x          if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
+   148     4x              $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);
    149
+   150     3x              if ($head instanceof ResponseHead && $head->status >= 200) {
+   151     1x                  $connection->reusable = false;
    152                     } else {
+   153     2x                  $head = null;
+   154     2x                  $this->writeBody($chunks, $framing, $connection, $deadline);
    155                     }
    156                 } else {
+   157   214x              $this->writeBody($chunks, $framing, $connection, $deadline);
    158                 }
    159
+   160   213x          $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
+   161   209x          $bodyFraming = Framing::forResponse($head, $request->getMethod());
+   162   208x          $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
+   163   191x              ? Decoder::for(implode(',', $head->header('Content-Encoding')))
+   164    20x              : null;
    165
+   166   208x          $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder);
+   167   206x          $this->readBody($bodyFraming, $connection, $buffer, $sink->push(...), $deadline);
+   168   198x          $body = $sink->finish();
    169
+   170   196x          $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
+   171   196x          $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];
    172
+   173   196x          if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
+   174    41x              $connection->reusable = false;
    175                 }
    176
+   177   196x          return $this->response($request, $head, $body, $decoder instanceof Decoder);
    178             }
    179
+   180     4x      private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    181             {
    182                 try {
+   183     4x              $head = $this->nextHead($connection, $buffer, $wait);
+   184     2x          } catch (Failure $failure) {
+   185     2x              if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
+   186     1x                  return null;
    187                     }
    188
+   189     1x              throw $failure;
    190                 }
    191
+   192     2x          return $head->status === 100 ? null : $head;
    193             }
    194
+   195   212x      private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    196             {
+   197   212x          while (true) {
+   198   212x              $head = $this->nextHead($connection, $buffer, $deadline);
    199
+   200   209x              if ($head->status === 101) {
+   201     1x                  throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
    202                     }
    203
+   204   208x              if ($head->status >= 200) {
+   205   208x                  return $head;
    206                     }
    207                 }
    208             }
    209
+   210   214x      private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    211             {
+   212   214x          while (true) {
+   213   214x              $head = ResponseParser::head($buffer);
    214
+   215   214x              if ($head instanceof ResponseHead) {
+   216   210x                  return $head;
    217                     }
    218
+   219   214x              $data = $connection->read($deadline);
    220
+   221   212x              if ($data === '') {
+   222    15x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
    223                     }
    224
+   225   211x              $buffer .= $data;
    226                 }
    227             }
    228
    229             /** @param Generator<int, string> $chunks */
+   230   216x      private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    231             {
    232                 try {
+   233   216x              if ($chunks->valid()) {
+   234   216x                  foreach ($chunks as $bytes) {
+   235    44x                      $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
    236                         }
    237                     }
+   238     4x          } catch (RequestError $error) {
+   239     3x              $connection->close();
    240
+   241     3x              throw $error;
    242                 }
    243
+   244   212x          if ($framing->kind === FramingKind::Chunked) {
+   245     7x              $connection->write(RequestWriter::lastChunk(), $deadline);
    246                 }
    247             }
    248
    249             /** @return Generator<int, string> */
+   250   439x      private static function chunks(RequestInterface $request, Framing $framing): Generator
    251             {
+   252   439x          if ($framing->kind === FramingKind::None) {
+   253   286x              return;
    254                 }
    255
+   256   161x          $body = $request->getBody();
+   257   161x          $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);
    258
+   259   160x          if ($position !== null) {
+   260   132x              self::fromBody($request, static fn() => $body->rewind());
    261                 }
    262
    263                 try {
+   264   159x              if ($framing->kind === FramingKind::Chunked) {
+   265    16x                  while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
+   266    11x                      yield $bytes;
    267                         }
    268
+   269    14x                  return;
    270                     }
    271
+   272   143x              $remaining = $framing->length;
+   273   143x              $declared = $request->hasHeader('Content-Length');
    274
    275                     do {
+   276   143x                  $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';
    277
+   278   142x                  if ($bytes === '' && $remaining > 0) {
+   279     2x                      throw new RequestError($request, $declared
+   280     1x                          ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
+   281     2x                          : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
    282                         }
    283
+   284   142x                  $remaining -= strlen($bytes);
    285
+   286   142x                  if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
+   287    11x                      throw new RequestError($request, $declared
+   288     6x                          ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
+   289    11x                          : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
    290                         }
    291
+   292   134x                  if ($bytes !== '') {
+   293    81x                      yield $bytes;
    294                         }
+   295   132x              } while ($remaining > 0);
    296                 } finally {
+   297   159x              if ($position !== null) {
    298                         try {
+   299   131x                      $body->seek($position);
+   300     1x                  } catch (Throwable) {
    301                         }
    302                     }
    303                 }
    304             }
    305
    306             /**
    307              * @template T
    308              * @param Closure(): T $call
    309              * @return T
    310              */
+   311   161x      private static function fromBody(RequestInterface $request, Closure $call): mixed
    312             {
    313                 try {
+   314   161x              return $call();
+   315     5x          } catch (Throwable $error) {
+   316     5x              throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
    317                 }
    318             }
    319
    320             /** @param Closure(string): void $body */
+   321   206x      private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
    322             {
+   323   206x          switch ($framing->kind) {
+   324   206x              case FramingKind::None:
+   325    17x                  break;
    326
+   327   191x              case FramingKind::Length:
+   328   180x                  $remaining = $framing->length;
    329
+   330   180x                  while ($remaining > 0) {
+   331   148x                      if ($buffer === '') {
+   332     4x                          $buffer = $connection->read($deadline);
    333
+   334     4x                          if ($buffer === '') {
+   335     1x                              throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
    336                                 }
    337                             }
    338
+   339   148x                      $take = substr($buffer, 0, $remaining);
+   340   148x                      $body($take);
+   341   145x                      $remaining -= strlen($take);
+   342   145x                      $buffer = substr($buffer, strlen($take));
    343                         }
    344
+   345   176x                  break;
    346
+   347    13x              case FramingKind::Chunked:
+   348     9x                  $decoder = new ChunkedDecoder();
+   349     9x                  $body($decoder->feed($buffer));
    350
+   351     7x                  while (!$decoder->done()) {
+   352     3x                      $data = $connection->read($deadline);
    353
+   354     3x                      if ($data === '') {
+   355     1x                          throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
    356                             }
    357
+   358     2x                      $body($decoder->feed($data));
    359                         }
    360
+   361     6x                  $buffer = $decoder->rest();
    362
+   363     6x                  break;
    364
+   365     4x              case FramingKind::UntilClose:
+   366     4x                  $body($buffer);
+   367     3x                  $buffer = '';
    368
+   369     3x                  while (($data = $connection->read($deadline)) !== '') {
+   370     1x                      $body($data);
    371                         }
    372                 }
    373
+   374   198x          if ($buffer !== '') {
+   375     5x              $connection->reusable = false;
    376                 }
    377             }
    378
+   379   367x      private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    380             {
    381                 try {
+   382   367x              $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);
    383
+   384   366x              foreach ($head->headers as $name => $values) {
+   385   260x                  foreach ($values as $value) {
+   386   260x                      $response = $response->withAddedHeader($name, $value);
    387                         }
    388                     }
    389
+   390   366x              if ($decoded) {
+   391    13x                  $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
    392                     }
    393
+   394   366x              return $response->withBody($body);
+   395     1x          } catch (Throwable $error) {
+   396     1x              throw new ResponseError($request, $error->getMessage());
    397                 }
    398             }
    399         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
