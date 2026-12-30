[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http2/Session.php`

**100.0%** of lines covered: 332 of 332.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/http-client/src/Internal/Http2/Session.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
| 2026-12-26 | no change | 100.0% | [#94 fix\(http-client\): do not send an HTTP/2 request again when its stream is refused after the response had begun](https://github.com/psr-components/psr-components/pull/94) |
| 2026-12-23 | no change | 100.0% | [#65 fix\(http-client\): free an HTTP/2 response body once its stream finishes](https://github.com/psr-components/psr-components/pull/65) |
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
      8         use Override;
      9         use PsrComponents\Async\Condition;
     10         use PsrComponents\Async\Task;
     11         use PsrComponents\Http\Client\Internal\BodySink;
     12         use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
     13         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     14         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     15         use PsrComponents\Http\Client\Internal\Http2\Hpack\HpackCodec;
     16         use PsrComponents\Http\Client\Internal\Io\Budget;
     17         use PsrComponents\Http\Client\Internal\Io\Connection;
     18         use PsrComponents\Http\Client\Internal\Io\Deadline;
     19         use PsrComponents\Http\Client\Internal\Io\Failure;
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
     78             /** @var array<int, int> */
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
     99             private bool $reading = false;
    100
    101             private bool $interrupted = false;
    102
    103             private readonly Condition $waiters;
    104
+   105   285x      public function __construct(
    106                 private readonly Connection $connection,
    107                 private readonly HpackCodec $hpack = new Hpack(),
    108                 private readonly FrameCodec $frames = new Frames(),
    109                 private readonly ?Closure $onLimit = null,
    110             ) {
+   111   285x          $this->outbox = self::PREFACE
+   112   285x              . $this->frames->encode(Frames::settings([
+   113   285x                  Setting::HeaderTableSize->value => 4096,
+   114   285x                  Setting::EnablePush->value => 0,
+   115   285x                  Setting::InitialWindowSize->value => self::STREAM_WINDOW,
+   116   285x                  Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
+   117   285x              ]))
+   118   285x              . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
+   119   285x          $this->queued = strlen($this->outbox);
+   120   285x          $this->waiters = new Condition();
    121             }
    122
    123             /**
    124              * @param list<array{string, string}> $fields
    125              * @param Closure(): ?string $body
    126              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
    127              * @return array{int, list<array{string, string}>, BodySink}
    128              */
    129             #[Override]
+   130   270x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
    131             {
+   132   270x          $stream = new Stream($head, $sinkFor);
    133
    134                 try {
+   135   270x              $this->transmit($stream, $fields, $body, $deadline);
+   136   260x              $this->await(static fn(): bool => $stream->ended || $stream->error instanceof Throwable, $deadline);
    137
+   138   232x              if ($stream->error instanceof Throwable) {
+   139    65x                  throw $stream->error;
    140                     }
    141
+   142   208x              return [(int) $stream->status, $stream->fields, $stream->sink ?? throw new Malformed('the response ended without a body')];
+   143   113x          } catch (ProtocolError $error) {
+   144    20x              $this->fail($error);
    145
+   146    20x              throw $error;
+   147    95x          } catch (Failure $failure) {
+   148    31x              throw $stream->error instanceof Failure ? $stream->error : new Failure($failure->failure, $failure->getMessage(), $failure->sent ?? $this->sent($stream), $failure->stale, $failure);
    149                 } finally {
+   150   270x              $this->cancel($stream);
+   151   270x              unset($this->streams[$stream->id]);
+   152   270x              $this->closed[$stream->id] = $stream->unacked;
+   153   270x              $this->closed = array_slice($this->closed, -self::RECENT_STREAMS, null, true);
    154                 }
    155             }
    156
    157             #[Override]
+   158     6x      public function streams(): int
    159             {
+   160     6x          return count($this->streams);
    161             }
    162
    163             #[Override]
+   164    62x      public function limit(): int
    165             {
+   166    62x          return $this->maxStreams;
    167             }
    168
    169             #[Override]
+   170   223x      public function draining(): bool
    171             {
+   172   223x          return $this->lastStream !== null;
    173             }
    174
    175             #[Override]
+   176   233x      public function closed(): bool
    177             {
+   178   233x          return !$this->open;
    179             }
    180
    181             #[Override]
+   182   249x      public function alive(): bool
    183             {
    184                 try {
+   185   249x              for ($reads = 0; $this->open && $reads < self::IDLE_READS && ($data = $this->connection->available()) !== ''; ++$reads) {
+   186    18x                  if ($data === null) {
+   187     6x                      $this->broken('the server closed the HTTP/2 connection');
    188
+   189     6x                      break;
    190                         }
    191
+   192    15x                  $this->feed($data);
    193                     }
+   194     2x          } catch (ProtocolError $error) {
+   195     1x              $this->fail($error);
    196                 }
    197
+   198   248x          return $this->open && $this->lastStream === null;
    199             }
    200
    201             /**
    202              * @param list<array{string, string}> $fields
    203              * @param Closure(): ?string $body
    204              */
+   205   270x      private function transmit(Stream $stream, array $fields, Closure $body, Deadline $deadline): void
    206             {
+   207   270x          $pending = $body();
+   208   266x          $this->open($stream, $fields, $pending === null, $deadline);
    209
+   210   262x          if ($pending === null) {
+   211   221x              return;
    212                 }
    213
+   214    49x          while (($chunk = $body()) !== null) {
+   215     9x              if (!$this->data($stream, $pending, false, $deadline)) {
+   216     1x                  return;
    217                     }
    218
+   219     8x              $pending = $chunk;
    220                 }
    221
+   222    44x          $this->data($stream, $pending, true, $deadline);
    223             }
    224
    225             /** @param list<array{string, string}> $fields */
+   226   266x      private function open(Stream $stream, array $fields, bool $end, Deadline $deadline): void
    227             {
+   228   266x          if (!$this->open) {
+   229     1x              throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
    230                 }
    231
+   232   265x          if ($this->lastStream !== null) {
+   233     1x              throw $this->goingAway();
    234                 }
    235
+   236   264x          Oversized::check($fields, $this->maxHeaderList, 'SETTINGS_MAX_HEADER_LIST_SIZE');
+   237   263x          $stream->id = $this->nextId;
+   238   263x          $stream->sendWindow = $this->initialWindow;
+   239   263x          $stream->startsAt = $this->queued;
+   240   263x          $this->nextId += 2;
+   241   263x          $this->streams[$stream->id] = $stream;
+   242   263x          $out = '';
    243
+   244   263x          foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
+   245   263x              $out .= $this->frames->encode($frame);
    246                 }
    247
+   248   263x          $this->queue($out);
    249
+   250   263x          if ($end && count($this->streams) > 1) {
+   251    30x              Task::pass();
    252                 }
    253
+   254   263x          $this->flush($deadline);
    255             }
    256
+   257    48x      private function data(Stream $stream, string $bytes, bool $end, Deadline $deadline): bool
    258             {
+   259    48x          while ($bytes !== '') {
+   260    48x              $this->await(fn(): bool => $stream->ended || $stream->error instanceof Throwable || ($stream->sendWindow > 0 && $this->sendWindow > 0), $deadline);
    261
+   262    48x              if ($stream->ended) {
+   263     1x                  $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    264
+   265     1x                  return false;
    266                     }
    267
+   268    48x              if ($stream->error instanceof Throwable) {
+   269     1x                  return false;
    270                     }
    271
+   272    48x              $size = min(strlen($bytes), $this->maxFrameSize, $stream->sendWindow, $this->sendWindow);
+   273    48x              $piece = substr($bytes, 0, $size);
+   274    48x              $bytes = substr($bytes, $size);
+   275    48x              $stream->sendWindow -= $size;
+   276    48x              $this->sendWindow -= $size;
+   277    48x              $this->queue($this->frames->encode(Frames::data($stream->id, $piece, $end && $bytes === '')));
+   278    48x              $this->flush($deadline);
    279                 }
    280
+   281    46x          return true;
    282             }
    283
    284             /** @param Closure(): bool $done */
+   285   261x      private function await(Closure $done, Deadline $deadline): void
    286             {
+   287   261x          while (!$done()) {
+   288   261x              $this->take($deadline);
    289                 }
    290             }
    291
+   292   261x      private function take(Deadline $deadline): void
    293             {
+   294   261x          if ($this->reading) {
+   295    30x              if (!$this->waiters->wait($deadline->remaining())) {
+   296     5x                  throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    297                     }
    298
+   299    30x              return;
    300                 }
    301
+   302   261x          $this->reading = true;
    303
    304                 try {
+   305   261x              $this->pump($deadline);
    306                 } finally {
+   307   261x              $this->reading = false;
+   308   261x              $this->waiters->wakeAll();
    309                 }
    310             }
    311
+   312   270x      private function queue(string $bytes): void
    313             {
+   314   270x          $this->outbox .= $bytes;
+   315   270x          $this->queued += strlen($bytes);
    316             }
    317
+   318   266x      private function reply(Frame $frame): void
    319             {
+   320   266x          $this->queue($this->frames->encode($frame));
+   321   266x          $this->nudge();
    322             }
    323
+   324   263x      private function flush(Deadline $deadline): void
    325             {
+   326   263x          $until = $this->queued;
    327
    328                 try {
+   329   263x              while (true) {
+   330   263x                  $this->connection->drain($this->outbox, true);
    331
+   332   262x                  if ($this->queued - strlen($this->outbox) >= $until) {
+   333   262x                      return;
    334                         }
    335
+   336     3x                  $this->connection->writable($deadline);
    337                     }
+   338     3x          } catch (Failure $failure) {
+   339     3x              if ($failure->failure !== NetworkFailure::Timeout) {
+   340     1x                  $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    341                     }
    342
+   343     3x              throw $failure;
    344                 }
    345             }
    346
+   347   269x      private function nudge(): void
    348             {
    349                 try {
+   350   269x              $this->connection->drain($this->outbox);
+   351     2x          } catch (Failure) {
+   352     2x              $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    353                 }
    354             }
    355
+   356    37x      private function sent(Stream $stream): bool
    357             {
+   358    37x          return $stream->id > 0 && $this->queued - strlen($this->outbox) > $stream->startsAt;
    359             }
    360
+   361   261x      private function pump(Deadline $deadline): void
    362             {
+   363   261x          $this->nudge();
    364
+   365   261x          if ($this->interrupted) {
+   366     3x              $this->feed('', true);
    367
+   368     3x              return;
    369                 }
    370
+   371   261x          $data = $this->connection->read($deadline);
    372
+   373   256x          if ($data === '') {
+   374     4x              $this->broken('the server closed the HTTP/2 connection before the response was complete', true);
    375
+   376     4x              return;
    377                 }
    378
+   379   256x          $this->feed($data, true);
    380             }
    381
+   382   264x      private function feed(string $data, bool $paced = false): void
    383             {
+   384   264x          $this->buffer .= $data;
+   385   264x          $offset = 0;
+   386   264x          $this->interrupted = true;
    387
    388                 try {
+   389   264x              while (true) {
+   390   264x                  if ($paced && $this->connection->budget->stored > Budget::BYTES) {
+   391     3x                      $this->connection->budget->pace();
    392                         }
    393
    394                         try {
+   395   264x                      $frame = $this->frames->decode($this->buffer, $offset, self::RECEIVE_FRAME_SIZE);
+   396     4x                  } catch (ProtocolError $error) {
+   397     4x                      if ($error->stream === null) {
+   398     2x                          throw $error;
    399                             }
    400
+   401     2x                      $this->streamError($error->stream, $error->error, new Malformed($error->getMessage()));
    402
+   403     2x                      continue;
    404                         }
    405
+   406   264x                  if (!$frame instanceof Frame) {
+   407   245x                      $this->interrupted = false;
    408
+   409   245x                      return;
    410                         }
    411
+   412   264x                  $this->dispatch($frame);
    413                     }
    414                 } finally {
+   415   264x              $this->buffer = substr($this->buffer, $offset);
    416                 }
    417             }
    418
+   419   264x      private function dispatch(Frame $frame): void
    420             {
+   421   264x          if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
+   422     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
    423                 }
    424
+   425   264x          match ($frame->type) {
+   426   264x              FrameType::Data => $this->onData($frame),
+   427   264x              FrameType::Headers => $this->onHeaders($frame),
+   428   260x              FrameType::Continuation => $this->onContinuation($frame),
+   429   260x              FrameType::RstStream => $this->onReset($frame),
+   430   260x              FrameType::Settings => $this->onSettings($frame),
+   431    35x              FrameType::Ping => $this->onPing($frame),
+   432    31x              FrameType::Goaway => $this->onGoaway($frame),
+   433    19x              FrameType::WindowUpdate => $this->onWindowUpdate($frame),
+   434     4x              FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
+   435     2x              default => null,
    436                 };
    437             }
    438
+   439   166x      private function onData(Frame $frame): void
    440             {
+   441   166x          $this->opened($frame->stream);
+   442   166x          $length = strlen($frame->payload);
+   443   166x          $this->unacked += $length;
    444
+   445   166x          if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
+   446     3x              $this->reply(Frames::windowUpdate(0, $this->unacked));
+   447     3x              $this->unacked = 0;
    448                 }
    449
+   450   166x          if ($this->unackedOn($frame->stream, $length) > self::STREAM_WINDOW) {
+   451     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent more DATA on stream %d than its window of %d bytes allows', $frame->stream, self::STREAM_WINDOW));
    452                 }
    453
+   454   166x          $stream = $this->stream($frame->stream);
    455
+   456   166x          if (!$stream instanceof Stream) {
+   457     7x              return;
    458                 }
    459
+   460   164x          $stream->answered = true;
    461
+   462   164x          if (!$stream->sink instanceof BodySink) {
+   463     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'));
    464
+   465     1x              return;
    466                 }
    467
+   468   164x          $bytes = Frames::unpad($frame);
+   469   164x          $stream->received += strlen($bytes);
    470
+   471   164x          if ($bytes !== '' && self::bodiless($stream)) {
+   472     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)));
    473
+   474     1x              return;
    475                 }
    476
+   477   164x          $stored = false;
    478
    479                 try {
+   480   164x              $stream->sink->push($bytes);
+   481   157x              $stored = true;
+   482     8x          } catch (Malformed $error) {
+   483     5x              $stored = true;
+   484     5x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    485
+   486     5x              return;
    487                 } finally {
+   488   164x              if (!$stored) {
+   489     3x                  $this->unstored($stream);
    490                     }
    491                 }
    492
+   493   157x          if ($frame->has(Frame::END_STREAM)) {
+   494   154x              $this->end($stream);
+   495    11x          } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
+   496     4x              $this->reply(Frames::windowUpdate($stream->id, $stream->unacked));
+   497     4x              $stream->unacked = 0;
    498                 }
    499             }
    500
+   501   229x      private function onHeaders(Frame $frame): void
    502             {
+   503   229x          $this->opened($frame->stream);
+   504   228x          $this->block = '';
+   505   228x          $this->continuations = 0;
+   506   228x          $this->blockEnds = $frame->has(Frame::END_STREAM);
+   507   228x          $this->append($frame, Frames::unpad($frame));
    508             }
    509
+   510     5x      private function onContinuation(Frame $frame): void
    511             {
+   512     5x          if ($this->continuing === null) {
+   513     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
    514                 }
    515
+   516     4x          if (++$this->continuations > self::MAX_CONTINUATIONS) {
+   517     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server split a header block over more than %d CONTINUATION frames', self::MAX_CONTINUATIONS));
    518                 }
    519
+   520     4x          $this->append($frame, $frame->payload);
    521             }
    522
+   523   228x      private function append(Frame $frame, string $piece): void
    524             {
+   525   228x          $this->block .= $piece;
    526
+   527   228x          if (strlen($this->block) > self::MAX_BLOCK) {
+   528     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent a header block larger than %d bytes', self::MAX_BLOCK));
    529                 }
    530
+   531   228x          if (!$frame->has(Frame::END_HEADERS)) {
+   532     5x              $this->continuing = $frame->stream;
    533
+   534     5x              return;
    535                 }
    536
+   537   225x          $this->continuing = null;
+   538   225x          $fields = $this->hpack->decode($this->block);
+   539   224x          $this->block = '';
+   540   224x          $stream = $this->stream($frame->stream);
    541
+   542   224x          if ($stream instanceof Stream) {
+   543   224x              $stream->answered = true;
    544
    545                     try {
+   546   224x                  $this->fields($stream, $fields);
+   547    22x              } catch (Malformed $error) {
+   548    21x                  $this->streamError($stream->id, ErrorCode::ProtocolError, $error);
    549                     }
    550                 }
    551             }
    552
    553             /** @param ?list<array{string, string}> $fields */
+   554   224x      private function fields(Stream $stream, ?array $fields): void
    555             {
+   556   224x          if ($fields === null) {
+   557     1x              throw new Malformed(sprintf('the response header fields are larger than %d bytes', self::MAX_BLOCK));
    558                 }
    559
+   560   224x          if (count($fields) > self::MAX_FIELDS) {
+   561     1x              throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
    562                 }
    563
+   564   224x          if ($stream->sink instanceof BodySink) {
+   565     3x              if (!$this->blockEnds) {
+   566     1x                  throw new Malformed('the response trailers do not end the stream');
    567                     }
    568
+   569     2x              ResponseFields::trailers($fields);
+   570     1x              $this->end($stream);
    571
+   572     1x              return;
    573                 }
    574
+   575   224x          [$status, $headers] = ResponseFields::check($fields);
    576
+   577   224x          if ($status < 200) {
+   578     3x              if ($this->blockEnds) {
+   579     1x                  throw new Malformed(sprintf('the stream ended with the informational status %d', $status));
    580                     }
    581
+   582     2x              return;
    583                 }
    584
+   585   223x          $stream->status = $status;
+   586   223x          $stream->fields = $headers;
+   587   223x          $stream->expected = ResponseFields::contentLength($headers);
    588
+   589   223x          $opened = false;
    590
    591                 try {
+   592   223x              $stream->sink = ($stream->sinkFor)($status, $headers);
+   593   221x              $opened = true;
+   594     3x          } catch (Malformed $error) {
+   595     2x              $opened = true;
+   596     2x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    597
+   598     2x              return;
    599                 } finally {
+   600   223x              if (!$opened) {
+   601     1x                  $this->unstored($stream);
    602                     }
    603                 }
    604
+   605   221x          if ($this->blockEnds) {
+   606    57x              $this->end($stream);
    607                 }
    608             }
    609
+   610   217x      private static function bodiless(Stream $stream): bool
    611             {
+   612   217x          return $stream->head || $stream->status === 204 || $stream->status === 304;
    613             }
    614
+   615   208x      private function end(Stream $stream): void
    616             {
+   617   208x          if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
+   618     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)));
    619
+   620     1x              return;
    621                 }
    622
+   623   208x          $stream->ended = true;
    624             }
    625
+   626    16x      private function onReset(Frame $frame): void
    627             {
+   628    16x          $this->opened($frame->stream);
+   629    16x          $stream = $this->stream($frame->stream);
    630
+   631    16x          if ($stream instanceof Stream) {
+   632    16x              $code = Frames::parseRst($frame);
+   633    16x              $begun = $stream->answered;
+   634    16x              $stream->answered = true;
+   635    16x              $stream->error = match (true) {
+   636    16x                  $code !== ErrorCode::RefusedStream => new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true),
+   637    12x                  $begun => new Failure(NetworkFailure::Closed, 'the server reset the HTTP/2 stream with REFUSED_STREAM after it had begun to answer, so sending the request again may repeat its effect', true),
+   638     9x                  default => new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request'),
    639                     };
    640                 }
    641             }
    642
+   643   257x      private function onSettings(Frame $frame): void
    644             {
+   645   257x          $this->control();
    646
+   647   257x          if ($frame->has(Frame::ACK)) {
+   648     1x              return;
    649                 }
    650
+   651   257x          foreach (Frames::parseSettings($frame) as $id => $value) {
+   652    32x              match (Setting::tryFrom($id)) {
+   653    32x                  Setting::HeaderTableSize => $this->hpack->resize($value),
+   654    32x                  Setting::EnablePush => $value > 1 ? throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_ENABLE_PUSH %d, which is neither 0 nor 1', $value)) : null,
+   655    31x                  Setting::MaxConcurrentStreams => $this->limitTo($value),
+   656    17x                  Setting::InitialWindowSize => $this->window($value),
+   657     5x                  Setting::MaxHeaderListSize => $this->maxHeaderList = $value,
+   658     4x                  Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
+   659     1x                  default => null,
    660                     };
    661                 }
    662
+   663   257x          $this->reply(Frames::settings([], true));
    664             }
    665
+   666    15x      private function limitTo(int $value): void
    667             {
+   668    15x          $this->maxStreams = $value;
    669
+   670    15x          if ($this->onLimit instanceof Closure) {
+   671    14x              ($this->onLimit)();
    672                 }
    673             }
    674
+   675    13x      private function window(int $value): void
    676             {
+   677    13x          if ($value > self::MAX_WINDOW) {
+   678     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent SETTINGS_INITIAL_WINDOW_SIZE %d, above 2^31 - 1', $value));
    679                 }
    680
+   681    12x          $delta = $value - $this->initialWindow;
+   682    12x          $this->initialWindow = $value;
    683
+   684    12x          foreach ($this->streams as $stream) {
+   685    12x              if (($stream->sendWindow += $delta) > self::MAX_WINDOW) {
+   686     1x                  throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server raised the window of stream %d above 2^31 - 1 with SETTINGS_INITIAL_WINDOW_SIZE', $stream->id));
    687                     }
    688                 }
    689             }
    690
+   691     5x      private function onPing(Frame $frame): void
    692             {
+   693     5x          $this->control();
    694
+   695     5x          if (!$frame->has(Frame::ACK)) {
+   696     5x              $this->reply(Frames::ping($frame->payload, true));
    697                 }
    698             }
    699
+   700   258x      private function control(): void
    701             {
+   702   258x          $now = hrtime(true);
    703
+   704   258x          if ($now - $this->controlSince > 1_000_000_000) {
+   705   258x              $this->controlSince = $now;
+   706   258x              $this->controlFrames = 0;
    707                 }
    708
+   709   258x          if (++$this->controlFrames > self::MAX_CONTROL_FRAMES) {
+   710     2x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING, SETTINGS or invalid stream frames in one second', self::MAX_CONTROL_FRAMES));
    711                 }
    712             }
    713
+   714    12x      private function onGoaway(Frame $frame): void
    715             {
+   716    12x          [$last, $code] = Frames::parseGoaway($frame);
+   717    12x          $this->lastStream = min($last, $this->lastStream ?? $last);
+   718    12x          $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);
    719
+   720    12x          foreach ($this->streams as $stream) {
+   721     8x              if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
+   722     6x                  $stream->error = $this->goingAway($stream->answered);
    723                     }
    724                 }
    725             }
    726
+   727     7x      private function goingAway(bool $begun = false): Unprocessed|Failure
    728             {
+   729     7x          return $begun
+   730     1x              ? new Failure(NetworkFailure::Closed, sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', $this->goaway), true)
+   731     7x              : new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    732             }
    733
+   734    15x      private function onWindowUpdate(Frame $frame): void
    735             {
+   736    15x          $increment = Frames::parseWindowUpdate($frame);
    737
+   738    15x          if ($frame->stream === 0) {
+   739    11x              if ($increment === 0) {
+   740     1x                  throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent a connection WINDOW_UPDATE of 0');
    741                     }
    742
+   743    10x              $this->sendWindow += $increment;
    744
+   745    10x              if ($this->sendWindow > self::MAX_WINDOW) {
+   746     1x                  throw new ProtocolError(ErrorCode::FlowControlError, 'the server raised the connection window above 2^31 - 1');
    747                     }
    748
+   749     9x              return;
    750                 }
    751
+   752     7x          $this->opened($frame->stream);
+   753     7x          $stream = $this->stream($frame->stream);
    754
+   755     7x          if (!$stream instanceof Stream) {
+   756     1x              return;
    757                 }
    758
+   759     6x          $stream->sendWindow += $increment;
    760
+   761     6x          if ($increment === 0) {
+   762     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent a WINDOW_UPDATE of 0 on stream %d', $stream->id)));
+   763     5x          } elseif ($stream->sendWindow > self::MAX_WINDOW) {
+   764     1x              $this->streamError($stream->id, ErrorCode::FlowControlError, new Malformed(sprintf('the server raised the window of stream %d above 2^31 - 1', $stream->id)));
    765                 }
    766             }
    767
+   768   166x      private function unackedOn(int $id, int $length): int
    769             {
+   770   166x          if (isset($this->streams[$id])) {
+   771   166x              return $this->streams[$id]->unacked += $length;
    772                 }
    773
+   774     4x          return isset($this->closed[$id]) ? $this->closed[$id] += $length : 0;
    775             }
    776
+   777   238x      private function opened(int $id): void
    778             {
+   779   238x          if ($id >= $this->nextId || $id % 2 === 0) {
+   780     1x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a frame on stream %d, which the client never opened', $id));
    781                 }
    782             }
    783
+   784   234x      private function stream(int $id): ?Stream
    785             {
+   786   234x          $stream = $this->streams[$id] ?? null;
    787
+   788   234x          return $stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable ? $stream : null;
    789             }
    790
+   791    35x      private function streamError(int $id, ErrorCode $code, Throwable $error): void
    792             {
+   793    35x          $this->control();
+   794    35x          $stream = $this->streams[$id] ?? null;
    795
+   796    35x          if ($stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable) {
+   797    35x              $stream->error = $error;
    798                 }
    799
+   800    35x          $this->reply(Frames::rst($id, $code));
    801             }
    802
+   803     4x      private function unstored(Stream $stream): void
    804             {
+   805     4x          if (!$stream->ended && !$stream->error instanceof Throwable) {
+   806     4x              $stream->error = BodySink::interrupted();
+   807     4x              $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    808                 }
    809             }
    810
+   811   270x      private function cancel(Stream $stream): void
    812             {
+   813   270x          if ($stream->id === 0 || $stream->ended || $stream->error instanceof Throwable) {
+   814   259x              return;
    815                 }
    816
+   817    25x          $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');
+   818    25x          $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    819             }
    820
+   821    34x      private function broken(string $why, bool $dead = false): void
    822             {
+   823    34x          $this->open = false;
+   824    34x          $this->connection->reusable = false;
    825
+   826    34x          foreach ($this->streams as $stream) {
+   827    26x              if (!$stream->ended && !$stream->error instanceof Throwable) {
+   828    25x                  $stream->error = new Failure(NetworkFailure::Closed, $why, $this->sent($stream), $dead && !$stream->answered);
    829                     }
    830                 }
    831             }
    832
+   833    21x      private function fail(ProtocolError $error): void
    834             {
+   835    21x          $this->broken(sprintf('the HTTP/2 connection closed after a protocol error: %s', $error->getMessage()));
+   836    21x          $this->reply(Frames::goaway(0, $error->error));
    837             }
    838         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
