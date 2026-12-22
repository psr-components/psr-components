[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Exchange.php`

# `packages/http-client/src/Internal/Exchange.php`

**100.0%** of lines covered: 175 of 175.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Exchange.php) at `41f6607`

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
+    45   621x      public function __construct(
     46                 private ResponseFactoryInterface $responseFactory,
     47                 private StreamFactoryInterface $streamFactory,
     48                 private bool $decompress,
     49                 private ?int $maxBodySize = null,
     50                 private ?int $maxCompressionRatio = null,
     51                 private array $credentials = [],
+    52   621x      ) {}
     53
+    54   566x      public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null, bool &$answered = false): ResponseInterface
     55             {
+    56   566x          $target ??= RequestWriter::target($request);
     57
+    58   566x          if ($connection->shared()) {
+    59   339x              return $this->stream($request, $target, $connection, $deadline, $answered);
     60                 }
     61
     62                 try {
+    63   230x              return $this->exchange($request, $target, $connection, $deadline);
+    64    58x          } catch (Failure $failure) {
+    65    24x              $connection->reusable = false;
     66
+    67    24x              throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
+    68    35x          } catch (Malformed $malformed) {
+    69    17x              $connection->reusable = false;
     70
+    71    17x              throw new ResponseError($request, $malformed->getMessage());
     72                 }
     73             }
     74
+    75   339x      private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline, bool &$answered): ResponseInterface
     76             {
+    77   339x          $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
+    78   339x          $decompress = $this->decompress && !$request->hasHeader('Range');
+    79   339x          $head = strtoupper($request->getMethod()) === 'HEAD';
+    80   339x          $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
+    81   339x          $chunks = self::chunks($request, RequestWriter::framing($request));
+    82   339x          $body = static function () use ($chunks): ?string {
+    83   338x              if (!$chunks->valid()) {
+    84   332x                  return null;
     85                     }
     86
+    87    75x              $chunk = $chunks->current();
+    88    75x              $chunks->next();
     89
+    90    74x              return $chunk;
+    91   339x          };
+    92   339x          $sinkFor = function (int $status, array $fields) use ($decode, &$answered): BodySink {
     93                     /** @var list<array{string, string}> $fields */
+    94   301x              $answered = true;
+    95   301x              $codings = [];
     96
+    97   301x              foreach ($fields as [$name, $value]) {
+    98   144x                  if ($name === 'content-encoding') {
+    99     2x                      $codings[] = $value;
    100                         }
    101                     }
    102
+   103   301x              return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null);
+   104   339x          };
    105
    106                 try {
+   107   339x              [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);
    108
+   109   291x              return $this->response($request, new ResponseHead($status, '', $connection->protocol, ...self::headers($fields)), $sink->finish(), $sink->decodes());
+   110   105x          } catch (Unprocessed $unprocessed) {
+   111    16x              throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
+   112    89x          } catch (Failure $failure) {
+   113    21x              $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());
    114
+   115    21x              throw $failure->stale ? new Retryable($error, false) : $error;
+   116    69x          } catch (Oversized $oversized) {
+   117     1x              throw new RequestError($request, $oversized->getMessage());
+   118    68x          } catch (Malformed|ProtocolError|Http3ProtocolError $error) {
+   119    59x              throw new ResponseError($request, $error->getMessage());
    120                 }
    121             }
    122
    123             /**
    124              * @param list<array{string, string}> $fields
    125              * @return array{array<string, list<string>>, array<string, string>}
    126              */
+   127   291x      private static function headers(array $fields): array
    128             {
+   129   291x          $headers = [];
+   130   291x          $names = [];
    131
+   132   291x          foreach ($fields as [$name, $value]) {
+   133   139x              $headers[$name][] = $value;
+   134   139x              $names[$name] = $name;
    135                 }
    136
+   137   291x          return [$headers, $names];
    138             }
    139
+   140   230x      private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    141             {
+   142   230x          $framing = RequestWriter::framing($request);
+   143   230x          $decompress = $this->decompress && !$request->hasHeader('Range');
+   144   230x          $chunks = self::chunks($request, $framing);
+   145   230x          $chunks->current();
+   146   221x          $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
+   147   221x          $buffer = '';
+   148   221x          $head = null;
    149
+   150   221x          if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
+   151     4x              $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);
    152
+   153     3x              if ($head instanceof ResponseHead && $head->status >= 200) {
+   154     1x                  $connection->reusable = false;
    155                     } else {
+   156     2x                  $head = null;
+   157     2x                  $this->writeBody($chunks, $framing, $connection, $deadline);
    158                     }
    159                 } else {
+   160   217x              $this->writeBody($chunks, $framing, $connection, $deadline);
    161                 }
    162
+   163   216x          $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
+   164   212x          $bodyFraming = Framing::forResponse($head, $request->getMethod());
+   165   211x          $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
+   166   194x              ? Decoder::for(implode(',', $head->header('Content-Encoding')))
+   167    20x              : null;
    168
+   169   211x          $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder);
+   170   209x          $this->readBody($bodyFraming, $connection, $buffer, $sink->push(...), $deadline);
+   171   201x          $body = $sink->finish();
    172
+   173   199x          $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
+   174   199x          $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];
    175
+   176   199x          if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
+   177    42x              $connection->reusable = false;
    178                 }
    179
+   180   199x          return $this->response($request, $head, $body, $decoder instanceof Decoder);
    181             }
    182
+   183     4x      private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    184             {
    185                 try {
+   186     4x              $head = $this->nextHead($connection, $buffer, $wait);
+   187     2x          } catch (Failure $failure) {
+   188     2x              if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
+   189     1x                  return null;
    190                     }
    191
+   192     1x              throw $failure;
    193                 }
    194
+   195     2x          return $head->status === 100 ? null : $head;
    196             }
    197
+   198   215x      private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    199             {
+   200   215x          while (true) {
+   201   215x              $head = $this->nextHead($connection, $buffer, $deadline);
    202
+   203   212x              if ($head->status === 101) {
+   204     1x                  throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
    205                     }
    206
+   207   211x              if ($head->status >= 200) {
+   208   211x                  return $head;
    209                     }
    210                 }
    211             }
    212
+   213   217x      private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    214             {
+   215   217x          while (true) {
+   216   217x              $head = ResponseParser::head($buffer);
    217
+   218   217x              if ($head instanceof ResponseHead) {
+   219   213x                  return $head;
    220                     }
    221
+   222   217x              $data = $connection->read($deadline);
    223
+   224   215x              if ($data === '') {
+   225    16x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
    226                     }
    227
+   228   214x              $buffer .= $data;
    229                 }
    230             }
    231
    232             /** @param Generator<int, string> $chunks */
+   233   219x      private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    234             {
    235                 try {
+   236   219x              if ($chunks->valid()) {
+   237   219x                  foreach ($chunks as $bytes) {
+   238    44x                      $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
    239                         }
    240                     }
+   241     4x          } catch (RequestError $error) {
+   242     3x              $connection->close();
    243
+   244     3x              throw $error;
    245                 }
    246
+   247   215x          if ($framing->kind === FramingKind::Chunked) {
+   248     7x              $connection->write(RequestWriter::lastChunk(), $deadline);
    249                 }
    250             }
    251
    252             /** @return Generator<int, string> */
+   253   565x      private static function chunks(RequestInterface $request, Framing $framing): Generator
    254             {
+   255   565x          if ($framing->kind === FramingKind::None) {
+   256   358x              return;
    257                 }
    258
+   259   216x          $body = $request->getBody();
+   260   216x          $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);
    261
+   262   215x          if ($position !== null) {
+   263   187x              self::fromBody($request, static fn() => $body->rewind());
    264                 }
    265
    266                 try {
+   267   214x              if ($framing->kind === FramingKind::Chunked) {
+   268    16x                  while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
+   269    11x                      yield $bytes;
    270                         }
    271
+   272    14x                  return;
    273                     }
    274
+   275   198x              $remaining = $framing->length;
+   276   198x              $declared = $request->hasHeader('Content-Length');
    277
    278                     do {
+   279   198x                  $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';
    280
+   281   197x                  if ($bytes === '' && $remaining > 0) {
+   282     2x                      throw new RequestError($request, $declared
+   283     1x                          ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
+   284     2x                          : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
    285                         }
    286
+   287   197x                  $remaining -= strlen($bytes);
    288
+   289   197x                  if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
+   290    11x                      throw new RequestError($request, $declared
+   291     6x                          ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
+   292    11x                          : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
    293                         }
    294
+   295   189x                  if ($bytes !== '') {
+   296   110x                      yield $bytes;
    297                         }
+   298   187x              } while ($remaining > 0);
    299                 } finally {
+   300   214x              if ($position !== null) {
    301                         try {
+   302   186x                      $body->seek($position);
+   303     1x                  } catch (Throwable) {
    304                         }
    305                     }
    306                 }
    307             }
    308
    309             /**
    310              * @template T
    311              * @param Closure(): T $call
    312              * @return T
    313              */
+   314   216x      private static function fromBody(RequestInterface $request, Closure $call): mixed
    315             {
    316                 try {
+   317   216x              return $call();
+   318     5x          } catch (Throwable $error) {
+   319     5x              throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
    320                 }
    321             }
    322
    323             /** @param Closure(string): void $body */
+   324   209x      private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
    325             {
+   326   209x          switch ($framing->kind) {
+   327   209x              case FramingKind::None:
+   328    17x                  break;
    329
+   330   194x              case FramingKind::Length:
+   331   183x                  $remaining = $framing->length;
    332
+   333   183x                  while ($remaining > 0) {
+   334   151x                      if ($buffer === '') {
+   335     4x                          $buffer = $connection->read($deadline);
    336
+   337     4x                          if ($buffer === '') {
+   338     1x                              throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
    339                                 }
    340                             }
    341
+   342   151x                      $take = substr($buffer, 0, $remaining);
+   343   151x                      $body($take);
+   344   148x                      $remaining -= strlen($take);
+   345   148x                      $buffer = substr($buffer, strlen($take));
    346                         }
    347
+   348   179x                  break;
    349
+   350    13x              case FramingKind::Chunked:
+   351     9x                  $decoder = new ChunkedDecoder();
+   352     9x                  $body($decoder->feed($buffer));
    353
+   354     7x                  while (!$decoder->done()) {
+   355     3x                      $data = $connection->read($deadline);
    356
+   357     3x                      if ($data === '') {
+   358     1x                          throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
    359                             }
    360
+   361     2x                      $body($decoder->feed($data));
    362                         }
    363
+   364     6x                  $buffer = $decoder->rest();
    365
+   366     6x                  break;
    367
+   368     4x              case FramingKind::UntilClose:
+   369     4x                  $body($buffer);
+   370     3x                  $buffer = '';
    371
+   372     3x                  while (($data = $connection->read($deadline)) !== '') {
+   373     1x                      $body($data);
    374                         }
    375                 }
    376
+   377   201x          if ($buffer !== '') {
+   378     5x              $connection->reusable = false;
    379                 }
    380             }
    381
+   382   487x      private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    383             {
    384                 try {
+   385   487x              $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);
    386
+   387   486x              foreach ($head->headers as $name => $values) {
+   388   334x                  foreach ($values as $value) {
+   389   334x                      $response = $response->withAddedHeader($name, $value);
    390                         }
    391                     }
    392
+   393   486x              if ($decoded) {
+   394    13x                  $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
    395                     }
    396
+   397   486x              return $response->withBody($body);
+   398     1x          } catch (Throwable $error) {
+   399     1x              throw new ResponseError($request, $error->getMessage());
    400                 }
    401             }
    402         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
