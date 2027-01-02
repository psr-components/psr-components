[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Exchange.php`

# `packages/http-client/src/Internal/Exchange.php`

**100.0%** of lines covered: 185 of 185.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Exchange.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
| 2026-12-26 | no change | 100.0% | [#96 fix\(http-client\): resend a lost STOP\_SENDING and report factory and body sink failures precisely](https://github.com/psr-components/psr-components/pull/96) |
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
      8         use Error;
      9         use Exception;
     10         use Generator;
     11         use Psr\Http\Message\RequestInterface;
     12         use Psr\Http\Message\ResponseFactoryInterface;
     13         use Psr\Http\Message\ResponseInterface;
     14         use Psr\Http\Message\StreamFactoryInterface;
     15         use Psr\Http\Message\StreamInterface;
     16         use PsrComponents\Async\Exceptions\Cancelled;
     17         use PsrComponents\Http\Client\Exceptions\NetworkError;
     18         use PsrComponents\Http\Client\Exceptions\RequestError;
     19         use PsrComponents\Http\Client\Exceptions\ResponseError;
     20         use PsrComponents\Http\Client\Internal\Fields\RequestFields;
     21         use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
     22         use PsrComponents\Http\Client\Internal\Http1\Framing;
     23         use PsrComponents\Http\Client\Internal\Http1\FramingKind;
     24         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     25         use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
     26         use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
     27         use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
     28         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     29         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     30         use PsrComponents\Http\Client\Internal\Http2\Session;
     31         use PsrComponents\Http\Client\Internal\Http3\ProtocolError as Http3ProtocolError;
     32         use PsrComponents\Http\Client\Internal\Io\Budget;
     33         use PsrComponents\Http\Client\Internal\Io\Connection;
     34         use PsrComponents\Http\Client\Internal\Io\Deadline;
     35         use PsrComponents\Http\Client\Internal\Io\Failure;
     36         use PsrComponents\Http\Client\NetworkFailure;
     37         use Throwable;
     38
     39         /**
     40          * @internal
     41          */
     42         final readonly class Exchange
     43         {
     44             private const int CHUNK = 65_536;
     45
     46             /**
     47              * @param list<string> $credentials
     48              */
+    49   714x      public function __construct(
     50                 private ResponseFactoryInterface $responseFactory,
     51                 private StreamFactoryInterface $streamFactory,
     52                 private bool $decompress,
     53                 private ?int $maxBodySize = null,
     54                 private ?int $maxCompressionRatio = null,
     55                 private array $credentials = [],
+    56   714x      ) {}
     57
+    58   646x      public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null, bool &$answered = false): ResponseInterface
     59             {
+    60   646x          $target ??= RequestWriter::target($request);
     61
+    62   646x          if ($connection->shared()) {
+    63   378x              return $this->stream($request, $target, $connection, $deadline, $answered);
     64                 }
     65
     66                 try {
+    67   271x              return $this->exchange($request, $target, $connection, $deadline);
+    68    79x          } catch (Failure $failure) {
+    69    27x              $connection->reusable = false;
     70
+    71    27x              throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
+    72    53x          } catch (Malformed $malformed) {
+    73    21x              $connection->reusable = false;
     74
+    75    21x              throw self::unreadable($request, $malformed);
     76                 }
     77             }
     78
+    79   378x      private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline, bool &$answered): ResponseInterface
     80             {
+    81   378x          $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
+    82   378x          $decompress = $this->decompress && !$request->hasHeader('Range');
+    83   378x          $head = strtoupper($request->getMethod()) === 'HEAD';
+    84   378x          $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
+    85   378x          $chunks = self::chunks($request, RequestWriter::framing($request));
+    86   378x          $body = static function () use ($chunks): ?string {
+    87   377x              if (!$chunks->valid()) {
+    88   371x                  return null;
     89                     }
     90
+    91    83x              $chunk = $chunks->current();
+    92    83x              $chunks->next();
     93
+    94    82x              return $chunk;
+    95   378x          };
+    96   378x          $sinkFor = function (int $status, array $fields) use ($decode, $connection, &$answered): BodySink {
     97                     /** @var list<array{string, string}> $fields */
+    98   337x              $answered = true;
+    99   337x              $codings = [];
    100
+   101   337x              foreach ($fields as [$name, $value]) {
+   102   166x                  if ($name === 'content-encoding') {
+   103     6x                      $codings[] = $value;
    104                         }
    105                     }
    106
+   107   337x              $decoder = $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null;
    108
+   109   337x              return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder, $decoder instanceof Decoder || $connection->protocol === '3' ? $connection->budget : null);
+   110   378x          };
    111
    112                 try {
+   113   378x              [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);
    114
+   115   319x              return $this->response($request, new ResponseHead($status, '', $connection->protocol, ...self::headers($fields)), $sink->finish(), $sink->decodes());
+   116   119x          } catch (Unprocessed $unprocessed) {
+   117    17x              throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
+   118   102x          } catch (Failure $failure) {
+   119    29x              $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());
    120
+   121    29x              throw $failure->stale ? new Retryable($error, false) : $error;
+   122    74x          } catch (Oversized $oversized) {
+   123     1x              throw new RequestError($request, $oversized->getMessage());
+   124    73x          } catch (Malformed|ProtocolError|Http3ProtocolError $error) {
+   125    62x              throw self::unreadable($request, $error);
    126                 }
    127             }
    128
+   129    83x      private static function unreadable(RequestInterface $request, Malformed|ProtocolError|Http3ProtocolError $error): Error|ResponseError
    130             {
+   131    83x          $cause = $error->getPrevious();
    132
+   133    83x          return $cause instanceof Error ? $cause : new ResponseError($request, $error->getMessage(), $cause);
    134             }
    135
    136             /**
    137              * @param list<array{string, string}> $fields
    138              * @return array{array<int|string, list<string>>, array<string, string>}
    139              */
+   140   319x      private static function headers(array $fields): array
    141             {
+   142   319x          $headers = [];
+   143   319x          $names = [];
    144
+   145   319x          foreach ($fields as [$name, $value]) {
+   146   160x              $headers[$name][] = $value;
+   147   160x              $names[$name] = $name;
    148                 }
    149
+   150   319x          return [$headers, $names];
    151             }
    152
+   153   271x      private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    154             {
+   155   271x          $framing = RequestWriter::framing($request);
+   156   271x          $decompress = $this->decompress && !$request->hasHeader('Range');
+   157   271x          $chunks = self::chunks($request, $framing);
+   158   271x          $chunks->current();
+   159   260x          $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
+   160   257x          $buffer = '';
+   161   257x          $head = null;
    162
+   163   257x          if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
+   164     4x              $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);
    165
+   166     3x              if ($head instanceof ResponseHead && $head->status >= 200) {
+   167     1x                  $connection->reusable = false;
    168                     } else {
+   169     2x                  $head = null;
+   170     2x                  $this->writeBody($chunks, $framing, $connection, $deadline);
    171                     }
    172                 } else {
+   173   253x              $this->writeBody($chunks, $framing, $connection, $deadline);
    174                 }
    175
+   176   252x          $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
+   177   246x          $bodyFraming = Framing::forResponse($head, $request->getMethod());
+   178   245x          $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
+   179   228x              ? Decoder::for(implode(',', $head->header('Content-Encoding')))
+   180    20x              : null;
    181
+   182   245x          $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder, $decoder instanceof Decoder ? $connection->budget : null);
+   183   243x          $this->readBody($bodyFraming, $connection, $buffer, $decoder instanceof Decoder ? self::storing($sink, $connection->budget) : $sink->push(...), $deadline);
+   184   231x          $body = $sink->finish();
    185
+   186   227x          $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
+   187   227x          $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];
    188
+   189   227x          if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
+   190    42x              $connection->reusable = false;
    191                 }
    192
+   193   227x          return $this->response($request, $head, $body, $decoder instanceof Decoder);
    194             }
    195
+   196     4x      private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    197             {
    198                 try {
+   199     4x              $head = $this->nextHead($connection, $buffer, $wait);
+   200     2x          } catch (Failure $failure) {
+   201     2x              if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
+   202     1x                  return null;
    203                     }
    204
+   205     1x              throw $failure;
    206                 }
    207
+   208     2x          return $head->status === 100 ? null : $head;
    209             }
    210
+   211   251x      private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    212             {
+   213   251x          while (true) {
+   214   251x              $head = $this->nextHead($connection, $buffer, $deadline);
    215
+   216   246x              if ($head->status === 101) {
+   217     1x                  throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
    218                     }
    219
+   220   245x              if ($head->status >= 200) {
+   221   245x                  return $head;
    222                     }
    223                 }
    224             }
    225
+   226   253x      private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    227             {
+   228   253x          while (true) {
+   229   253x              $head = ResponseParser::head($buffer);
    230
+   231   253x              if ($head instanceof ResponseHead) {
+   232   247x                  return $head;
    233                     }
    234
+   235   253x              $data = $connection->read($deadline);
    236
+   237   249x              if ($data === '') {
+   238    16x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
    239                     }
    240
+   241   248x              $buffer .= $data;
    242                 }
    243             }
    244
    245             /** @param Generator<int, string> $chunks */
+   246   255x      private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    247             {
    248                 try {
+   249   255x              if ($chunks->valid()) {
+   250   255x                  foreach ($chunks as $bytes) {
+   251    45x                      $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
    252                         }
    253                     }
+   254     4x          } catch (RequestError $error) {
+   255     3x              $connection->close();
    256
+   257     3x              throw $error;
    258                 }
    259
+   260   251x          if ($framing->kind === FramingKind::Chunked) {
+   261     7x              $connection->write(RequestWriter::lastChunk(), $deadline);
    262                 }
    263             }
    264
    265             /** @return Generator<int, string> */
+   266   645x      private static function chunks(RequestInterface $request, Framing $framing): Generator
    267             {
+   268   645x          if ($framing->kind === FramingKind::None) {
+   269   427x              return;
    270                 }
    271
+   272   229x          $body = $request->getBody();
+   273   229x          $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);
    274
+   275   228x          if ($position !== null) {
+   276   200x              self::fromBody($request, static fn() => $body->rewind());
    277                 }
    278
    279                 try {
+   280   227x              if ($framing->kind === FramingKind::Chunked) {
+   281    17x                  while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
+   282    11x                      yield $bytes;
    283                         }
    284
+   285    14x                  return;
    286                     }
    287
+   288   210x              $remaining = $framing->length;
+   289   210x              $declared = $request->hasHeader('Content-Length');
    290
    291                     do {
+   292   210x                  $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';
    293
+   294   208x                  if ($bytes === '' && $remaining > 0) {
+   295     2x                      throw new RequestError($request, $declared
+   296     1x                          ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
+   297     2x                          : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
    298                         }
    299
+   300   208x                  $remaining -= strlen($bytes);
    301
+   302   208x                  if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
+   303    11x                      throw new RequestError($request, $declared
+   304     6x                          ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
+   305    11x                          : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
    306                         }
    307
+   308   200x                  if ($bytes !== '') {
+   309   121x                      yield $bytes;
    310                         }
+   311   196x              } while ($remaining > 0);
    312                 } finally {
+   313   227x              if ($position !== null) {
    314                         try {
+   315   199x                      $body->seek($position);
+   316     1x                  } catch (Throwable) {
    317                         }
    318                     }
    319                 }
    320             }
    321
    322             /**
    323              * @template T
    324              * @param Closure(): T $call
    325              * @return T
    326              */
+   327   229x      private static function fromBody(RequestInterface $request, Closure $call): mixed
    328             {
    329                 try {
+   330   229x              return $call();
+   331     7x          } catch (Cancelled $cancelled) {
+   332     1x              throw $cancelled;
+   333     6x          } catch (Throwable $error) {
+   334     5x              throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
    335                 }
    336             }
    337
    338             /** @return Closure(string): void */
+   339    19x      private static function storing(BodySink $sink, Budget $budget): Closure
    340             {
+   341    19x          return static function (string $bytes) use ($sink, $budget): void {
+   342    18x              foreach (str_split($bytes, Decoder::SLICE) as $slice) {
+   343    18x                  $sink->push($slice);
+   344    17x                  $budget->pace();
    345                     }
+   346    19x          };
    347             }
    348
    349             /** @param Closure(string): void $body */
+   350   243x      private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
    351             {
+   352   243x          switch ($framing->kind) {
+   353   243x              case FramingKind::None:
+   354    17x                  break;
    355
+   356   228x              case FramingKind::Length:
+   357   217x                  $remaining = $framing->length;
    358
+   359   217x                  while ($remaining > 0) {
+   360   178x                      if ($buffer === '') {
+   361     7x                          $buffer = $connection->read($deadline);
    362
+   363     7x                          if ($buffer === '') {
+   364     1x                              throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
    365                                 }
    366                             }
    367
+   368   178x                      $take = substr($buffer, 0, $remaining);
+   369   178x                      $body($take);
+   370   172x                      $remaining -= strlen($take);
+   371   172x                      $buffer = substr($buffer, strlen($take));
    372                         }
    373
+   374   209x                  break;
    375
+   376    13x              case FramingKind::Chunked:
+   377     9x                  $decoder = new ChunkedDecoder();
+   378     9x                  $body($decoder->feed($buffer));
    379
+   380     7x                  while (!$decoder->done()) {
+   381     3x                      $data = $connection->read($deadline);
    382
+   383     3x                      if ($data === '') {
+   384     1x                          throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
    385                             }
    386
+   387     2x                      $body($decoder->feed($data));
    388                         }
    389
+   390     6x                  $buffer = $decoder->rest();
    391
+   392     6x                  break;
    393
+   394     4x              case FramingKind::UntilClose:
+   395     4x                  $body($buffer);
+   396     3x                  $buffer = '';
    397
+   398     3x                  while (($data = $connection->read($deadline)) !== '') {
+   399     1x                      $body($data);
    400                         }
    401                 }
    402
+   403   231x          if ($buffer !== '') {
+   404     5x              $connection->reusable = false;
    405                 }
    406             }
    407
+   408   543x      private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    409             {
    410                 try {
+   411   543x              $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);
    412
+   413   538x              foreach ($head->headers as $name => $values) {
+   414   379x                  foreach ($values as $value) {
+   415   379x                      $response = $response->withAddedHeader((string) $name, $value);
    416                         }
    417                     }
    418
+   419   538x              if ($decoded) {
+   420    19x                  $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
    421                     }
    422
+   423   538x              return $response->withBody($body);
+   424     5x          } catch (Exception $error) {
+   425     4x              throw new ResponseError($request, $error->getMessage(), $error);
    426                 }
    427             }
    428         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
