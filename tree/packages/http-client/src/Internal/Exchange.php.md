[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Exchange.php`

# `packages/http-client/src/Internal/Exchange.php`

**100.0%** of lines covered: 177 of 177.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/http-client/src/Internal/Exchange.php) at `2b67f72`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     16         use PsrComponents\Http\Client\Exceptions\NetworkError;
     17         use PsrComponents\Http\Client\Exceptions\RequestError;
     18         use PsrComponents\Http\Client\Exceptions\ResponseError;
     19         use PsrComponents\Http\Client\Internal\Fields\RequestFields;
     20         use PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder;
     21         use PsrComponents\Http\Client\Internal\Http1\Framing;
     22         use PsrComponents\Http\Client\Internal\Http1\FramingKind;
     23         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     24         use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
     25         use PsrComponents\Http\Client\Internal\Http1\ResponseHead;
     26         use PsrComponents\Http\Client\Internal\Http1\ResponseParser;
     27         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     28         use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
     29         use PsrComponents\Http\Client\Internal\Http2\Session;
     30         use PsrComponents\Http\Client\Internal\Http3\ProtocolError as Http3ProtocolError;
     31         use PsrComponents\Http\Client\Internal\Io\Connection;
     32         use PsrComponents\Http\Client\Internal\Io\Deadline;
     33         use PsrComponents\Http\Client\Internal\Io\Failure;
     34         use PsrComponents\Http\Client\NetworkFailure;
     35         use Throwable;
     36
     37         /**
     38          * @internal
     39          */
     40         final readonly class Exchange
     41         {
     42             private const int CHUNK = 65_536;
     43
     44             /**
     45              * @param list<string> $credentials
     46              */
+    47   663x      public function __construct(
     48                 private ResponseFactoryInterface $responseFactory,
     49                 private StreamFactoryInterface $streamFactory,
     50                 private bool $decompress,
     51                 private ?int $maxBodySize = null,
     52                 private ?int $maxCompressionRatio = null,
     53                 private array $credentials = [],
+    54   663x      ) {}
     55
+    56   607x      public function send(RequestInterface $request, Connection $connection, Deadline $deadline, ?string $target = null, bool &$answered = false): ResponseInterface
     57             {
+    58   607x          $target ??= RequestWriter::target($request);
     59
+    60   607x          if ($connection->shared()) {
+    61   366x              return $this->stream($request, $target, $connection, $deadline, $answered);
     62                 }
     63
     64                 try {
+    65   244x              return $this->exchange($request, $target, $connection, $deadline);
+    66    66x          } catch (Failure $failure) {
+    67    24x              $connection->reusable = false;
     68
+    69    24x              throw new NetworkError($request, $failure->failure, $connection->wrote, $failure->getMessage());
+    70    43x          } catch (Malformed $malformed) {
+    71    21x              $connection->reusable = false;
     72
+    73    21x              throw self::unreadable($request, $malformed);
     74                 }
     75             }
     76
+    77   366x      private function stream(RequestInterface $request, string $target, Connection $connection, Deadline $deadline, bool &$answered): ResponseInterface
     78             {
+    79   366x          $session = $connection->session ??= new Session($connection, new Hpack(credentials: $this->credentials));
+    80   366x          $decompress = $this->decompress && !$request->hasHeader('Range');
+    81   366x          $head = strtoupper($request->getMethod()) === 'HEAD';
+    82   366x          $decode = $decompress && !$request->hasHeader('Accept-Encoding') && !$head;
+    83   366x          $chunks = self::chunks($request, RequestWriter::framing($request));
+    84   366x          $body = static function () use ($chunks): ?string {
+    85   365x              if (!$chunks->valid()) {
+    86   359x                  return null;
     87                     }
     88
+    89    82x              $chunk = $chunks->current();
+    90    82x              $chunks->next();
     91
+    92    81x              return $chunk;
+    93   366x          };
+    94   366x          $sinkFor = function (int $status, array $fields) use ($decode, &$answered): BodySink {
     95                     /** @var list<array{string, string}> $fields */
+    96   325x              $answered = true;
+    97   325x              $codings = [];
     98
+    99   325x              foreach ($fields as [$name, $value]) {
+   100   156x                  if ($name === 'content-encoding') {
+   101     2x                      $codings[] = $value;
    102                         }
    103                     }
    104
+   105   325x              return BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decode && $status !== 204 && $status !== 304 ? Decoder::for(implode(',', $codings)) : null);
+   106   366x          };
    107
    108                 try {
+   109   366x              [$status, $fields, $sink] = $session->send(RequestFields::build($request, $decompress, $target), $body, $head, $deadline, $sinkFor);
    110
+   111   308x              return $this->response($request, new ResponseHead($status, '', $connection->protocol, ...self::headers($fields)), $sink->finish(), $sink->decodes());
+   112   117x          } catch (Unprocessed $unprocessed) {
+   113    17x              throw new Retryable(new NetworkError($request, NetworkFailure::Closed, false, $unprocessed->getMessage()), true);
+   114   100x          } catch (Failure $failure) {
+   115    29x              $error = new NetworkError($request, $failure->failure, $failure->sent ?? $connection->wrote, $failure->getMessage());
    116
+   117    29x              throw $failure->stale ? new Retryable($error, false) : $error;
+   118    72x          } catch (Oversized $oversized) {
+   119     1x              throw new RequestError($request, $oversized->getMessage());
+   120    71x          } catch (Malformed|ProtocolError|Http3ProtocolError $error) {
+   121    62x              throw self::unreadable($request, $error);
    122                 }
    123             }
    124
+   125    83x      private static function unreadable(RequestInterface $request, Malformed|ProtocolError|Http3ProtocolError $error): Error|ResponseError
    126             {
+   127    83x          $cause = $error->getPrevious();
    128
+   129    83x          return $cause instanceof Error ? $cause : new ResponseError($request, $error->getMessage(), $cause);
    130             }
    131
    132             /**
    133              * @param list<array{string, string}> $fields
    134              * @return array{array<int|string, list<string>>, array<string, string>}
    135              */
+   136   308x      private static function headers(array $fields): array
    137             {
+   138   308x          $headers = [];
+   139   308x          $names = [];
    140
+   141   308x          foreach ($fields as [$name, $value]) {
+   142   151x              $headers[$name][] = $value;
+   143   151x              $names[$name] = $name;
    144                 }
    145
+   146   308x          return [$headers, $names];
    147             }
    148
+   149   244x      private function exchange(RequestInterface $request, string $target, Connection $connection, Deadline $deadline): ResponseInterface
    150             {
+   151   244x          $framing = RequestWriter::framing($request);
+   152   244x          $decompress = $this->decompress && !$request->hasHeader('Range');
+   153   244x          $chunks = self::chunks($request, $framing);
+   154   244x          $chunks->current();
+   155   235x          $connection->write(RequestWriter::head($request, $decompress, $target), $deadline);
+   156   235x          $buffer = '';
+   157   235x          $head = null;
    158
+   159   235x          if ($framing->kind !== FramingKind::None && strcasecmp($request->getHeaderLine('Expect'), '100-continue') === 0) {
+   160     4x              $head = $this->awaitContinue($connection, $buffer, $deadline->earlier(Deadline::in(1)), $deadline);
    161
+   162     3x              if ($head instanceof ResponseHead && $head->status >= 200) {
+   163     1x                  $connection->reusable = false;
    164                     } else {
+   165     2x                  $head = null;
+   166     2x                  $this->writeBody($chunks, $framing, $connection, $deadline);
    167                     }
    168                 } else {
+   169   231x              $this->writeBody($chunks, $framing, $connection, $deadline);
    170                 }
    171
+   172   230x          $head ??= $this->finalHead($request, $connection, $buffer, $deadline);
+   173   226x          $bodyFraming = Framing::forResponse($head, $request->getMethod());
+   174   225x          $decoder = $decompress && !$request->hasHeader('Accept-Encoding') && $bodyFraming->kind !== FramingKind::None
+   175   208x              ? Decoder::for(implode(',', $head->header('Content-Encoding')))
+   176    20x              : null;
    177
+   178   225x          $sink = BodySink::open($this->streamFactory, $this->maxBodySize, $this->maxCompressionRatio, $decoder);
+   179   223x          $this->readBody($bodyFraming, $connection, $buffer, $sink->push(...), $deadline);
+   180   213x          $body = $sink->finish();
    181
+   182   209x          $requestCloses = in_array('close', array_map(static fn(string $token): string => strtolower(trim($token)), explode(',', $request->getHeaderLine('Connection'))), true);
+   183   209x          $legacyFraming = $head->version === '1.0' && $head->header('Transfer-Encoding') !== [];
    184
+   185   209x          if (!$head->keepAlive() || $bodyFraming->kind === FramingKind::UntilClose || $requestCloses || $legacyFraming) {
+   186    42x              $connection->reusable = false;
    187                 }
    188
+   189   209x          return $this->response($request, $head, $body, $decoder instanceof Decoder);
    190             }
    191
+   192     4x      private function awaitContinue(Connection $connection, string &$buffer, Deadline $wait, Deadline $deadline): ?ResponseHead
    193             {
    194                 try {
+   195     4x              $head = $this->nextHead($connection, $buffer, $wait);
+   196     2x          } catch (Failure $failure) {
+   197     2x              if ($failure->failure === NetworkFailure::Timeout && !$deadline->passed()) {
+   198     1x                  return null;
    199                     }
    200
+   201     1x              throw $failure;
    202                 }
    203
+   204     2x          return $head->status === 100 ? null : $head;
    205             }
    206
+   207   229x      private function finalHead(RequestInterface $request, Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    208             {
+   209   229x          while (true) {
+   210   229x              $head = $this->nextHead($connection, $buffer, $deadline);
    211
+   212   226x              if ($head->status === 101) {
+   213     1x                  throw new ResponseError($request, 'the server switched protocols (101), which this client does not support');
    214                     }
    215
+   216   225x              if ($head->status >= 200) {
+   217   225x                  return $head;
    218                     }
    219                 }
    220             }
    221
+   222   231x      private function nextHead(Connection $connection, string &$buffer, Deadline $deadline): ResponseHead
    223             {
+   224   231x          while (true) {
+   225   231x              $head = ResponseParser::head($buffer);
    226
+   227   231x              if ($head instanceof ResponseHead) {
+   228   227x                  return $head;
    229                     }
    230
+   231   231x              $data = $connection->read($deadline);
    232
+   233   229x              if ($data === '') {
+   234    16x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection before sending a complete response');
    235                     }
    236
+   237   228x              $buffer .= $data;
    238                 }
    239             }
    240
    241             /** @param Generator<int, string> $chunks */
+   242   233x      private function writeBody(Generator $chunks, Framing $framing, Connection $connection, Deadline $deadline): void
    243             {
    244                 try {
+   245   233x              if ($chunks->valid()) {
+   246   233x                  foreach ($chunks as $bytes) {
+   247    44x                      $connection->write($framing->kind === FramingKind::Chunked ? RequestWriter::chunk($bytes) : $bytes, $deadline);
    248                         }
    249                     }
+   250     4x          } catch (RequestError $error) {
+   251     3x              $connection->close();
    252
+   253     3x              throw $error;
    254                 }
    255
+   256   229x          if ($framing->kind === FramingKind::Chunked) {
+   257     7x              $connection->write(RequestWriter::lastChunk(), $deadline);
    258                 }
    259             }
    260
    261             /** @return Generator<int, string> */
+   262   606x      private static function chunks(RequestInterface $request, Framing $framing): Generator
    263             {
+   264   606x          if ($framing->kind === FramingKind::None) {
+   265   394x              return;
    266                 }
    267
+   268   223x          $body = $request->getBody();
+   269   223x          $position = self::fromBody($request, static fn(): ?int => $body->isSeekable() ? $body->tell() : null);
    270
+   271   222x          if ($position !== null) {
+   272   194x              self::fromBody($request, static fn() => $body->rewind());
    273                 }
    274
    275                 try {
+   276   221x              if ($framing->kind === FramingKind::Chunked) {
+   277    16x                  while (($bytes = self::fromBody($request, static fn(): string => $body->read(self::CHUNK))) !== '') {
+   278    11x                      yield $bytes;
    279                         }
    280
+   281    14x                  return;
    282                     }
    283
+   284   205x              $remaining = $framing->length;
+   285   205x              $declared = $request->hasHeader('Content-Length');
    286
    287                     do {
+   288   205x                  $bytes = $remaining > 0 ? self::fromBody($request, static fn(): string => $body->read(min(self::CHUNK, $remaining))) : '';
    289
+   290   204x                  if ($bytes === '' && $remaining > 0) {
+   291     2x                      throw new RequestError($request, $declared
+   292     1x                          ? sprintf('the body ended after %d of its %d declared bytes. Remove Content-Length and the client sets it from the body', $framing->length - $remaining, $framing->length)
+   293     2x                          : sprintf('the body ended after %d of the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length - $remaining, $framing->length));
    294                         }
    295
+   296   204x                  $remaining -= strlen($bytes);
    297
+   298   204x                  if ($remaining === 0 && self::fromBody($request, static fn(): string => $body->read(1)) !== '') {
+   299    11x                      throw new RequestError($request, $declared
+   300     6x                          ? sprintf('the body is longer than its Content-Length of %d bytes. Remove Content-Length and the client sets it from the body', $framing->length)
+   301    11x                          : sprintf('the body is longer than the %d bytes its getSize() reported. Make getSize() return null when the length is not known', $framing->length));
    302                         }
    303
+   304   196x                  if ($bytes !== '') {
+   305   117x                      yield $bytes;
    306                         }
+   307   194x              } while ($remaining > 0);
    308                 } finally {
+   309   221x              if ($position !== null) {
    310                         try {
+   311   193x                      $body->seek($position);
+   312     1x                  } catch (Throwable) {
    313                         }
    314                     }
    315                 }
    316             }
    317
    318             /**
    319              * @template T
    320              * @param Closure(): T $call
    321              * @return T
    322              */
+   323   223x      private static function fromBody(RequestInterface $request, Closure $call): mixed
    324             {
    325                 try {
+   326   223x              return $call();
+   327     5x          } catch (Throwable $error) {
+   328     5x              throw new RequestError($request, 'the body could not be read: ' . rtrim($error->getMessage(), '.') . '. Pass a readable stream');
    329                 }
    330             }
    331
    332             /** @param Closure(string): void $body */
+   333   223x      private function readBody(Framing $framing, Connection $connection, string &$buffer, Closure $body, Deadline $deadline): void
    334             {
+   335   223x          switch ($framing->kind) {
+   336   223x              case FramingKind::None:
+   337    17x                  break;
    338
+   339   208x              case FramingKind::Length:
+   340   197x                  $remaining = $framing->length;
    341
+   342   197x                  while ($remaining > 0) {
+   343   160x                      if ($buffer === '') {
+   344     4x                          $buffer = $connection->read($deadline);
    345
+   346     4x                          if ($buffer === '') {
+   347     1x                              throw new Failure(NetworkFailure::Closed, sprintf('the server closed the connection after %d of %d body bytes', $framing->length - $remaining, $framing->length));
    348                                 }
    349                             }
    350
+   351   160x                      $take = substr($buffer, 0, $remaining);
+   352   160x                      $body($take);
+   353   155x                      $remaining -= strlen($take);
+   354   155x                      $buffer = substr($buffer, strlen($take));
    355                         }
    356
+   357   191x                  break;
    358
+   359    13x              case FramingKind::Chunked:
+   360     9x                  $decoder = new ChunkedDecoder();
+   361     9x                  $body($decoder->feed($buffer));
    362
+   363     7x                  while (!$decoder->done()) {
+   364     2x                      $data = $connection->read($deadline);
    365
+   366     2x                      if ($data === '') {
+   367     1x                          throw new Failure(NetworkFailure::Closed, 'the server closed the connection before the last chunk');
    368                             }
    369
+   370     1x                      $body($decoder->feed($data));
    371                         }
    372
+   373     6x                  $buffer = $decoder->rest();
    374
+   375     6x                  break;
    376
+   377     4x              case FramingKind::UntilClose:
+   378     4x                  $body($buffer);
+   379     3x                  $buffer = '';
    380
+   381     3x                  while (($data = $connection->read($deadline)) !== '') {
+   382     1x                      $body($data);
    383                         }
    384                 }
    385
+   386   213x          if ($buffer !== '') {
+   387     5x              $connection->reusable = false;
    388                 }
    389             }
    390
+   391   514x      private function response(RequestInterface $request, ResponseHead $head, StreamInterface $body, bool $decoded): ResponseInterface
    392             {
    393                 try {
+   394   514x              $response = $this->responseFactory->createResponse($head->status, $head->reason)->withProtocolVersion($head->version);
    395
+   396   509x              foreach ($head->headers as $name => $values) {
+   397   352x                  foreach ($values as $value) {
+   398   352x                      $response = $response->withAddedHeader((string) $name, $value);
    399                         }
    400                     }
    401
+   402   509x              if ($decoded) {
+   403    13x                  $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding')->withHeader('Content-Length', (string) $body->getSize());
    404                     }
    405
+   406   509x              return $response->withBody($body);
+   407     5x          } catch (Exception $error) {
+   408     4x              throw new ResponseError($request, $error->getMessage(), $error);
    409                 }
    410             }
    411         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
