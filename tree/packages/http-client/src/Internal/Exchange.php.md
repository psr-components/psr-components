[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Exchange.php`

# `packages/http-client/src/Internal/Exchange.php`

**100.0%** of lines covered: 175 of 175.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Exchange.php) at `715b950`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |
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
      9         use InvalidArgumentException;
     10         use Psr\Http\Message\RequestInterface;
     11         use Psr\Http\Message\ResponseFactoryInterface;
     12         use Psr\Http\Message\ResponseInterface;
     13         use Psr\Http\Message\StreamFactoryInterface;
     14         use Psr\Http\Message\StreamInterface;
     15         use PsrComponents\Http\Client\Exceptions\NetworkError;
     16         use PsrComponents\Http\Client\Exceptions\RequestError;
     17         use PsrComponents\Http\Client\Exceptions\ResponseError;
     18         use PsrComponents\Http\Client\Internal\Fields\RequestFields;
     19         use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
     20         use PsrComponents\Http\Client\Internal\Http1\Framing;
     21         use PsrComponents\Http\Client\Internal\Http1\FramingKind;
     22         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     23         use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
     24         use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
     25         use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
     26         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     27         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     28         use PsrComponents\Http\Client\Internal\Http2\Session;
     29         use PsrComponents\Http\Client\Internal\Http3\ProtocolError as Http3ProtocolError;
     30         use PsrComponents\Http\Client\Internal\Io\Connection;
     31         use PsrComponents\Http\Client\Internal\Io\Deadline;
     32         use PsrComponents\Http\Client\Internal\Io\Failure;
     33         use PsrComponents\Http\Client\NetworkFailure;
     34         use Throwable;
     35
     36         /**
     37          * @internal
     38          */
     39         final readonly class Exchange
     40         {
     41             private const int CHUNK = 65_536;
     42
     43             /**
     44              * @param list<string> $credentials
     45              */
+    46   636x      public function __construct(
     47                 private ResponseFactoryInterface $responseFactory,
     48                 private StreamFactoryInterface $streamFactory,
     49                 private bool $decompress,
     50                 private ?int $maxBodySize = null,
     51                 private ?int $maxCompressionRatio = null,
     52                 private array $credentials = [],
+    53   636x      ) {}
     54
+    55   580x      public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null, bool &$answered = false): ResponseInterface
     56             {
+    57   580x          $target ??= RequestWriter::target($request);
     58
+    59   580x          if ($connection->shared()) {
+    60   351x              return $this->stream($request, $target, $connection, $deadline, $answered);
     61                 }
     62
     63                 try {
+    64   232x              return $this->exchange($request, $target, $connection, $deadline);
+    65    59x          } catch (Failure $failure) {
+    66    24x              $connection->reusable = false;
     67
+    68    24x              throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
+    69    36x          } catch (Malformed $malformed) {
+    70    17x              $connection->reusable = false;
     71
+    72    17x              throw new ResponseError($request, $malformed->getMessage());
     73                 }
     74             }
     75
+    76   351x      private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline, bool &$answered): ResponseInterface
     77             {
+    78   351x          $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
+    79   351x          $decompress = $this->decompress && !$request->hasHeader('Range');
+    80   351x          $head = strtoupper($request->getMethod()) === 'HEAD';
+    81   351x          $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
+    82   351x          $chunks = self::chunks($request, RequestWriter::framing($request));
+    83   351x          $body = static function () use ($chunks): ?string {
+    84   350x              if (!$chunks->valid()) {
+    85   344x                  return null;
     86                     }
     87
+    88    82x              $chunk = $chunks->current();
+    89    82x              $chunks->next();
     90
+    91    81x              return $chunk;
+    92   351x          };
+    93   351x          $sinkFor = function (int $status, array $fields) use ($decode, &$answered): BodySink {
     94                     /** @var list<array{string, string}> $fields */
+    95   311x              $answered = true;
+    96   311x              $codings = [];
     97
+    98   311x              foreach ($fields as [$name, $value]) {
+    99   148x                  if ($name === 'content-encoding') {
+   100     2x                      $codings[] = $value;
    101                         }
    102                     }
    103
+   104   311x              return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null);
+   105   351x          };
    106
    107                 try {
+   108   351x              [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);
    109
+   110   299x              return $this->response($request, new ResponseHead($status, '', $connection->protocol, ...self::headers($fields)), $sink->finish(), $sink->decodes());
+   111   111x          } catch (Unprocessed $unprocessed) {
+   112    17x              throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
+   113    94x          } catch (Failure $failure) {
+   114    26x              $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());
    115
+   116    26x              throw $failure->stale ? new Retryable($error, false) : $error;
+   117    69x          } catch (Oversized $oversized) {
+   118     1x              throw new RequestError($request, $oversized->getMessage());
+   119    68x          } catch (Malformed|ProtocolError|Http3ProtocolError $error) {
+   120    59x              throw new ResponseError($request, $error->getMessage());
    121                 }
    122             }
    123
    124             /**
    125              * @param list<array{string, string}> $fields
    126              * @return array{array<int|string, list<string>>, array<string, string>}
    127              */
+   128   299x      private static function headers(array $fields): array
    129             {
+   130   299x          $headers = [];
+   131   299x          $names = [];
    132
+   133   299x          foreach ($fields as [$name, $value]) {
+   134   143x              $headers[$name][] = $value;
+   135   143x              $names[$name] = $name;
    136                 }
    137
+   138   299x          return [$headers, $names];
    139             }
    140
+   141   232x      private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    142             {
+   143   232x          $framing = RequestWriter::framing($request);
+   144   232x          $decompress = $this->decompress && !$request->hasHeader('Range');
+   145   232x          $chunks = self::chunks($request, $framing);
+   146   232x          $chunks->current();
+   147   223x          $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
+   148   223x          $buffer = '';
+   149   223x          $head = null;
    150
+   151   223x          if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
+   152     4x              $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);
    153
+   154     3x              if ($head instanceof ResponseHead && $head->status >= 200) {
+   155     1x                  $connection->reusable = false;
    156                     } else {
+   157     2x                  $head = null;
+   158     2x                  $this->writeBody($chunks, $framing, $connection, $deadline);
    159                     }
    160                 } else {
+   161   219x              $this->writeBody($chunks, $framing, $connection, $deadline);
    162                 }
    163
+   164   218x          $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
+   165   214x          $bodyFraming = Framing::forResponse($head, $request->getMethod());
+   166   213x          $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
+   167   196x              ? Decoder::for(implode(',', $head->header('Content-Encoding')))
+   168    20x              : null;
    169
+   170   213x          $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder);
+   171   211x          $this->readBody($bodyFraming, $connection, $buffer, $sink->push(...), $deadline);
+   172   203x          $body = $sink->finish();
    173
+   174   201x          $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
+   175   201x          $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];
    176
+   177   201x          if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
+   178    42x              $connection->reusable = false;
    179                 }
    180
+   181   201x          return $this->response($request, $head, $body, $decoder instanceof Decoder);
    182             }
    183
+   184     4x      private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    185             {
    186                 try {
+   187     4x              $head = $this->nextHead($connection, $buffer, $wait);
+   188     2x          } catch (Failure $failure) {
+   189     2x              if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
+   190     1x                  return null;
    191                     }
    192
+   193     1x              throw $failure;
    194                 }
    195
+   196     2x          return $head->status === 100 ? null : $head;
    197             }
    198
+   199   217x      private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    200             {
+   201   217x          while (true) {
+   202   217x              $head = $this->nextHead($connection, $buffer, $deadline);
    203
+   204   214x              if ($head->status === 101) {
+   205     1x                  throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
    206                     }
    207
+   208   213x              if ($head->status >= 200) {
+   209   213x                  return $head;
    210                     }
    211                 }
    212             }
    213
+   214   219x      private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    215             {
+   216   219x          while (true) {
+   217   219x              $head = ResponseParser::head($buffer);
    218
+   219   219x              if ($head instanceof ResponseHead) {
+   220   215x                  return $head;
    221                     }
    222
+   223   219x              $data = $connection->read($deadline);
    224
+   225   217x              if ($data === '') {
+   226    16x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
    227                     }
    228
+   229   216x              $buffer .= $data;
    230                 }
    231             }
    232
    233             /** @param Generator<int, string> $chunks */
+   234   221x      private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    235             {
    236                 try {
+   237   221x              if ($chunks->valid()) {
+   238   221x                  foreach ($chunks as $bytes) {
+   239    44x                      $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
    240                         }
    241                     }
+   242     4x          } catch (RequestError $error) {
+   243     3x              $connection->close();
    244
+   245     3x              throw $error;
    246                 }
    247
+   248   217x          if ($framing->kind === FramingKind::Chunked) {
+   249     7x              $connection->write(RequestWriter::lastChunk(), $deadline);
    250                 }
    251             }
    252
    253             /** @return Generator<int, string> */
+   254   579x      private static function chunks(RequestInterface $request, Framing $framing): Generator
    255             {
+   256   579x          if ($framing->kind === FramingKind::None) {
+   257   367x              return;
    258                 }
    259
+   260   223x          $body = $request->getBody();
+   261   223x          $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);
    262
+   263   222x          if ($position !== null) {
+   264   194x              self::fromBody($request, static fn() => $body->rewind());
    265                 }
    266
    267                 try {
+   268   221x              if ($framing->kind === FramingKind::Chunked) {
+   269    16x                  while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
+   270    11x                      yield $bytes;
    271                         }
    272
+   273    14x                  return;
    274                     }
    275
+   276   205x              $remaining = $framing->length;
+   277   205x              $declared = $request->hasHeader('Content-Length');
    278
    279                     do {
+   280   205x                  $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';
    281
+   282   204x                  if ($bytes === '' && $remaining > 0) {
+   283     2x                      throw new RequestError($request, $declared
+   284     1x                          ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
+   285     2x                          : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
    286                         }
    287
+   288   204x                  $remaining -= strlen($bytes);
    289
+   290   204x                  if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
+   291    11x                      throw new RequestError($request, $declared
+   292     6x                          ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
+   293    11x                          : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
    294                         }
    295
+   296   196x                  if ($bytes !== '') {
+   297   117x                      yield $bytes;
    298                         }
+   299   194x              } while ($remaining > 0);
    300                 } finally {
+   301   221x              if ($position !== null) {
    302                         try {
+   303   193x                      $body->seek($position);
+   304     1x                  } catch (Throwable) {
    305                         }
    306                     }
    307                 }
    308             }
    309
    310             /**
    311              * @template T
    312              * @param Closure(): T $call
    313              * @return T
    314              */
+   315   223x      private static function fromBody(RequestInterface $request, Closure $call): mixed
    316             {
    317                 try {
+   318   223x              return $call();
+   319     5x          } catch (Throwable $error) {
+   320     5x              throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
    321                 }
    322             }
    323
    324             /** @param Closure(string): void $body */
+   325   211x      private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
    326             {
+   327   211x          switch ($framing->kind) {
+   328   211x              case FramingKind::None:
+   329    17x                  break;
    330
+   331   196x              case FramingKind::Length:
+   332   185x                  $remaining = $framing->length;
    333
+   334   185x                  while ($remaining > 0) {
+   335   152x                      if ($buffer === '') {
+   336     4x                          $buffer = $connection->read($deadline);
    337
+   338     4x                          if ($buffer === '') {
+   339     1x                              throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
    340                                 }
    341                             }
    342
+   343   152x                      $take = substr($buffer, 0, $remaining);
+   344   152x                      $body($take);
+   345   149x                      $remaining -= strlen($take);
+   346   149x                      $buffer = substr($buffer, strlen($take));
    347                         }
    348
+   349   181x                  break;
    350
+   351    13x              case FramingKind::Chunked:
+   352     9x                  $decoder = new ChunkedDecoder();
+   353     9x                  $body($decoder->feed($buffer));
    354
+   355     7x                  while (!$decoder->done()) {
+   356     3x                      $data = $connection->read($deadline);
    357
+   358     3x                      if ($data === '') {
+   359     1x                          throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
    360                             }
    361
+   362     2x                      $body($decoder->feed($data));
    363                         }
    364
+   365     6x                  $buffer = $decoder->rest();
    366
+   367     6x                  break;
    368
+   369     4x              case FramingKind::UntilClose:
+   370     4x                  $body($buffer);
+   371     3x                  $buffer = '';
    372
+   373     3x                  while (($data = $connection->read($deadline)) !== '') {
+   374     1x                      $body($data);
    375                         }
    376                 }
    377
+   378   203x          if ($buffer !== '') {
+   379     5x              $connection->reusable = false;
    380                 }
    381             }
    382
+   383   497x      private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    384             {
    385                 try {
+   386   497x              $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);
    387
+   388   495x              foreach ($head->headers as $name => $values) {
+   389   339x                  foreach ($values as $value) {
+   390   339x                      $response = $response->withAddedHeader((string) $name, $value);
    391                         }
    392                     }
    393
+   394   495x              if ($decoded) {
+   395    13x                  $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
    396                     }
    397
+   398   495x              return $response->withBody($body);
+   399     2x          } catch (InvalidArgumentException $error) {
+   400     1x              throw new ResponseError($request, $error->getMessage());
    401                 }
    402             }
    403         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
