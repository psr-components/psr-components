[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http2/Session.php`

**100.0%** of lines covered: 315 of 315.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Http2/Session.php) at `9babd60`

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
      5         namespace PsrComponents\Http\Client\Internal\Http2;
      6
      7         use Closure;
      8         use Fiber;
      9         use LogicException;
     10         use Override;
     11         use PsrComponents\Http\Client\Internal\BodySink;
     12         use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
     13         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     14         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     15         use PsrComponents\Http\Client\Internal\Http2\Hpack\HpackCodec;
     16         use PsrComponents\Http\Client\Internal\Io\Connection;
     17         use PsrComponents\Http\Client\Internal\Io\Deadline;
     18         use PsrComponents\Http\Client\Internal\Io\Failure;
     19         use PsrComponents\Http\Client\Internal\Io\Loop;
     20         use PsrComponents\Http\Client\Internal\Io\Multiplexed;
     21         use PsrComponents\Http\Client\Internal\Oversized;
     22         use PsrComponents\Http\Client\Internal\Unprocessed;
     23         use PsrComponents\Http\Client\NetworkFailure;
     24         use Throwable;
     25
     26         /**
     27          * @internal
     28          */
     29         final class Session implements Multiplexed
     30         {
     31             public const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
     32
     33             private const int STREAM_WINDOW = 4_194_304;
     34
     35             private const int CONNECTION_WINDOW = 16_777_216;
     36
     37             private const int DEFAULT_WINDOW = 65_535;
     38
     39             private const int MAX_WINDOW = 0x7fffffff;
     40
     41             private const int MAX_BLOCK = 65_536;
     42
     43             private const int RECEIVE_FRAME_SIZE = 16_384;
     44
     45             private const int MAX_FIELDS = 200;
     46
     47             private const int MAX_CONTROL_FRAMES = 100;
     48
     49             private const int MAX_CONTINUATIONS = 32;
     50
     51             private const int RECENT_STREAMS = 100;
     52
     53             private const int IDLE_READS = 16;
     54
     55             private int $maxStreams = 100;
     56
     57             private bool $open = true;
     58
     59             private int $nextId = 1;
     60
     61             /** @var array<int, Stream> */
     62             private array $streams = [];
     63
     64             private string $buffer = '';
     65
     66             private int $maxFrameSize = 16_384;
     67
     68             private int $initialWindow = self::DEFAULT_WINDOW;
     69
     70             private int $sendWindow = self::DEFAULT_WINDOW;
     71
     72             private int $unacked = 0;
     73
     74             private ?int $continuing = null;
     75
     76             private int $continuations = 0;
     77
     78             /** @var array<int, Stream> */
     79             private array $closed = [];
     80
     81             private string $outbox;
     82
     83             private int $queued;
     84
     85             private string $block = '';
     86
     87             private bool $blockEnds = false;
     88
     89             private ?int $lastStream = null;
     90
     91             private ?int $maxHeaderList = null;
     92
     93             private string $goaway = '';
     94
     95             private int $controlSince = 0;
     96
     97             private int $controlFrames = 0;
     98
     99             /**
    100              * @psalm-var Fiber|null
    101              * @phpstan-var Fiber<mixed, mixed, mixed, mixed>|null
    102              */
    103             private ?Fiber $reader = null;
    104
    105             /**
    106              * @psalm-var array<int, Fiber>
    107              * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
    108              */
    109             private array $parked = [];
    110
+   111   243x      public function __construct(
    112                 private readonly Connection $connection,
    113                 private readonly HpackCodec $hpack = new Hpack(),
    114                 private readonly FrameCodec $frames = new Frames(),
    115                 private readonly ?Closure $onLimit = null,
    116             ) {
+   117   243x          $this->outbox = self::PREFACE
+   118   243x              . $this->frames->encode(Frames::settings([
+   119   243x                  Setting::HeaderTableSize->value => 4096,
+   120   243x                  Setting::EnablePush->value => 0,
+   121   243x                  Setting::InitialWindowSize->value => self::STREAM_WINDOW,
+   122   243x                  Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
+   123   243x              ]))
+   124   243x              . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
+   125   243x          $this->queued = strlen($this->outbox);
    126             }
    127
    128             /**
    129              * @param list<array{string, string}> $fields
    130              * @param Closure(): ?string $body
    131              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
    132              * @return array{int, list<array{string, string}>, BodySink}
    133              */
    134             #[Override]
+   135   235x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
    136             {
+   137   235x          $stream = new Stream($head, $sinkFor);
    138
    139                 try {
+   140   235x              $this->transmit($stream, $fields, $body, $deadline);
+   141   225x              $this->await(static fn(): bool => $stream->ended || $stream->error instanceof Throwable, $deadline);
    142
+   143   204x              if ($stream->error instanceof Throwable) {
+   144    55x                  throw $stream->error;
    145                     }
    146
+   147   188x              return [(int) $stream->status, $stream->fields, $stream->sink ?? throw new Malformed('the response ended without a body')];
+   148    91x          } catch (ProtocolError $error) {
+   149    20x              $this->fail($error);
    150
+   151    20x              throw $error;
+   152    73x          } catch (Failure $failure) {
+   153    17x              $error = $stream->error instanceof Failure ? $stream->error : new Failure($failure->failure, $failure->getMessage(), $failure->sent ?? $this->sent($stream), $failure->stale, $failure);
+   154    17x              $this->cancel($stream);
    155
+   156    17x              throw $error;
+   157    56x          } catch (Throwable $error) {
+   158    55x              $this->cancel($stream);
    159
+   160    55x              throw $error;
    161                 } finally {
+   162   235x              unset($this->streams[$stream->id]);
+   163   235x              $this->closed[$stream->id] = $stream;
+   164   235x              $this->closed = array_slice($this->closed, -self::RECENT_STREAMS, null, true);
    165                 }
    166             }
    167
    168             #[Override]
+   169     1x      public function streams(): int
    170             {
+   171     1x          return count($this->streams);
    172             }
    173
    174             #[Override]
+   175    55x      public function limit(): int
    176             {
+   177    55x          return $this->maxStreams;
    178             }
    179
    180             #[Override]
+   181   203x      public function draining(): bool
    182             {
+   183   203x          return $this->lastStream !== null;
    184             }
    185
    186             #[Override]
+   187   209x      public function closed(): bool
    188             {
+   189   209x          return !$this->open;
    190             }
    191
    192             #[Override]
+   193   227x      public function alive(): bool
    194             {
    195                 try {
+   196   227x              for ($reads = 0; $this->open && $reads < self::IDLE_READS && ($data = $this->connection->available()) !== ''; ++$reads) {
+   197    14x                  if ($data === null) {
+   198     4x                      $this->broken('the server closed the HTTP/2 connection');
    199
+   200     4x                      break;
    201                         }
    202
+   203    11x                  $this->feed($data);
    204                     }
+   205     1x          } catch (ProtocolError $error) {
+   206     1x              $this->fail($error);
    207                 }
    208
+   209   227x          return $this->open && $this->lastStream === null;
    210             }
    211
    212             /**
    213              * @param list<array{string, string}> $fields
    214              * @param Closure(): ?string $body
    215              */
+   216   235x      private function transmit(Stream $stream, array $fields, Closure $body, Deadline $deadline): void
    217             {
+   218   235x          $pending = $body();
+   219   231x          $this->open($stream, $fields, $pending === null, $deadline);
    220
+   221   227x          if ($pending === null) {
+   222   187x              return;
    223                 }
    224
+   225    48x          while (($chunk = $body()) !== null) {
+   226     8x              if (!$this->data($stream, $pending, false, $deadline)) {
+   227     1x                  return;
    228                     }
    229
+   230     7x              $pending = $chunk;
    231                 }
    232
+   233    43x          $this->data($stream, $pending, true, $deadline);
    234             }
    235
    236             /** @param list<array{string, string}> $fields */
+   237   231x      private function open(Stream $stream, array $fields, bool $end, Deadline $deadline): void
    238             {
+   239   231x          if (!$this->open) {
+   240     1x              throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
    241                 }
    242
+   243   230x          if ($this->lastStream !== null) {
+   244     1x              throw $this->unprocessed();
    245                 }
    246
+   247   229x          Oversized::check($fields, $this->maxHeaderList, 'SETTINGS_MAX_HEADER_LIST_SIZE');
+   248   228x          $stream->id = $this->nextId;
+   249   228x          $stream->sendWindow = $this->initialWindow;
+   250   228x          $stream->startsAt = $this->queued;
+   251   228x          $this->nextId += 2;
+   252   228x          $this->streams[$stream->id] = $stream;
+   253   228x          $out = '';
    254
+   255   228x          foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
+   256   228x              $out .= $this->frames->encode($frame);
    257                 }
    258
+   259   228x          $this->queue($out);
    260
+   261   228x          if ($end) {
+   262   188x              Loop::active()?->share();
    263                 }
    264
+   265   228x          $this->flush($deadline);
    266             }
    267
+   268    47x      private function data(Stream $stream, string $bytes, bool $end, Deadline $deadline): bool
    269             {
+   270    47x          while ($bytes !== '') {
+   271    47x              $this->await(fn(): bool => $stream->ended || $stream->error instanceof Throwable || ($stream->sendWindow > 0 && $this->sendWindow > 0), $deadline);
    272
+   273    47x              if ($stream->ended) {
+   274     1x                  $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    275
+   276     1x                  return false;
    277                     }
    278
+   279    47x              if ($stream->error instanceof Throwable) {
+   280     1x                  return false;
    281                     }
    282
+   283    47x              $size = min(strlen($bytes), $this->maxFrameSize, $stream->sendWindow, $this->sendWindow);
+   284    47x              $piece = substr($bytes, 0, $size);
+   285    47x              $bytes = substr($bytes, $size);
+   286    47x              $stream->sendWindow -= $size;
+   287    47x              $this->sendWindow -= $size;
+   288    47x              $this->queue($this->frames->encode(Frames::data($stream->id, $piece, $end && $bytes === '')));
+   289    47x              $this->flush($deadline);
    290                 }
    291
+   292    45x          return true;
    293             }
    294
    295             /** @param Closure(): bool $done */
+   296   226x      private function await(Closure $done, Deadline $deadline): void
    297             {
+   298   226x          while (!$done()) {
+   299   226x              if ($this->reader instanceof Fiber) {
+   300    18x                  $this->park($deadline);
    301
+   302    17x                  continue;
    303                     }
    304
+   305   226x              $this->reader = Fiber::getCurrent();
    306
    307                     try {
+   308   226x                  $this->pump($deadline);
    309                     } finally {
+   310   226x                  $this->reader = null;
+   311   226x                  $this->wake();
    312                     }
    313                 }
    314             }
    315
+   316    18x      private function park(Deadline $deadline): void
    317             {
+   318    18x          $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/2 stream waits only inside Loop::run().');
+   319    18x          $id = spl_object_id($fiber);
+   320    18x          $this->parked[$id] = $fiber;
    321
    322                 try {
+   323    18x              if (!Loop::running()->park($deadline)) {
+   324     1x                  throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    325                     }
    326                 } finally {
+   327    18x              unset($this->parked[$id]);
    328                 }
    329             }
    330
+   331   226x      private function wake(): void
    332             {
+   333   226x          foreach ($this->parked as $fiber) {
+   334    17x              Loop::running()->wake($fiber);
    335                 }
    336             }
    337
+   338   231x      private function queue(string $bytes): void
    339             {
+   340   231x          $this->outbox .= $bytes;
+   341   231x          $this->queued += strlen($bytes);
    342             }
    343
+   344   229x      private function reply(Frame $frame): void
    345             {
+   346   229x          $this->queue($this->frames->encode($frame));
+   347   229x          $this->nudge();
    348             }
    349
+   350   228x      private function flush(Deadline $deadline): void
    351             {
+   352   228x          $until = $this->queued;
    353
    354                 try {
+   355   228x              while (true) {
+   356   228x                  $this->connection->drain($this->outbox);
    357
+   358   227x                  if ($this->queued - strlen($this->outbox) >= $until) {
+   359   227x                      return;
    360                         }
    361
+   362     3x                  $this->connection->writable($deadline);
    363                     }
+   364     3x          } catch (Failure $failure) {
+   365     3x              if ($failure->failure !== NetworkFailure::Timeout) {
+   366     1x                  $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    367                     }
    368
+   369     3x              throw $failure;
    370                 }
    371             }
    372
+   373   230x      private function nudge(): void
    374             {
    375                 try {
+   376   230x              $this->connection->drain($this->outbox);
+   377     1x          } catch (Failure) {
+   378     1x              $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    379                 }
    380             }
    381
+   382    30x      private function sent(Stream $stream): bool
    383             {
+   384    30x          return $stream->id > 0 && $this->queued - strlen($this->outbox) > $stream->startsAt;
    385             }
    386
+   387   226x      private function pump(Deadline $deadline): void
    388             {
+   389   226x          $this->nudge();
+   390   226x          $data = $this->connection->read($deadline);
    391
+   392   225x          if ($data === '') {
+   393     4x              $this->broken('the server closed the HTTP/2 connection before the response was complete', true);
    394
+   395     4x              return;
    396                 }
    397
+   398   225x          $this->feed($data);
    399             }
    400
+   401   229x      private function feed(string $data): void
    402             {
+   403   229x          $this->buffer .= $data;
+   404   229x          $offset = 0;
    405
    406                 try {
+   407   229x              while (true) {
    408                         try {
+   409   229x                      $frame = $this->frames->decode($this->buffer, $offset, self::RECEIVE_FRAME_SIZE);
+   410     4x                  } catch (ProtocolError $error) {
+   411     4x                      if ($error->stream === null) {
+   412     2x                          throw $error;
    413                             }
    414
+   415     2x                      $this->streamError($error->stream, $error->error, new Malformed($error->getMessage()));
    416
+   417     2x                      continue;
    418                         }
    419
+   420   229x                  if (!$frame instanceof Frame) {
+   421   212x                      return;
    422                         }
    423
+   424   229x                  $this->dispatch($frame);
    425                     }
    426                 } finally {
+   427   229x              $this->buffer = substr($this->buffer, $offset);
    428                 }
    429             }
    430
+   431   229x      private function dispatch(Frame $frame): void
    432             {
+   433   229x          if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
+   434     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
    435                 }
    436
+   437   229x          match ($frame->type) {
+   438   229x              FrameType::Data => $this->onData($frame),
+   439   229x              FrameType::Headers => $this->onHeaders($frame),
+   440   229x              FrameType::Continuation => $this->onContinuation($frame),
+   441   229x              FrameType::RstStream => $this->onReset($frame),
+   442   229x              FrameType::Settings => $this->onSettings($frame),
+   443    30x              FrameType::Ping => $this->onPing($frame),
+   444    26x              FrameType::Goaway => $this->onGoaway($frame),
+   445    17x              FrameType::WindowUpdate => $this->onWindowUpdate($frame),
+   446     4x              FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
+   447     2x              default => null,
    448                 };
    449             }
    450
+   451   143x      private function onData(Frame $frame): void
    452             {
+   453   143x          $this->opened($frame->stream);
+   454   143x          $length = strlen($frame->payload);
+   455   143x          $this->unacked += $length;
    456
+   457   143x          if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
+   458     2x              $this->reply(Frames::windowUpdate(0, $this->unacked));
+   459     2x              $this->unacked = 0;
    460                 }
    461
+   462   143x          $known = $this->streams[$frame->stream] ?? $this->closed[$frame->stream] ?? null;
    463
+   464   143x          if ($known instanceof Stream && ($known->unacked += $length) > self::STREAM_WINDOW) {
+   465     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent more DATA on stream %d than its window of %d bytes allows', $frame->stream, self::STREAM_WINDOW));
    466                 }
    467
+   468   143x          $stream = $this->stream($frame->stream);
    469
+   470   143x          if (!$stream instanceof Stream) {
+   471     3x              return;
    472                 }
    473
+   474   142x          $stream->answered = true;
    475
+   476   142x          if (!$stream->sink instanceof BodySink) {
+   477     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'));
    478
+   479     1x              return;
    480                 }
    481
+   482   142x          $bytes = Frames::unpad($frame);
+   483   142x          $stream->received += strlen($bytes);
    484
+   485   142x          if ($bytes !== '' && self::bodiless($stream)) {
+   486     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)));
    487
+   488     1x              return;
    489                 }
    490
    491                 try {
+   492   142x              $stream->sink->push($bytes);
+   493     4x          } catch (Malformed $error) {
+   494     4x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    495
+   496     4x              return;
    497                 }
    498
+   499   138x          if ($frame->has(Frame::END_STREAM)) {
+   500   137x              $this->end($stream);
+   501     5x          } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
+   502     2x              $this->reply(Frames::windowUpdate($stream->id, $stream->unacked));
+   503     2x              $stream->unacked = 0;
    504                 }
    505             }
    506
+   507   200x      private function onHeaders(Frame $frame): void
    508             {
+   509   200x          $this->opened($frame->stream);
+   510   199x          $this->block = '';
+   511   199x          $this->continuations = 0;
+   512   199x          $this->blockEnds = $frame->has(Frame::END_STREAM);
+   513   199x          $this->append($frame, Frames::unpad($frame));
    514             }
    515
+   516     5x      private function onContinuation(Frame $frame): void
    517             {
+   518     5x          if ($this->continuing === null) {
+   519     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
    520                 }
    521
+   522     4x          if (++$this->continuations > self::MAX_CONTINUATIONS) {
+   523     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server split a header block over more than %d CONTINUATION frames', self::MAX_CONTINUATIONS));
    524                 }
    525
+   526     4x          $this->append($frame, $frame->payload);
    527             }
    528
+   529   199x      private function append(Frame $frame, string $piece): void
    530             {
+   531   199x          $this->block .= $piece;
    532
+   533   199x          if (strlen($this->block) > self::MAX_BLOCK) {
+   534     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent a header block larger than %d bytes', self::MAX_BLOCK));
    535                 }
    536
+   537   199x          if (!$frame->has(Frame::END_HEADERS)) {
+   538     5x              $this->continuing = $frame->stream;
    539
+   540     5x              return;
    541                 }
    542
+   543   196x          $this->continuing = null;
+   544   196x          $fields = $this->hpack->decode($this->block);
+   545   195x          $this->block = '';
+   546   195x          $stream = $this->stream($frame->stream);
    547
+   548   195x          if ($stream instanceof Stream) {
+   549   195x              $stream->answered = true;
    550
    551                     try {
+   552   195x                  $this->fields($stream, $fields);
+   553    21x              } catch (Malformed $error) {
+   554    21x                  $this->streamError($stream->id, ErrorCode::ProtocolError, $error);
    555                     }
    556                 }
    557             }
    558
    559             /** @param ?list<array{string, string}> $fields */
+   560   195x      private function fields(Stream $stream, ?array $fields): void
    561             {
+   562   195x          if ($fields === null) {
+   563     1x              throw new Malformed(sprintf('the response header fields are larger than %d bytes', self::MAX_BLOCK));
    564                 }
    565
+   566   195x          if (count($fields) > self::MAX_FIELDS) {
+   567     1x              throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
    568                 }
    569
+   570   195x          if ($stream->sink instanceof BodySink) {
+   571     3x              if (!$this->blockEnds) {
+   572     1x                  throw new Malformed('the response trailers do not end the stream');
    573                     }
    574
+   575     2x              ResponseFields::trailers($fields);
+   576     1x              $this->end($stream);
    577
+   578     1x              return;
    579                 }
    580
+   581   195x          [$status, $headers] = ResponseFields::check($fields);
    582
+   583   195x          if ($status < 200) {
+   584     2x              if ($this->blockEnds) {
+   585     1x                  throw new Malformed(sprintf('the stream ended with the informational status %d', $status));
    586                     }
    587
+   588     1x              return;
    589                 }
    590
+   591   195x          $stream->status = $status;
+   592   195x          $stream->fields = $headers;
+   593   195x          $stream->expected = ResponseFields::contentLength($headers);
    594
    595                 try {
+   596   195x              $stream->sink = ($stream->sinkFor)($status, $headers);
+   597     1x          } catch (Malformed $error) {
+   598     1x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    599
+   600     1x              return;
    601                 }
    602
+   603   194x          if ($this->blockEnds) {
+   604    54x              $this->end($stream);
    605                 }
    606             }
    607
+   608   192x      private static function bodiless(Stream $stream): bool
    609             {
+   610   192x          return $stream->head || $stream->status === 204 || $stream->status === 304;
    611             }
    612
+   613   188x      private function end(Stream $stream): void
    614             {
+   615   188x          if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
+   616     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)));
    617
+   618     1x              return;
    619                 }
    620
+   621   188x          $stream->ended = true;
    622             }
    623
+   624    13x      private function onReset(Frame $frame): void
    625             {
+   626    13x          $this->opened($frame->stream);
+   627    13x          $stream = $this->stream($frame->stream);
    628
+   629    13x          if ($stream instanceof Stream) {
+   630    13x              $code = Frames::parseRst($frame);
+   631    13x              $stream->answered = true;
+   632    13x              $stream->error = $code === ErrorCode::RefusedStream
+   633     9x                  ? new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request')
+   634     4x                  : new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true);
    635                 }
    636             }
    637
+   638   226x      private function onSettings(Frame $frame): void
    639             {
+   640   226x          $this->control();
    641
+   642   226x          if ($frame->has(Frame::ACK)) {
+   643     1x              return;
    644                 }
    645
+   646   226x          foreach (Frames::parseSettings($frame) as $id => $value) {
+   647    26x              match (Setting::tryFrom($id)) {
+   648    26x                  Setting::HeaderTableSize => $this->hpack->resize($value),
+   649    26x                  Setting::EnablePush => $value > 1 ? throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_ENABLE_PUSH %d, which is neither 0 nor 1', $value)) : null,
+   650    25x                  Setting::MaxConcurrentStreams => $this->limitTo($value),
+   651    15x                  Setting::InitialWindowSize => $this->window($value),
+   652     5x                  Setting::MaxHeaderListSize => $this->maxHeaderList = $value,
+   653     4x                  Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
+   654     1x                  default => null,
    655                     };
    656                 }
    657
+   658   226x          $this->reply(Frames::settings([], true));
    659             }
    660
+   661    11x      private function limitTo(int $value): void
    662             {
+   663    11x          $this->maxStreams = $value;
    664
+   665    11x          if ($this->onLimit instanceof Closure) {
+   666    10x              ($this->onLimit)();
    667                 }
    668             }
    669
+   670    11x      private function window(int $value): void
    671             {
+   672    11x          if ($value > self::MAX_WINDOW) {
+   673     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent SETTINGS_INITIAL_WINDOW_SIZE %d, above 2^31 - 1', $value));
    674                 }
    675
+   676    10x          $delta = $value - $this->initialWindow;
+   677    10x          $this->initialWindow = $value;
    678
+   679    10x          foreach ($this->streams as $stream) {
+   680    10x              if (($stream->sendWindow += $delta) > self::MAX_WINDOW) {
+   681     1x                  throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server raised the window of stream %d above 2^31 - 1 with SETTINGS_INITIAL_WINDOW_SIZE', $stream->id));
    682                     }
    683                 }
    684             }
    685
+   686     5x      private function onPing(Frame $frame): void
    687             {
+   688     5x          $this->control();
    689
+   690     5x          if (!$frame->has(Frame::ACK)) {
+   691     5x              $this->reply(Frames::ping($frame->payload, true));
    692                 }
    693             }
    694
+   695   227x      private function control(): void
    696             {
+   697   227x          $now = hrtime(true);
    698
+   699   227x          if ($now - $this->controlSince > 1_000_000_000) {
+   700   227x              $this->controlSince = $now;
+   701   227x              $this->controlFrames = 0;
    702                 }
    703
+   704   227x          if (++$this->controlFrames > self::MAX_CONTROL_FRAMES) {
+   705     2x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING, SETTINGS or invalid stream frames in one second', self::MAX_CONTROL_FRAMES));
    706                 }
    707             }
    708
+   709     9x      private function onGoaway(Frame $frame): void
    710             {
+   711     9x          [$last, $code] = Frames::parseGoaway($frame);
+   712     9x          $this->lastStream = min($last, $this->lastStream ?? $last);
+   713     9x          $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);
    714
+   715     9x          foreach ($this->streams as $stream) {
+   716     7x              if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
+   717     5x                  $stream->error = $this->unprocessed();
    718                     }
    719                 }
    720             }
    721
+   722     6x      private function unprocessed(): Unprocessed
    723             {
+   724     6x          return new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    725             }
    726
+   727    13x      private function onWindowUpdate(Frame $frame): void
    728             {
+   729    13x          $increment = Frames::parseWindowUpdate($frame);
    730
+   731    13x          if ($frame->stream === 0) {
+   732     9x              if ($increment === 0) {
+   733     1x                  throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent a connection WINDOW_UPDATE of 0');
    734                     }
    735
+   736     8x              $this->sendWindow += $increment;
    737
+   738     8x              if ($this->sendWindow > self::MAX_WINDOW) {
+   739     1x                  throw new ProtocolError(ErrorCode::FlowControlError, 'the server raised the connection window above 2^31 - 1');
    740                     }
    741
+   742     7x              return;
    743                 }
    744
+   745     7x          $this->opened($frame->stream);
+   746     7x          $stream = $this->stream($frame->stream);
    747
+   748     7x          if (!$stream instanceof Stream) {
+   749     1x              return;
    750                 }
    751
+   752     6x          $stream->sendWindow += $increment;
    753
+   754     6x          if ($increment === 0) {
+   755     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent a WINDOW_UPDATE of 0 on stream %d', $stream->id)));
+   756     5x          } elseif ($stream->sendWindow > self::MAX_WINDOW) {
+   757     1x              $this->streamError($stream->id, ErrorCode::FlowControlError, new Malformed(sprintf('the server raised the window of stream %d above 2^31 - 1', $stream->id)));
    758                 }
    759             }
    760
+   761   209x      private function opened(int $id): void
    762             {
+   763   209x          if ($id >= $this->nextId || $id % 2 === 0) {
+   764     1x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a frame on stream %d, which the client never opened', $id));
    765                 }
    766             }
    767
+   768   205x      private function stream(int $id): ?Stream
    769             {
+   770   205x          $stream = $this->streams[$id] ?? null;
    771
+   772   205x          return $stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable ? $stream : null;
    773             }
    774
+   775    33x      private function streamError(int $id, ErrorCode $code, Throwable $error): void
    776             {
+   777    33x          $this->control();
+   778    33x          $stream = $this->streams[$id] ?? null;
    779
+   780    33x          if ($stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable) {
+   781    33x              $stream->error = $error;
    782                 }
    783
+   784    33x          $this->reply(Frames::rst($id, $code));
    785             }
    786
+   787    72x      private function cancel(Stream $stream): void
    788             {
+   789    72x          if ($stream->id === 0 || $stream->ended || $stream->error instanceof Throwable) {
+   790    63x              return;
    791                 }
    792
+   793     9x          $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');
+   794     9x          $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    795             }
    796
+   797    31x      private function broken(string $why, bool $dead = false): void
    798             {
+   799    31x          $this->open = false;
+   800    31x          $this->connection->reusable = false;
    801
+   802    31x          foreach ($this->streams as $stream) {
+   803    25x              if (!$stream->ended && !$stream->error instanceof Throwable) {
+   804    24x                  $stream->error = new Failure(NetworkFailure::Closed, $why, $this->sent($stream), $dead && !$stream->answered);
    805                     }
    806                 }
    807             }
    808
+   809    21x      private function fail(ProtocolError $error): void
    810             {
+   811    21x          $this->broken(sprintf('the HTTP/2 connection closed after a protocol error: %s', $error->getMessage()));
+   812    21x          $this->reply(Frames::goaway(0, $error->error));
    813             }
    814         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
