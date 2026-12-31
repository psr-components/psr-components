[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http2/Session.php`

**100.0%** of lines covered: 345 of 345.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Http2/Session.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
    103             private bool $flushing = false;
    104
    105             private readonly Condition $waiters;
    106
    107             private readonly Condition $flushed;
    108
+   109   300x      public function __construct(
    110                 private readonly Connection $connection,
    111                 private readonly HpackCodec $hpack = new Hpack(),
    112                 private readonly FrameCodec $frames = new Frames(),
    113                 private readonly ?Closure $onLimit = null,
    114             ) {
+   115   300x          $this->outbox = self::PREFACE
+   116   300x              . $this->frames->encode(Frames::settings([
+   117   300x                  Setting::HeaderTableSize->value => 4096,
+   118   300x                  Setting::EnablePush->value => 0,
+   119   300x                  Setting::InitialWindowSize->value => self::STREAM_WINDOW,
+   120   300x                  Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
+   121   300x              ]))
+   122   300x              . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
+   123   300x          $this->queued = strlen($this->outbox);
+   124   300x          $this->waiters = new Condition();
+   125   300x          $this->flushed = new Condition();
    126             }
    127
    128             /**
    129              * @param list<array{string, string}> $fields
    130              * @param Closure(): ?string $body
    131              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
    132              * @return array{int, list<array{string, string}>, BodySink}
    133              */
    134             #[Override]
+   135   285x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
    136             {
+   137   285x          $stream = new Stream($head, $sinkFor);
    138
    139                 try {
+   140   285x              $this->transmit($stream, $fields, $body, $deadline);
+   141   271x              $this->await(static fn(): bool => $stream->ended || $stream->error instanceof Throwable, $deadline);
    142
+   143   238x              if ($stream->error instanceof Throwable) {
+   144    67x                  throw $stream->error;
    145                     }
    146
+   147   214x              return [(int) $stream->status, $stream->fields, $stream->sink ?? throw new Malformed('the response ended without a body')];
+   148   127x          } catch (ProtocolError $error) {
+   149    20x              $this->fail($error);
    150
+   151    20x              throw $error;
+   152   109x          } catch (Failure $failure) {
+   153    45x              throw $stream->error instanceof Failure ? $stream->error : new Failure($failure->failure, $failure->getMessage(), $failure->sent ?? $stream->id > 0, $failure->stale, $failure);
    154                 } finally {
+   155   285x              $this->cancel($stream);
+   156   285x              unset($this->streams[$stream->id]);
+   157   285x              $this->closed[$stream->id] = $stream->unacked;
+   158   285x              $this->closed = array_slice($this->closed, -self::RECENT_STREAMS, null, true);
    159                 }
    160             }
    161
    162             #[Override]
+   163     6x      public function streams(): int
    164             {
+   165     6x          return count($this->streams);
    166             }
    167
    168             #[Override]
+   169    62x      public function limit(): int
    170             {
+   171    62x          return $this->maxStreams;
    172             }
    173
    174             #[Override]
+   175   223x      public function draining(): bool
    176             {
+   177   223x          return $this->lastStream !== null;
    178             }
    179
    180             #[Override]
+   181   241x      public function closed(): bool
    182             {
+   183   241x          return !$this->open;
    184             }
    185
    186             #[Override]
+   187   249x      public function alive(): bool
    188             {
    189                 try {
+   190   249x              for ($reads = 0; $this->open && $reads < self::IDLE_READS && ($data = $this->connection->available()) !== ''; ++$reads) {
+   191    18x                  if ($data === null) {
+   192     6x                      $this->broken('the server closed the HTTP/2 connection');
    193
+   194     6x                      break;
    195                         }
    196
+   197    15x                  $this->feed($data);
    198                     }
+   199     2x          } catch (ProtocolError $error) {
+   200     1x              $this->fail($error);
    201                 }
    202
+   203   248x          return $this->open && $this->lastStream === null;
    204             }
    205
    206             /**
    207              * @param list<array{string, string}> $fields
    208              * @param Closure(): ?string $body
    209              */
+   210   285x      private function transmit(Stream $stream, array $fields, Closure $body, Deadline $deadline): void
    211             {
+   212   285x          $pending = $body();
+   213   281x          $this->open($stream, $fields, $pending === null, $deadline);
    214
+   215   277x          if ($pending === null) {
+   216   232x              return;
    217                 }
    218
+   219    61x          while (($chunk = $body()) !== null) {
+   220    21x              if (!$this->data($stream, $pending, false, $deadline)) {
+   221     1x                  return;
    222                     }
    223
+   224    16x              $pending = $chunk;
    225                 }
    226
+   227    46x          $this->data($stream, $pending, true, $deadline);
    228             }
    229
    230             /** @param list<array{string, string}> $fields */
+   231   281x      private function open(Stream $stream, array $fields, bool $end, Deadline $deadline): void
    232             {
+   233   281x          if (!$this->open) {
+   234     1x              throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
    235                 }
    236
+   237   280x          if ($this->lastStream !== null) {
+   238     1x              throw $this->goingAway();
    239                 }
    240
+   241   279x          Oversized::check($fields, $this->maxHeaderList, 'SETTINGS_MAX_HEADER_LIST_SIZE');
+   242   278x          $stream->id = $this->nextId;
+   243   278x          $stream->sendWindow = $this->initialWindow;
+   244   278x          $stream->startsAt = $this->queued;
+   245   278x          $this->nextId += 2;
+   246   278x          $this->streams[$stream->id] = $stream;
+   247   278x          $out = '';
    248
+   249   278x          foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
+   250   278x              $out .= $this->frames->encode($frame);
    251                 }
    252
+   253   278x          $this->queue($out);
    254
+   255   278x          if ($end && count($this->streams) > 1) {
+   256    40x              Task::pass();
    257                 }
    258
+   259   278x          $this->flush($deadline);
    260             }
    261
+   262    60x      private function data(Stream $stream, string $bytes, bool $end, Deadline $deadline): bool
    263             {
+   264    60x          while ($bytes !== '') {
+   265    60x              $this->await(fn(): bool => $stream->ended || $stream->error instanceof Throwable || ($stream->sendWindow > 0 && $this->sendWindow > 0), $deadline);
    266
+   267    60x              if ($stream->ended) {
+   268     1x                  $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    269
+   270     1x                  return false;
    271                     }
    272
+   273    60x              if ($stream->error instanceof Throwable) {
+   274     1x                  return false;
    275                     }
    276
+   277    60x              $size = min(strlen($bytes), $this->maxFrameSize, $stream->sendWindow, $this->sendWindow);
+   278    60x              $piece = substr($bytes, 0, $size);
+   279    60x              $bytes = substr($bytes, $size);
+   280    60x              $stream->sendWindow -= $size;
+   281    60x              $this->sendWindow -= $size;
+   282    60x              $this->queue($this->frames->encode(Frames::data($stream->id, $piece, $end && $bytes === '')));
+   283    60x              $this->flush($deadline);
    284                 }
    285
+   286    54x          return true;
    287             }
    288
    289             /** @param Closure(): bool $done */
+   290   276x      private function await(Closure $done, Deadline $deadline): void
    291             {
+   292   276x          while (!$done()) {
+   293   276x              $this->take($deadline);
    294                 }
    295             }
    296
+   297   276x      private function take(Deadline $deadline): void
    298             {
+   299   276x          if ($this->reading) {
+   300    32x              if (!$this->waiters->wait($deadline->remaining())) {
+   301     1x                  throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    302                     }
    303
+   304    32x              return;
    305                 }
    306
+   307   276x          $this->reading = true;
    308
    309                 try {
+   310   276x              $this->pump($deadline);
    311                 } finally {
+   312   276x              $this->reading = false;
+   313   276x              $this->waiters->wakeAll();
    314                 }
    315             }
    316
+   317   285x      private function queue(string $bytes): void
    318             {
+   319   285x          $this->outbox .= $bytes;
+   320   285x          $this->queued += strlen($bytes);
    321             }
    322
+   323   281x      private function reply(Frame $frame): void
    324             {
+   325   281x          $this->queue($this->frames->encode($frame));
+   326   281x          $this->nudge();
    327             }
    328
+   329   278x      private function flush(Deadline $deadline): void
    330             {
+   331   278x          $until = $this->queued;
    332
    333                 try {
+   334   278x              while ($this->queued - strlen($this->outbox) < $until) {
+   335   278x                  if ($this->flushing) {
+   336     9x                      if (!$this->flushed->wait($deadline->remaining())) {
+   337     1x                          throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    338                             }
    339
+   340     8x                      continue;
    341                         }
    342
+   343   278x                  $this->flushing = true;
    344
    345                         try {
+   346   278x                      $this->connection->writeSome($this->outbox, $deadline);
    347                         } finally {
+   348   278x                      $this->flushing = false;
+   349   278x                      $this->flushed->wakeAll();
    350                         }
    351                     }
+   352    17x          } catch (Failure $failure) {
+   353    17x              if ($failure->failure !== NetworkFailure::Timeout) {
+   354    10x                  $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    355                     }
    356
+   357    17x              throw $failure;
    358                 }
    359             }
    360
+   361   284x      private function nudge(): void
    362             {
+   363   284x          if ($this->flushing) {
+   364     6x              return;
    365                 }
    366
    367                 try {
+   368   283x              $this->connection->drain($this->outbox);
+   369     1x          } catch (Failure) {
+   370     1x              $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    371                 }
    372             }
    373
+   374    34x      private function sent(Stream $stream): bool
    375             {
+   376    34x          return $stream->id > 0 && $this->queued - strlen($this->outbox) + $this->connection->uncounted > $stream->startsAt;
    377             }
    378
+   379   276x      private function pump(Deadline $deadline): void
    380             {
+   381   276x          $this->nudge();
    382
+   383   276x          if ($this->interrupted) {
+   384     3x              $this->feed('', true);
    385
+   386     3x              return;
    387                 }
    388
    389                 try {
+   390   276x              $data = $this->connection->read($deadline);
+   391    23x          } catch (Failure $failure) {
+   392    18x              if ($failure->failure === NetworkFailure::Closed) {
+   393     8x                  $this->broken($failure->getMessage(), true);
    394                     }
    395
+   396    18x              throw $failure;
    397                 }
    398
+   399   271x          if ($data === '') {
+   400     4x              $this->broken('the server closed the HTTP/2 connection before the response was complete', true);
    401
+   402     4x              return;
    403                 }
    404
+   405   271x          $this->feed($data, true);
    406             }
    407
+   408   279x      private function feed(string $data, bool $paced = false): void
    409             {
+   410   279x          $this->buffer .= $data;
+   411   279x          $offset = 0;
+   412   279x          $this->interrupted = true;
    413
    414                 try {
+   415   279x              while (true) {
+   416   279x                  if ($paced && $this->connection->budget->stored > Budget::BYTES) {
+   417     3x                      $this->connection->budget->pace();
    418                         }
    419
    420                         try {
+   421   279x                      $frame = $this->frames->decode($this->buffer, $offset, self::RECEIVE_FRAME_SIZE);
+   422     4x                  } catch (ProtocolError $error) {
+   423     4x                      if ($error->stream === null) {
+   424     2x                          throw $error;
    425                             }
    426
+   427     2x                      $this->streamError($error->stream, $error->error, new Malformed($error->getMessage()));
    428
+   429     2x                      continue;
    430                         }
    431
+   432   279x                  if (!$frame instanceof Frame) {
+   433   260x                      $this->interrupted = false;
    434
+   435   260x                      return;
    436                         }
    437
+   438   279x                  $this->dispatch($frame);
    439                     }
    440                 } finally {
+   441   279x              $this->buffer = substr($this->buffer, $offset);
    442                 }
    443             }
    444
+   445   279x      private function dispatch(Frame $frame): void
    446             {
+   447   279x          if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
+   448     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
    449                 }
    450
+   451   279x          match ($frame->type) {
+   452   279x              FrameType::Data => $this->onData($frame),
+   453   279x              FrameType::Headers => $this->onHeaders($frame),
+   454   275x              FrameType::Continuation => $this->onContinuation($frame),
+   455   275x              FrameType::RstStream => $this->onReset($frame),
+   456   275x              FrameType::Settings => $this->onSettings($frame),
+   457    49x              FrameType::Ping => $this->onPing($frame),
+   458    45x              FrameType::Goaway => $this->onGoaway($frame),
+   459    33x              FrameType::WindowUpdate => $this->onWindowUpdate($frame),
+   460     4x              FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
+   461     2x              default => null,
    462                 };
    463             }
    464
+   465   167x      private function onData(Frame $frame): void
    466             {
+   467   167x          $this->opened($frame->stream);
+   468   167x          $length = strlen($frame->payload);
+   469   167x          $this->unacked += $length;
    470
+   471   167x          if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
+   472     3x              $this->reply(Frames::windowUpdate(0, $this->unacked));
+   473     3x              $this->unacked = 0;
    474                 }
    475
+   476   167x          if ($this->unackedOn($frame->stream, $length) > self::STREAM_WINDOW) {
+   477     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent more DATA on stream %d than its window of %d bytes allows', $frame->stream, self::STREAM_WINDOW));
    478                 }
    479
+   480   167x          $stream = $this->stream($frame->stream);
    481
+   482   167x          if (!$stream instanceof Stream) {
+   483     7x              return;
    484                 }
    485
+   486   165x          $stream->answered = true;
    487
+   488   165x          if (!$stream->sink instanceof BodySink) {
+   489     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'));
    490
+   491     1x              return;
    492                 }
    493
+   494   165x          $bytes = Frames::unpad($frame);
+   495   165x          $stream->received += strlen($bytes);
    496
+   497   165x          if ($bytes !== '' && self::bodiless($stream)) {
+   498     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)));
    499
+   500     1x              return;
    501                 }
    502
+   503   165x          $stored = false;
    504
    505                 try {
+   506   165x              $stream->sink->push($bytes);
+   507   158x              $stored = true;
+   508     8x          } catch (Malformed $error) {
+   509     5x              $stored = true;
+   510     5x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    511
+   512     5x              return;
    513                 } finally {
+   514   165x              if (!$stored) {
+   515     3x                  $this->unstored($stream);
    516                     }
    517                 }
    518
+   519   158x          if ($frame->has(Frame::END_STREAM)) {
+   520   155x              $this->end($stream);
+   521    12x          } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
+   522     5x              $this->reply(Frames::windowUpdate($stream->id, $stream->unacked));
+   523     5x              $stream->unacked = 0;
    524                 }
    525             }
    526
+   527   235x      private function onHeaders(Frame $frame): void
    528             {
+   529   235x          $this->opened($frame->stream);
+   530   234x          $this->block = '';
+   531   234x          $this->continuations = 0;
+   532   234x          $this->blockEnds = $frame->has(Frame::END_STREAM);
+   533   234x          $this->append($frame, Frames::unpad($frame));
    534             }
    535
+   536     5x      private function onContinuation(Frame $frame): void
    537             {
+   538     5x          if ($this->continuing === null) {
+   539     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
    540                 }
    541
+   542     4x          if (++$this->continuations > self::MAX_CONTINUATIONS) {
+   543     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server split a header block over more than %d CONTINUATION frames', self::MAX_CONTINUATIONS));
    544                 }
    545
+   546     4x          $this->append($frame, $frame->payload);
    547             }
    548
+   549   234x      private function append(Frame $frame, string $piece): void
    550             {
+   551   234x          $this->block .= $piece;
    552
+   553   234x          if (strlen($this->block) > self::MAX_BLOCK) {
+   554     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent a header block larger than %d bytes', self::MAX_BLOCK));
    555                 }
    556
+   557   234x          if (!$frame->has(Frame::END_HEADERS)) {
+   558     5x              $this->continuing = $frame->stream;
    559
+   560     5x              return;
    561                 }
    562
+   563   231x          $this->continuing = null;
+   564   231x          $fields = $this->hpack->decode($this->block);
+   565   230x          $this->block = '';
+   566   230x          $stream = $this->stream($frame->stream);
    567
+   568   230x          if ($stream instanceof Stream) {
+   569   230x              $stream->answered = true;
    570
    571                     try {
+   572   230x                  $this->fields($stream, $fields);
+   573    22x              } catch (Malformed $error) {
+   574    21x                  $this->streamError($stream->id, ErrorCode::ProtocolError, $error);
    575                     }
    576                 }
    577             }
    578
    579             /** @param ?list<array{string, string}> $fields */
+   580   230x      private function fields(Stream $stream, ?array $fields): void
    581             {
+   582   230x          if ($fields === null) {
+   583     1x              throw new Malformed(sprintf('the response header fields are larger than %d bytes', self::MAX_BLOCK));
    584                 }
    585
+   586   230x          if (count($fields) > self::MAX_FIELDS) {
+   587     1x              throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
    588                 }
    589
+   590   230x          if ($stream->sink instanceof BodySink) {
+   591     3x              if (!$this->blockEnds) {
+   592     1x                  throw new Malformed('the response trailers do not end the stream');
    593                     }
    594
+   595     2x              ResponseFields::trailers($fields);
+   596     1x              $this->end($stream);
    597
+   598     1x              return;
    599                 }
    600
+   601   230x          [$status, $headers] = ResponseFields::check($fields);
    602
+   603   230x          if ($status < 200) {
+   604     3x              if ($this->blockEnds) {
+   605     1x                  throw new Malformed(sprintf('the stream ended with the informational status %d', $status));
    606                     }
    607
+   608     2x              return;
    609                 }
    610
+   611   229x          $stream->status = $status;
+   612   229x          $stream->fields = $headers;
+   613   229x          $stream->expected = ResponseFields::contentLength($headers);
    614
+   615   229x          $opened = false;
    616
    617                 try {
+   618   229x              $stream->sink = ($stream->sinkFor)($status, $headers);
+   619   227x              $opened = true;
+   620     3x          } catch (Malformed $error) {
+   621     2x              $opened = true;
+   622     2x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    623
+   624     2x              return;
    625                 } finally {
+   626   229x              if (!$opened) {
+   627     1x                  $this->unstored($stream);
    628                     }
    629                 }
    630
+   631   227x          if ($this->blockEnds) {
+   632    63x              $this->end($stream);
    633                 }
    634             }
    635
+   636   223x      private static function bodiless(Stream $stream): bool
    637             {
+   638   223x          return $stream->head || $stream->status === 204 || $stream->status === 304;
    639             }
    640
+   641   214x      private function end(Stream $stream): void
    642             {
+   643   214x          if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
+   644     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)));
    645
+   646     1x              return;
    647                 }
    648
+   649   214x          $stream->ended = true;
    650             }
    651
+   652    16x      private function onReset(Frame $frame): void
    653             {
+   654    16x          $this->opened($frame->stream);
+   655    16x          $stream = $this->stream($frame->stream);
    656
+   657    16x          if ($stream instanceof Stream) {
+   658    16x              $code = Frames::parseRst($frame);
+   659    16x              $begun = $stream->answered;
+   660    16x              $stream->answered = true;
+   661    16x              $stream->error = match (true) {
+   662    16x                  $code !== ErrorCode::RefusedStream => new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true),
+   663    12x                  $begun => new Failure(NetworkFailure::Closed, 'the server reset the HTTP/2 stream with REFUSED_STREAM after it had begun to answer, so sending the request again may repeat its effect', true),
+   664     9x                  default => new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request'),
    665                     };
    666                 }
    667             }
    668
+   669   272x      private function onSettings(Frame $frame): void
    670             {
+   671   272x          $this->control();
    672
+   673   272x          if ($frame->has(Frame::ACK)) {
+   674     1x              return;
    675                 }
    676
+   677   272x          foreach (Frames::parseSettings($frame) as $id => $value) {
+   678    46x              match (Setting::tryFrom($id)) {
+   679    46x                  Setting::HeaderTableSize => $this->hpack->resize($value),
+   680    46x                  Setting::EnablePush => $value > 1 ? throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_ENABLE_PUSH %d, which is neither 0 nor 1', $value)) : null,
+   681    45x                  Setting::MaxConcurrentStreams => $this->limitTo($value),
+   682    31x                  Setting::InitialWindowSize => $this->window($value),
+   683     5x                  Setting::MaxHeaderListSize => $this->maxHeaderList = $value,
+   684     4x                  Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
+   685     1x                  default => null,
    686                     };
    687                 }
    688
+   689   272x          $this->reply(Frames::settings([], true));
    690             }
    691
+   692    15x      private function limitTo(int $value): void
    693             {
+   694    15x          $this->maxStreams = $value;
    695
+   696    15x          if ($this->onLimit instanceof Closure) {
+   697    14x              ($this->onLimit)();
    698                 }
    699             }
    700
+   701    27x      private function window(int $value): void
    702             {
+   703    27x          if ($value > self::MAX_WINDOW) {
+   704     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent SETTINGS_INITIAL_WINDOW_SIZE %d, above 2^31 - 1', $value));
    705                 }
    706
+   707    26x          $delta = $value - $this->initialWindow;
+   708    26x          $this->initialWindow = $value;
    709
+   710    26x          foreach ($this->streams as $stream) {
+   711    26x              if (($stream->sendWindow += $delta) > self::MAX_WINDOW) {
+   712     1x                  throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server raised the window of stream %d above 2^31 - 1 with SETTINGS_INITIAL_WINDOW_SIZE', $stream->id));
    713                     }
    714                 }
    715             }
    716
+   717     8x      private function onPing(Frame $frame): void
    718             {
+   719     8x          $this->control();
    720
+   721     8x          if (!$frame->has(Frame::ACK)) {
+   722     8x              $this->reply(Frames::ping($frame->payload, true));
    723                 }
    724             }
    725
+   726   273x      private function control(): void
    727             {
+   728   273x          $now = hrtime(true);
    729
+   730   273x          if ($now - $this->controlSince > 1_000_000_000) {
+   731   273x              $this->controlSince = $now;
+   732   273x              $this->controlFrames = 0;
    733                 }
    734
+   735   273x          if (++$this->controlFrames > self::MAX_CONTROL_FRAMES) {
+   736     2x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING, SETTINGS or invalid stream frames in one second', self::MAX_CONTROL_FRAMES));
    737                 }
    738             }
    739
+   740    12x      private function onGoaway(Frame $frame): void
    741             {
+   742    12x          [$last, $code] = Frames::parseGoaway($frame);
+   743    12x          $this->lastStream = min($last, $this->lastStream ?? $last);
+   744    12x          $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);
    745
+   746    12x          foreach ($this->streams as $stream) {
+   747     8x              if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
+   748     6x                  $stream->error = $this->goingAway($stream->answered);
    749                     }
    750                 }
    751             }
    752
+   753     7x      private function goingAway(bool $begun = false): Unprocessed|Failure
    754             {
+   755     7x          return $begun
+   756     1x              ? new Failure(NetworkFailure::Closed, sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', $this->goaway), true)
+   757     7x              : new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    758             }
    759
+   760    29x      private function onWindowUpdate(Frame $frame): void
    761             {
+   762    29x          $increment = Frames::parseWindowUpdate($frame);
    763
+   764    29x          if ($frame->stream === 0) {
+   765    25x              if ($increment === 0) {
+   766     1x                  throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent a connection WINDOW_UPDATE of 0');
    767                     }
    768
+   769    24x              $this->sendWindow += $increment;
    770
+   771    24x              if ($this->sendWindow > self::MAX_WINDOW) {
+   772     1x                  throw new ProtocolError(ErrorCode::FlowControlError, 'the server raised the connection window above 2^31 - 1');
    773                     }
    774
+   775    23x              return;
    776                 }
    777
+   778     7x          $this->opened($frame->stream);
+   779     7x          $stream = $this->stream($frame->stream);
    780
+   781     7x          if (!$stream instanceof Stream) {
+   782     1x              return;
    783                 }
    784
+   785     6x          $stream->sendWindow += $increment;
    786
+   787     6x          if ($increment === 0) {
+   788     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent a WINDOW_UPDATE of 0 on stream %d', $stream->id)));
+   789     5x          } elseif ($stream->sendWindow > self::MAX_WINDOW) {
+   790     1x              $this->streamError($stream->id, ErrorCode::FlowControlError, new Malformed(sprintf('the server raised the window of stream %d above 2^31 - 1', $stream->id)));
    791                 }
    792             }
    793
+   794   167x      private function unackedOn(int $id, int $length): int
    795             {
+   796   167x          if (isset($this->streams[$id])) {
+   797   167x              return $this->streams[$id]->unacked += $length;
    798                 }
    799
+   800     4x          return isset($this->closed[$id]) ? $this->closed[$id] += $length : 0;
    801             }
    802
+   803   244x      private function opened(int $id): void
    804             {
+   805   244x          if ($id >= $this->nextId || $id % 2 === 0) {
+   806     1x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a frame on stream %d, which the client never opened', $id));
    807                 }
    808             }
    809
+   810   240x      private function stream(int $id): ?Stream
    811             {
+   812   240x          $stream = $this->streams[$id] ?? null;
    813
+   814   240x          return $stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable ? $stream : null;
    815             }
    816
+   817    35x      private function streamError(int $id, ErrorCode $code, Throwable $error): void
    818             {
+   819    35x          $this->control();
+   820    35x          $stream = $this->streams[$id] ?? null;
    821
+   822    35x          if ($stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable) {
+   823    35x              $stream->error = $error;
    824                 }
    825
+   826    35x          $this->reply(Frames::rst($id, $code));
    827             }
    828
+   829     4x      private function unstored(Stream $stream): void
    830             {
+   831     4x          if (!$stream->ended && !$stream->error instanceof Throwable) {
+   832     4x              $stream->error = BodySink::interrupted();
+   833     4x              $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    834                 }
    835             }
    836
+   837   285x      private function cancel(Stream $stream): void
    838             {
+   839   285x          if ($stream->id === 0 || $stream->ended || $stream->error instanceof Throwable) {
+   840   272x              return;
    841                 }
    842
+   843    29x          $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');
+   844    29x          $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    845             }
    846
+   847    43x      private function broken(string $why, bool $dead = false): void
    848             {
+   849    43x          $this->open = false;
+   850    43x          $this->connection->reusable = false;
    851
+   852    43x          foreach ($this->streams as $stream) {
+   853    35x              if (!$stream->ended && !$stream->error instanceof Throwable) {
+   854    34x                  $stream->error = new Failure(NetworkFailure::Closed, $why, $this->sent($stream), $dead && !$stream->answered);
    855                     }
    856                 }
    857
+   858    43x          if ($dead) {
+   859    16x              $this->connection->close();
    860                 }
    861             }
    862
+   863    21x      private function fail(ProtocolError $error): void
    864             {
+   865    21x          $this->broken(sprintf('the HTTP/2 connection closed after a protocol error: %s', $error->getMessage()));
+   866    21x          $this->reply(Frames::goaway(0, $error->error));
    867             }
    868         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
