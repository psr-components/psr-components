[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http2/Session.php`

**100.0%** of lines covered: 322 of 322.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Http2/Session.php) at `dafbbc2`

## Uncovered lines

None.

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
     10         use PsrComponents\Http\Client\Internal\BodySink;
     11         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     12         use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
     13         use PsrComponents\Http\Client\Internal\Http2\Hpack\HpackCodec;
     14         use PsrComponents\Http\Client\Internal\Io\Connection;
     15         use PsrComponents\Http\Client\Internal\Io\Deadline;
     16         use PsrComponents\Http\Client\Internal\Io\Failure;
     17         use PsrComponents\Http\Client\Internal\Io\Loop;
     18         use PsrComponents\Http\Client\NetworkFailure;
     19         use Throwable;
     20
     21         /**
     22          * @internal
     23          */
     24         final class Session
     25         {
     26             public const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
     27
     28             private const int STREAM_WINDOW = 4_194_304;
     29
     30             private const int CONNECTION_WINDOW = 16_777_216;
     31
     32             private const int DEFAULT_WINDOW = 65_535;
     33
     34             private const int MAX_WINDOW = 0x7fffffff;
     35
     36             private const int MAX_BLOCK = 65_536;
     37
     38             private const int RECEIVE_FRAME_SIZE = 16_384;
     39
     40             private const int MAX_FIELDS = 200;
     41
     42             private const int MAX_CONTROL_FRAMES = 100;
     43
     44             private const int MAX_CONTINUATIONS = 32;
     45
     46             private const int RECENT_STREAMS = 100;
     47
     48             private const int IDLE_READS = 16;
     49
     50             private int $maxStreams = 100;
     51
     52             private bool $open = true;
     53
     54             private int $nextId = 1;
     55
     56             /** @var array<int, Stream> */
     57             private array $streams = [];
     58
     59             private string $buffer = '';
     60
     61             private int $maxFrameSize = 16_384;
     62
     63             private int $initialWindow = self::DEFAULT_WINDOW;
     64
     65             private int $sendWindow = self::DEFAULT_WINDOW;
     66
     67             private int $unacked = 0;
     68
     69             private ?int $continuing = null;
     70
     71             private int $continuations = 0;
     72
     73             /** @var array<int, Stream> */
     74             private array $closed = [];
     75
     76             private string $outbox;
     77
     78             private int $queued;
     79
     80             private string $block = '';
     81
     82             private bool $blockEnds = false;
     83
     84             private ?int $lastStream = null;
     85
     86             private string $goaway = '';
     87
     88             private int $controlSince = 0;
     89
     90             private int $controlFrames = 0;
     91
     92             /**
     93              * @psalm-var Fiber|null
     94              * @phpstan-var Fiber<mixed, mixed, mixed, mixed>|null
     95              */
     96             private ?Fiber $reader = null;
     97
     98             /**
     99              * @psalm-var array<int, Fiber>
    100              * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
    101              */
    102             private array $parked = [];
    103
+   104   228x      public function __construct(
    105                 private readonly Connection $connection,
    106                 private readonly HpackCodec $hpack = new Hpack(),
    107                 private readonly FrameCodec $frames = new Frames(),
    108                 private readonly ?Closure $onLimit = null,
    109             ) {
+   110   228x          $this->outbox = self::PREFACE
+   111   228x              . $this->frames->encode(Frames::settings([
+   112   228x                  Setting::HeaderTableSize->value => 4096,
+   113   228x                  Setting::EnablePush->value => 0,
+   114   228x                  Setting::InitialWindowSize->value => self::STREAM_WINDOW,
+   115   228x                  Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
+   116   228x              ]))
+   117   228x              . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
+   118   228x          $this->queued = strlen($this->outbox);
    119             }
    120
    121             /**
    122              * @param list<array{string, string}> $fields
    123              * @param Closure(): ?string $body
    124              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
    125              * @return array{int, list<array{string, string}>, BodySink}
    126              */
+   127   220x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
    128             {
+   129   220x          $stream = new Stream($head, $sinkFor);
    130
    131                 try {
+   132   220x              $this->transmit($stream, $fields, $body, $deadline);
+   133   211x              $this->await(static fn(): bool => $stream->ended || $stream->error instanceof Throwable, $deadline);
    134
+   135   190x              if ($stream->error instanceof Throwable) {
+   136    55x                  throw $stream->error;
    137                     }
    138
+   139   174x              return [(int) $stream->status, $stream->fields, $stream->sink ?? throw new Malformed('the response ended without a body')];
+   140    90x          } catch (ProtocolError $error) {
+   141    20x              $this->fail($error);
    142
+   143    20x              throw $error;
+   144    72x          } catch (Failure $failure) {
+   145    17x              $error = $stream->error instanceof Failure ? $stream->error : new Failure($failure->failure, $failure->getMessage(), $failure->sent ?? $this->sent($stream), $failure->stale);
+   146    17x              $this->cancel($stream);
    147
+   148    17x              throw $error;
+   149    55x          } catch (Throwable $error) {
+   150    55x              $this->cancel($stream);
    151
+   152    55x              throw $error;
    153                 } finally {
+   154   220x              unset($this->streams[$stream->id]);
+   155   220x              $this->closed[$stream->id] = $stream;
+   156   220x              $this->closed = array_slice($this->closed, -self::RECENT_STREAMS, null, true);
    157                 }
    158             }
    159
+   160     1x      public function streams(): int
    161             {
+   162     1x          return count($this->streams);
    163             }
    164
+   165    54x      public function limit(): int
    166             {
+   167    54x          return $this->maxStreams;
    168             }
    169
+   170   189x      public function draining(): bool
    171             {
+   172   189x          return $this->lastStream !== null;
    173             }
    174
+   175   194x      public function closed(): bool
    176             {
+   177   194x          return !$this->open;
    178             }
    179
+   180   212x      public function alive(): bool
    181             {
    182                 try {
+   183   212x              for ($reads = 0; $this->open && $reads < self::IDLE_READS && ($data = $this->connection->available()) !== ''; ++$reads) {
+   184    13x                  if ($data === null) {
+   185     4x                      $this->broken('the server closed the HTTP/2 connection');
    186
+   187     4x                      break;
    188                         }
    189
+   190    10x                  $this->feed($data);
    191                     }
+   192     1x          } catch (ProtocolError $error) {
+   193     1x              $this->fail($error);
    194                 }
    195
+   196   212x          return $this->open && $this->lastStream === null;
    197             }
    198
    199             /**
    200              * @param list<array{string, string}> $fields
    201              * @param Closure(): ?string $body
    202              */
+   203   220x      private function transmit(Stream $stream, array $fields, Closure $body, Deadline $deadline): void
    204             {
+   205   220x          $pending = $body();
+   206   216x          $this->open($stream, $fields, $pending === null, $deadline);
    207
+   208   213x          if ($pending === null) {
+   209   173x              return;
    210                 }
    211
+   212    48x          while (($chunk = $body()) !== null) {
+   213     8x              if (!$this->data($stream, $pending, false, $deadline)) {
+   214     1x                  return;
    215                     }
    216
+   217     7x              $pending = $chunk;
    218                 }
    219
+   220    43x          $this->data($stream, $pending, true, $deadline);
    221             }
    222
    223             /** @param list<array{string, string}> $fields */
+   224   216x      private function open(Stream $stream, array $fields, bool $end, Deadline $deadline): void
    225             {
+   226   216x          if (!$this->open) {
+   227     1x              throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
    228                 }
    229
+   230   215x          if ($this->lastStream !== null) {
+   231     1x              throw $this->unprocessed();
    232                 }
    233
+   234   214x          $stream->id = $this->nextId;
+   235   214x          $stream->sendWindow = $this->initialWindow;
+   236   214x          $stream->startsAt = $this->queued;
+   237   214x          $this->nextId += 2;
+   238   214x          $this->streams[$stream->id] = $stream;
+   239   214x          $out = '';
    240
+   241   214x          foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
+   242   214x              $out .= $this->frames->encode($frame);
    243                 }
    244
+   245   214x          $this->queue($out);
    246
+   247   214x          if ($end) {
+   248   174x              Loop::active()?->share();
    249                 }
    250
+   251   214x          $this->flush($deadline);
    252             }
    253
+   254    47x      private function data(Stream $stream, string $bytes, bool $end, Deadline $deadline): bool
    255             {
+   256    47x          while ($bytes !== '') {
+   257    47x              $this->await(fn(): bool => $stream->ended || $stream->error instanceof Throwable || ($stream->sendWindow > 0 && $this->sendWindow > 0), $deadline);
    258
+   259    47x              if ($stream->ended) {
+   260     1x                  $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    261
+   262     1x                  return false;
    263                     }
    264
+   265    47x              if ($stream->error instanceof Throwable) {
+   266     1x                  return false;
    267                     }
    268
+   269    47x              $size = min(strlen($bytes), $this->maxFrameSize, $stream->sendWindow, $this->sendWindow);
+   270    47x              $piece = substr($bytes, 0, $size);
+   271    47x              $bytes = substr($bytes, $size);
+   272    47x              $stream->sendWindow -= $size;
+   273    47x              $this->sendWindow -= $size;
+   274    47x              $this->queue($this->frames->encode(Frames::data($stream->id, $piece, $end && $bytes === '')));
+   275    47x              $this->flush($deadline);
    276                 }
    277
+   278    45x          return true;
    279             }
    280
    281             /** @param Closure(): bool $done */
+   282   212x      private function await(Closure $done, Deadline $deadline): void
    283             {
+   284   212x          while (!$done()) {
+   285   212x              if ($this->reader instanceof Fiber) {
+   286    18x                  $this->park($deadline);
    287
+   288    17x                  continue;
    289                     }
    290
+   291   212x              $this->reader = Fiber::getCurrent();
    292
    293                     try {
+   294   212x                  $this->pump($deadline);
    295                     } finally {
+   296   212x                  $this->reader = null;
+   297   212x                  $this->wake();
    298                     }
    299                 }
    300             }
    301
+   302    18x      private function park(Deadline $deadline): void
    303             {
+   304    18x          $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/2 stream waits only inside Loop::run().');
+   305    18x          $id = spl_object_id($fiber);
+   306    18x          $this->parked[$id] = $fiber;
    307
    308                 try {
+   309    18x              if (!Loop::running()->park($deadline)) {
+   310     1x                  throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    311                     }
    312                 } finally {
+   313    18x              unset($this->parked[$id]);
    314                 }
    315             }
    316
+   317   212x      private function wake(): void
    318             {
+   319   212x          foreach ($this->parked as $fiber) {
+   320    18x              Loop::running()->wake($fiber);
    321                 }
    322             }
    323
+   324   217x      private function queue(string $bytes): void
    325             {
+   326   217x          $this->outbox .= $bytes;
+   327   217x          $this->queued += strlen($bytes);
    328             }
    329
+   330   215x      private function reply(Frame $frame): void
    331             {
+   332   215x          $this->queue($this->frames->encode($frame));
+   333   215x          $this->nudge();
    334             }
    335
+   336   214x      private function flush(Deadline $deadline): void
    337             {
+   338   214x          $until = $this->queued;
    339
    340                 try {
+   341   214x              while (true) {
+   342   214x                  $this->connection->drain($this->outbox);
    343
+   344   213x                  if ($this->queued - strlen($this->outbox) >= $until) {
+   345   213x                      return;
    346                         }
    347
+   348     3x                  $this->connection->writable($deadline);
    349                     }
+   350     3x          } catch (Failure $failure) {
+   351     3x              if ($failure->failure !== NetworkFailure::Timeout) {
+   352     1x                  $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    353                     }
    354
+   355     3x              throw $failure;
    356                 }
    357             }
    358
+   359   216x      private function nudge(): void
    360             {
    361                 try {
+   362   216x              $this->connection->drain($this->outbox);
+   363     2x          } catch (Failure) {
+   364     2x              $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
    365                 }
    366             }
    367
+   368    31x      private function sent(Stream $stream): bool
    369             {
+   370    31x          return $stream->id > 0 && $this->queued - strlen($this->outbox) > $stream->startsAt;
    371             }
    372
+   373   212x      private function pump(Deadline $deadline): void
    374             {
+   375   212x          $this->nudge();
+   376   212x          $data = $this->connection->read($deadline);
    377
+   378   211x          if ($data === '') {
+   379     4x              $this->broken('the server closed the HTTP/2 connection before the response was complete', true);
    380
+   381     4x              return;
    382                 }
    383
+   384   211x          $this->feed($data);
    385             }
    386
+   387   214x      private function feed(string $data): void
    388             {
+   389   214x          $this->buffer .= $data;
+   390   214x          $offset = 0;
    391
    392                 try {
+   393   214x              while (true) {
    394                         try {
+   395   214x                      $frame = $this->frames->decode($this->buffer, $offset, self::RECEIVE_FRAME_SIZE);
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
+   406   214x                  if (!$frame instanceof Frame) {
+   407   197x                      return;
    408                         }
    409
+   410   214x                  $this->dispatch($frame);
    411                     }
    412                 } finally {
+   413   214x              $this->buffer = substr($this->buffer, $offset);
    414                 }
    415             }
    416
+   417   214x      private function dispatch(Frame $frame): void
    418             {
+   419   214x          if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
+   420     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
    421                 }
    422
+   423   214x          match ($frame->type) {
+   424   214x              FrameType::Data => $this->onData($frame),
+   425   214x              FrameType::Headers => $this->onHeaders($frame),
+   426   214x              FrameType::Continuation => $this->onContinuation($frame),
+   427   214x              FrameType::RstStream => $this->onReset($frame),
+   428   214x              FrameType::Settings => $this->onSettings($frame),
+   429    30x              FrameType::Ping => $this->onPing($frame),
+   430    26x              FrameType::Goaway => $this->onGoaway($frame),
+   431    17x              FrameType::WindowUpdate => $this->onWindowUpdate($frame),
+   432     4x              FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
+   433     2x              default => null,
    434                 };
    435             }
    436
+   437   131x      private function onData(Frame $frame): void
    438             {
+   439   131x          $this->opened($frame->stream);
+   440   131x          $length = strlen($frame->payload);
+   441   131x          $this->unacked += $length;
    442
+   443   131x          if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
+   444     2x              $this->reply(Frames::windowUpdate(0, $this->unacked));
+   445     2x              $this->unacked = 0;
    446                 }
    447
+   448   131x          $known = $this->streams[$frame->stream] ?? $this->closed[$frame->stream] ?? null;
    449
+   450   131x          if ($known instanceof Stream && ($known->unacked += $length) > self::STREAM_WINDOW) {
+   451     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent more DATA on stream %d than its window of %d bytes allows', $frame->stream, self::STREAM_WINDOW));
    452                 }
    453
+   454   131x          $stream = $this->stream($frame->stream);
    455
+   456   131x          if (!$stream instanceof Stream) {
+   457     3x              return;
    458                 }
    459
+   460   130x          $stream->answered = true;
    461
+   462   130x          if (!$stream->sink instanceof BodySink) {
+   463     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'));
    464
+   465     1x              return;
    466                 }
    467
+   468   130x          $bytes = Frames::unpad($frame);
+   469   130x          $stream->received += strlen($bytes);
    470
+   471   130x          if ($bytes !== '' && self::bodiless($stream)) {
+   472     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)));
    473
+   474     1x              return;
    475                 }
    476
    477                 try {
+   478   130x              $stream->sink->push($bytes);
+   479     4x          } catch (Malformed $error) {
+   480     4x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    481
+   482     4x              return;
    483                 }
    484
+   485   126x          if ($frame->has(Frame::END_STREAM)) {
+   486   125x              $this->end($stream);
+   487     5x          } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
+   488     2x              $this->reply(Frames::windowUpdate($stream->id, $stream->unacked));
+   489     2x              $stream->unacked = 0;
    490                 }
    491             }
    492
+   493   186x      private function onHeaders(Frame $frame): void
    494             {
+   495   186x          $this->opened($frame->stream);
+   496   185x          $this->block = '';
+   497   185x          $this->continuations = 0;
+   498   185x          $this->blockEnds = $frame->has(Frame::END_STREAM);
+   499   185x          $this->append($frame, Frames::unpad($frame));
    500             }
    501
+   502     5x      private function onContinuation(Frame $frame): void
    503             {
+   504     5x          if ($this->continuing === null) {
+   505     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
    506                 }
    507
+   508     4x          if (++$this->continuations > self::MAX_CONTINUATIONS) {
+   509     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server split a header block over more than %d CONTINUATION frames', self::MAX_CONTINUATIONS));
    510                 }
    511
+   512     4x          $this->append($frame, $frame->payload);
    513             }
    514
+   515   185x      private function append(Frame $frame, string $piece): void
    516             {
+   517   185x          $this->block .= $piece;
    518
+   519   185x          if (strlen($this->block) > self::MAX_BLOCK) {
+   520     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent a header block larger than %d bytes', self::MAX_BLOCK));
    521                 }
    522
+   523   185x          if (!$frame->has(Frame::END_HEADERS)) {
+   524     5x              $this->continuing = $frame->stream;
    525
+   526     5x              return;
    527                 }
    528
+   529   182x          $this->continuing = null;
+   530   182x          $fields = $this->hpack->decode($this->block);
+   531   181x          $this->block = '';
+   532   181x          $stream = $this->stream($frame->stream);
    533
+   534   181x          if ($stream instanceof Stream) {
+   535   181x              $stream->answered = true;
    536
    537                     try {
+   538   181x                  $this->fields($stream, $fields);
+   539    21x              } catch (Malformed $error) {
+   540    21x                  $this->streamError($stream->id, ErrorCode::ProtocolError, $error);
    541                     }
    542                 }
    543             }
    544
    545             /** @param ?list<array{string, string}> $fields */
+   546   181x      private function fields(Stream $stream, ?array $fields): void
    547             {
+   548   181x          if ($fields === null) {
+   549     1x              throw new Malformed(sprintf('the response header fields are larger than %d bytes', self::MAX_BLOCK));
    550                 }
    551
+   552   181x          if (count($fields) > self::MAX_FIELDS) {
+   553     1x              throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
    554                 }
    555
+   556   181x          if ($stream->sink instanceof BodySink) {
+   557     3x              if (!$this->blockEnds) {
+   558     1x                  throw new Malformed('the response trailers do not end the stream');
    559                     }
    560
+   561     2x              ResponseFields::trailers($fields);
+   562     1x              $this->end($stream);
    563
+   564     1x              return;
    565                 }
    566
+   567   181x          [$status, $headers] = ResponseFields::check($fields);
    568
+   569   181x          if ($status < 200) {
+   570     2x              if ($this->blockEnds) {
+   571     1x                  throw new Malformed(sprintf('the stream ended with the informational status %d', $status));
    572                     }
    573
+   574     1x              return;
    575                 }
    576
+   577   181x          $stream->status = $status;
+   578   181x          $stream->fields = $headers;
+   579   181x          $stream->expected = self::contentLength($headers);
    580
    581                 try {
+   582   181x              $stream->sink = ($stream->sinkFor)($status, $headers);
+   583     1x          } catch (Malformed $error) {
+   584     1x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    585
+   586     1x              return;
    587                 }
    588
+   589   180x          if ($this->blockEnds) {
+   590    52x              $this->end($stream);
    591                 }
    592             }
    593
    594             /** @param list<array{string, string}> $headers */
+   595   181x      private static function contentLength(array $headers): ?int
    596             {
+   597   181x          $values = [];
    598
+   599   181x          foreach ($headers as [$name, $value]) {
+   600    70x              if ($name === 'content-length') {
+   601     4x                  $values[] = $value;
    602                     }
    603                 }
    604
+   605   181x          if ($values === []) {
+   606   179x              return null;
    607                 }
    608
+   609     4x          if (count(array_unique($values)) !== 1 || preg_match('/^[0-9]{1,18}$/', $values[0]) !== 1) {
+   610     1x              throw new Malformed(sprintf('the response has an invalid Content-Length: %s', implode(', ', $values)));
    611                 }
    612
+   613     3x          return (int) $values[0];
    614             }
    615
+   616   178x      private static function bodiless(Stream $stream): bool
    617             {
+   618   178x          return $stream->head || $stream->status === 204 || $stream->status === 304;
    619             }
    620
+   621   174x      private function end(Stream $stream): void
    622             {
+   623   174x          if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
+   624     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)));
    625
+   626     1x              return;
    627                 }
    628
+   629   174x          $stream->ended = true;
    630             }
    631
+   632    13x      private function onReset(Frame $frame): void
    633             {
+   634    13x          $this->opened($frame->stream);
+   635    13x          $stream = $this->stream($frame->stream);
    636
+   637    13x          if ($stream instanceof Stream) {
+   638    13x              $code = Frames::parseRst($frame);
+   639    13x              $stream->answered = true;
+   640    13x              $stream->error = $code === ErrorCode::RefusedStream
+   641     9x                  ? new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request')
+   642     4x                  : new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true);
    643                 }
    644             }
    645
+   646   211x      private function onSettings(Frame $frame): void
    647             {
+   648   211x          $this->control();
    649
+   650   211x          if ($frame->has(Frame::ACK)) {
+   651     1x              return;
    652                 }
    653
+   654   211x          foreach (Frames::parseSettings($frame) as $id => $value) {
+   655    25x              match (Setting::tryFrom($id)) {
+   656    25x                  Setting::HeaderTableSize => $this->hpack->resize($value),
+   657    25x                  Setting::EnablePush => $value > 1 ? throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_ENABLE_PUSH %d, which is neither 0 nor 1', $value)) : null,
+   658    24x                  Setting::MaxConcurrentStreams => $this->limitTo($value),
+   659    14x                  Setting::InitialWindowSize => $this->window($value),
+   660     4x                  Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
+   661     1x                  default => null,
    662                     };
    663                 }
    664
+   665   211x          $this->reply(Frames::settings([], true));
    666             }
    667
+   668    11x      private function limitTo(int $value): void
    669             {
+   670    11x          $this->maxStreams = $value;
    671
+   672    11x          if ($this->onLimit instanceof Closure) {
+   673    10x              ($this->onLimit)();
    674                 }
    675             }
    676
+   677    11x      private function window(int $value): void
    678             {
+   679    11x          if ($value > self::MAX_WINDOW) {
+   680     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent SETTINGS_INITIAL_WINDOW_SIZE %d, above 2^31 - 1', $value));
    681                 }
    682
+   683    10x          $delta = $value - $this->initialWindow;
+   684    10x          $this->initialWindow = $value;
    685
+   686    10x          foreach ($this->streams as $stream) {
+   687    10x              if (($stream->sendWindow += $delta) > self::MAX_WINDOW) {
+   688     1x                  throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server raised the window of stream %d above 2^31 - 1 with SETTINGS_INITIAL_WINDOW_SIZE', $stream->id));
    689                     }
    690                 }
    691             }
    692
+   693     5x      private function onPing(Frame $frame): void
    694             {
+   695     5x          $this->control();
    696
+   697     5x          if (!$frame->has(Frame::ACK)) {
+   698     5x              $this->reply(Frames::ping($frame->payload, true));
    699                 }
    700             }
    701
+   702   212x      private function control(): void
    703             {
+   704   212x          $now = hrtime(true);
    705
+   706   212x          if ($now - $this->controlSince > 1_000_000_000) {
+   707   212x              $this->controlSince = $now;
+   708   212x              $this->controlFrames = 0;
    709                 }
    710
+   711   212x          if (++$this->controlFrames > self::MAX_CONTROL_FRAMES) {
+   712     2x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING, SETTINGS or invalid stream frames in one second', self::MAX_CONTROL_FRAMES));
    713                 }
    714             }
    715
+   716     9x      private function onGoaway(Frame $frame): void
    717             {
+   718     9x          [$last, $code] = Frames::parseGoaway($frame);
+   719     9x          $this->lastStream = min($last, $this->lastStream ?? $last);
+   720     9x          $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);
    721
+   722     9x          foreach ($this->streams as $stream) {
+   723     7x              if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
+   724     5x                  $stream->error = $this->unprocessed();
    725                     }
    726                 }
    727             }
    728
+   729     6x      private function unprocessed(): Unprocessed
    730             {
+   731     6x          return new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    732             }
    733
+   734    13x      private function onWindowUpdate(Frame $frame): void
    735             {
+   736    13x          $increment = Frames::parseWindowUpdate($frame);
    737
+   738    13x          if ($frame->stream === 0) {
+   739     9x              if ($increment === 0) {
+   740     1x                  throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent a connection WINDOW_UPDATE of 0');
    741                     }
    742
+   743     8x              $this->sendWindow += $increment;
    744
+   745     8x              if ($this->sendWindow > self::MAX_WINDOW) {
+   746     1x                  throw new ProtocolError(ErrorCode::FlowControlError, 'the server raised the connection window above 2^31 - 1');
    747                     }
    748
+   749     7x              return;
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
+   768   195x      private function opened(int $id): void
    769             {
+   770   195x          if ($id >= $this->nextId || $id % 2 === 0) {
+   771     1x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a frame on stream %d, which the client never opened', $id));
    772                 }
    773             }
    774
+   775   191x      private function stream(int $id): ?Stream
    776             {
+   777   191x          $stream = $this->streams[$id] ?? null;
    778
+   779   191x          return $stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable ? $stream : null;
    780             }
    781
+   782    33x      private function streamError(int $id, ErrorCode $code, Throwable $error): void
    783             {
+   784    33x          $this->control();
+   785    33x          $stream = $this->streams[$id] ?? null;
    786
+   787    33x          if ($stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable) {
+   788    33x              $stream->error = $error;
    789                 }
    790
+   791    33x          $this->reply(Frames::rst($id, $code));
    792             }
    793
+   794    72x      private function cancel(Stream $stream): void
    795             {
+   796    72x          if ($stream->id === 0 || $stream->ended || $stream->error instanceof Throwable) {
+   797    62x              return;
    798                 }
    799
+   800    10x          $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');
+   801    10x          $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    802             }
    803
+   804    32x      private function broken(string $why, bool $dead = false): void
    805             {
+   806    32x          $this->open = false;
+   807    32x          $this->connection->reusable = false;
    808
+   809    32x          foreach ($this->streams as $stream) {
+   810    26x              if (!$stream->ended && !$stream->error instanceof Throwable) {
+   811    25x                  $stream->error = new Failure(NetworkFailure::Closed, $why, $this->sent($stream), $dead && !$stream->answered);
    812                     }
    813                 }
    814             }
    815
+   816    21x      private function fail(ProtocolError $error): void
    817             {
+   818    21x          $this->broken(sprintf('the HTTP/2 connection closed after a protocol error: %s', $error->getMessage()));
+   819    21x          $this->reply(Frames::goaway(0, $error->error));
    820             }
    821         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
