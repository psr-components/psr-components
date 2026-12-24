[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http2](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http2/Session.php`

**100.0%** of lines covered: 317 of 317.

[View on GitHub](https://github.com/psr-components/psr-components/blob/1741e75528b90388986d737c699fc60afe1018ee/packages/http-client/src/Internal/Http2/Session.php) at `1741e75`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+   111   244x      public function __construct(
    112                 private readonly Connection $connection,
    113                 private readonly HpackCodec $hpack = new Hpack(),
    114                 private readonly FrameCodec $frames = new Frames(),
    115                 private readonly ?Closure $onLimit = null,
    116             ) {
+   117   244x          $this->outbox = self::PREFACE
+   118   244x              . $this->frames->encode(Frames::settings([
+   119   244x                  Setting::HeaderTableSize->value => 4096,
+   120   244x                  Setting::EnablePush->value => 0,
+   121   244x                  Setting::InitialWindowSize->value => self::STREAM_WINDOW,
+   122   244x                  Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
+   123   244x              ]))
+   124   244x              . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
+   125   244x          $this->queued = strlen($this->outbox);
    126             }
    127
    128             /**
    129              * @param list<array{string, string}> $fields
    130              * @param Closure(): ?string $body
    131              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
    132              * @return array{int, list<array{string, string}>, BodySink}
    133              */
    134             #[Override]
+   135   236x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
    136             {
+   137   236x          $stream = new Stream($head, $sinkFor);
    138
    139                 try {
+   140   236x              $this->transmit($stream, $fields, $body, $deadline);
+   141   226x              $this->await(static fn(): bool => $stream->ended || $stream->error instanceof Throwable, $deadline);
    142
+   143   205x              if ($stream->error instanceof Throwable) {
+   144    55x                  throw $stream->error;
    145                     }
    146
+   147   189x              return [(int) $stream->status, $stream->fields, $stream->sink ?? throw new Malformed('the response ended without a body')];
+   148    90x          } catch (ProtocolError $error) {
+   149    20x              $this->fail($error);
    150
+   151    20x              throw $error;
+   152    72x          } catch (Failure $failure) {
+   153    17x              $error = $stream->error instanceof Failure ? $stream->error : new Failure($failure->failure, $failure->getMessage(), $failure->sent ?? $this->sent($stream), $failure->stale, $failure);
+   154    17x              $this->cancel($stream);
    155
+   156    17x              throw $error;
+   157    55x          } catch (Throwable $error) {
+   158    55x              $this->cancel($stream);
    159
+   160    55x              throw $error;
    161                 } finally {
+   162   235x              unset($this->streams[$stream->id]);
+   163   235x              $this->closed[$stream->id] = $stream->unacked;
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
+   187   210x      public function closed(): bool
    188             {
+   189   210x          return !$this->open;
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
+   216   236x      private function transmit(Stream $stream, array $fields, Closure $body, Deadline $deadline): void
    217             {
+   218   236x          $pending = $body();
+   219   232x          $this->open($stream, $fields, $pending === null, $deadline);
    220
+   221   228x          if ($pending === null) {
+   222   188x              return;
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
+   237   232x      private function open(Stream $stream, array $fields, bool $end, Deadline $deadline): void
    238             {
+   239   232x          if (!$this->open) {
+   240     1x              throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
    241                 }
    242
+   243   231x          if ($this->lastStream !== null) {
+   244     1x              throw $this->unprocessed();
    245                 }
    246
+   247   230x          Oversized::check($fields, $this->maxHeaderList, 'SETTINGS_MAX_HEADER_LIST_SIZE');
+   248   229x          $stream->id = $this->nextId;
+   249   229x          $stream->sendWindow = $this->initialWindow;
+   250   229x          $stream->startsAt = $this->queued;
+   251   229x          $this->nextId += 2;
+   252   229x          $this->streams[$stream->id] = $stream;
+   253   229x          $out = '';
    254
+   255   229x          foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
+   256   229x              $out .= $this->frames->encode($frame);
    257                 }
    258
+   259   229x          $this->queue($out);
    260
+   261   229x          if ($end) {
+   262   189x              Loop::active()?->share();
    263                 }
    264
+   265   229x          $this->flush($deadline);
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
+   296   227x      private function await(Closure $done, Deadline $deadline): void
    297             {
+   298   227x          while (!$done()) {
+   299   227x              if ($this->reader instanceof Fiber) {
+   300    18x                  $this->park($deadline);
    301
+   302    17x                  continue;
    303                     }
    304
+   305   227x              $this->reader = Fiber::getCurrent();
    306
    307                     try {
+   308   227x                  $this->pump($deadline);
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
+   327    17x              unset($this->parked[$id]);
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
+   338   232x      private function queue(string $bytes): void
    339             {
+   340   232x          $this->outbox .= $bytes;
+   341   232x          $this->queued += strlen($bytes);
    342             }
    343
+   344   230x      private function reply(Frame $frame): void
    345             {
+   346   230x          $this->queue($this->frames->encode($frame));
+   347   230x          $this->nudge();
    348             }
    349
+   350   229x      private function flush(Deadline $deadline): void
    351             {
+   352   229x          $until = $this->queued;
    353
    354                 try {
+   355   229x              while (true) {
+   356   229x                  $this->connection->drain($this->outbox);
    357
+   358   228x                  if ($this->queued - strlen($this->outbox) >= $until) {
+   359   228x                      return;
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
+   373   231x      private function nudge(): void
    374             {
    375                 try {
+   376   231x              $this->connection->drain($this->outbox);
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
+   387   227x      private function pump(Deadline $deadline): void
    388             {
+   389   227x          $this->nudge();
+   390   227x          $data = $this->connection->read($deadline);
    391
+   392   226x          if ($data === '') {
+   393     4x              $this->broken('the server closed the HTTP/2 connection before the response was complete', true);
    394
+   395     4x              return;
    396                 }
    397
+   398   226x          $this->feed($data);
    399             }
    400
+   401   230x      private function feed(string $data): void
    402             {
+   403   230x          $this->buffer .= $data;
+   404   230x          $offset = 0;
    405
    406                 try {
+   407   230x              while (true) {
    408                         try {
+   409   230x                      $frame = $this->frames->decode($this->buffer, $offset, self::RECEIVE_FRAME_SIZE);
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
+   420   230x                  if (!$frame instanceof Frame) {
+   421   213x                      return;
    422                         }
    423
+   424   230x                  $this->dispatch($frame);
    425                     }
    426                 } finally {
+   427   230x              $this->buffer = substr($this->buffer, $offset);
    428                 }
    429             }
    430
+   431   230x      private function dispatch(Frame $frame): void
    432             {
+   433   230x          if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
+   434     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
    435                 }
    436
+   437   230x          match ($frame->type) {
+   438   230x              FrameType::Data => $this->onData($frame),
+   439   230x              FrameType::Headers => $this->onHeaders($frame),
+   440   230x              FrameType::Continuation => $this->onContinuation($frame),
+   441   230x              FrameType::RstStream => $this->onReset($frame),
+   442   230x              FrameType::Settings => $this->onSettings($frame),
+   443    30x              FrameType::Ping => $this->onPing($frame),
+   444    26x              FrameType::Goaway => $this->onGoaway($frame),
+   445    17x              FrameType::WindowUpdate => $this->onWindowUpdate($frame),
+   446     4x              FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
+   447     2x              default => null,
    448                 };
    449             }
    450
+   451   144x      private function onData(Frame $frame): void
    452             {
+   453   144x          $this->opened($frame->stream);
+   454   144x          $length = strlen($frame->payload);
+   455   144x          $this->unacked += $length;
    456
+   457   144x          if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
+   458     2x              $this->reply(Frames::windowUpdate(0, $this->unacked));
+   459     2x              $this->unacked = 0;
    460                 }
    461
+   462   144x          if ($this->unackedOn($frame->stream, $length) > self::STREAM_WINDOW) {
+   463     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent more DATA on stream %d than its window of %d bytes allows', $frame->stream, self::STREAM_WINDOW));
    464                 }
    465
+   466   144x          $stream = $this->stream($frame->stream);
    467
+   468   144x          if (!$stream instanceof Stream) {
+   469     3x              return;
    470                 }
    471
+   472   143x          $stream->answered = true;
    473
+   474   143x          if (!$stream->sink instanceof BodySink) {
+   475     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'));
    476
+   477     1x              return;
    478                 }
    479
+   480   143x          $bytes = Frames::unpad($frame);
+   481   143x          $stream->received += strlen($bytes);
    482
+   483   143x          if ($bytes !== '' && self::bodiless($stream)) {
+   484     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)));
    485
+   486     1x              return;
    487                 }
    488
    489                 try {
+   490   143x              $stream->sink->push($bytes);
+   491     4x          } catch (Malformed $error) {
+   492     4x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    493
+   494     4x              return;
    495                 }
    496
+   497   139x          if ($frame->has(Frame::END_STREAM)) {
+   498   138x              $this->end($stream);
+   499     5x          } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
+   500     2x              $this->reply(Frames::windowUpdate($stream->id, $stream->unacked));
+   501     2x              $stream->unacked = 0;
    502                 }
    503             }
    504
+   505   201x      private function onHeaders(Frame $frame): void
    506             {
+   507   201x          $this->opened($frame->stream);
+   508   200x          $this->block = '';
+   509   200x          $this->continuations = 0;
+   510   200x          $this->blockEnds = $frame->has(Frame::END_STREAM);
+   511   200x          $this->append($frame, Frames::unpad($frame));
    512             }
    513
+   514     5x      private function onContinuation(Frame $frame): void
    515             {
+   516     5x          if ($this->continuing === null) {
+   517     1x              throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
    518                 }
    519
+   520     4x          if (++$this->continuations > self::MAX_CONTINUATIONS) {
+   521     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server split a header block over more than %d CONTINUATION frames', self::MAX_CONTINUATIONS));
    522                 }
    523
+   524     4x          $this->append($frame, $frame->payload);
    525             }
    526
+   527   200x      private function append(Frame $frame, string $piece): void
    528             {
+   529   200x          $this->block .= $piece;
    530
+   531   200x          if (strlen($this->block) > self::MAX_BLOCK) {
+   532     1x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent a header block larger than %d bytes', self::MAX_BLOCK));
    533                 }
    534
+   535   200x          if (!$frame->has(Frame::END_HEADERS)) {
+   536     5x              $this->continuing = $frame->stream;
    537
+   538     5x              return;
    539                 }
    540
+   541   197x          $this->continuing = null;
+   542   197x          $fields = $this->hpack->decode($this->block);
+   543   196x          $this->block = '';
+   544   196x          $stream = $this->stream($frame->stream);
    545
+   546   196x          if ($stream instanceof Stream) {
+   547   196x              $stream->answered = true;
    548
    549                     try {
+   550   196x                  $this->fields($stream, $fields);
+   551    21x              } catch (Malformed $error) {
+   552    21x                  $this->streamError($stream->id, ErrorCode::ProtocolError, $error);
    553                     }
    554                 }
    555             }
    556
    557             /** @param ?list<array{string, string}> $fields */
+   558   196x      private function fields(Stream $stream, ?array $fields): void
    559             {
+   560   196x          if ($fields === null) {
+   561     1x              throw new Malformed(sprintf('the response header fields are larger than %d bytes', self::MAX_BLOCK));
    562                 }
    563
+   564   196x          if (count($fields) > self::MAX_FIELDS) {
+   565     1x              throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
    566                 }
    567
+   568   196x          if ($stream->sink instanceof BodySink) {
+   569     3x              if (!$this->blockEnds) {
+   570     1x                  throw new Malformed('the response trailers do not end the stream');
    571                     }
    572
+   573     2x              ResponseFields::trailers($fields);
+   574     1x              $this->end($stream);
    575
+   576     1x              return;
    577                 }
    578
+   579   196x          [$status, $headers] = ResponseFields::check($fields);
    580
+   581   196x          if ($status < 200) {
+   582     2x              if ($this->blockEnds) {
+   583     1x                  throw new Malformed(sprintf('the stream ended with the informational status %d', $status));
    584                     }
    585
+   586     1x              return;
    587                 }
    588
+   589   196x          $stream->status = $status;
+   590   196x          $stream->fields = $headers;
+   591   196x          $stream->expected = ResponseFields::contentLength($headers);
    592
    593                 try {
+   594   196x              $stream->sink = ($stream->sinkFor)($status, $headers);
+   595     1x          } catch (Malformed $error) {
+   596     1x              $this->streamError($stream->id, ErrorCode::Cancel, $error);
    597
+   598     1x              return;
    599                 }
    600
+   601   195x          if ($this->blockEnds) {
+   602    54x              $this->end($stream);
    603                 }
    604             }
    605
+   606   193x      private static function bodiless(Stream $stream): bool
    607             {
+   608   193x          return $stream->head || $stream->status === 204 || $stream->status === 304;
    609             }
    610
+   611   189x      private function end(Stream $stream): void
    612             {
+   613   189x          if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
+   614     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)));
    615
+   616     1x              return;
    617                 }
    618
+   619   189x          $stream->ended = true;
    620             }
    621
+   622    13x      private function onReset(Frame $frame): void
    623             {
+   624    13x          $this->opened($frame->stream);
+   625    13x          $stream = $this->stream($frame->stream);
    626
+   627    13x          if ($stream instanceof Stream) {
+   628    13x              $code = Frames::parseRst($frame);
+   629    13x              $stream->answered = true;
+   630    13x              $stream->error = $code === ErrorCode::RefusedStream
+   631     9x                  ? new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request')
+   632     4x                  : new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true);
    633                 }
    634             }
    635
+   636   227x      private function onSettings(Frame $frame): void
    637             {
+   638   227x          $this->control();
    639
+   640   227x          if ($frame->has(Frame::ACK)) {
+   641     1x              return;
    642                 }
    643
+   644   227x          foreach (Frames::parseSettings($frame) as $id => $value) {
+   645    26x              match (Setting::tryFrom($id)) {
+   646    26x                  Setting::HeaderTableSize => $this->hpack->resize($value),
+   647    26x                  Setting::EnablePush => $value > 1 ? throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_ENABLE_PUSH %d, which is neither 0 nor 1', $value)) : null,
+   648    25x                  Setting::MaxConcurrentStreams => $this->limitTo($value),
+   649    15x                  Setting::InitialWindowSize => $this->window($value),
+   650     5x                  Setting::MaxHeaderListSize => $this->maxHeaderList = $value,
+   651     4x                  Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
+   652     1x                  default => null,
    653                     };
    654                 }
    655
+   656   227x          $this->reply(Frames::settings([], true));
    657             }
    658
+   659    11x      private function limitTo(int $value): void
    660             {
+   661    11x          $this->maxStreams = $value;
    662
+   663    11x          if ($this->onLimit instanceof Closure) {
+   664    10x              ($this->onLimit)();
    665                 }
    666             }
    667
+   668    11x      private function window(int $value): void
    669             {
+   670    11x          if ($value > self::MAX_WINDOW) {
+   671     1x              throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent SETTINGS_INITIAL_WINDOW_SIZE %d, above 2^31 - 1', $value));
    672                 }
    673
+   674    10x          $delta = $value - $this->initialWindow;
+   675    10x          $this->initialWindow = $value;
    676
+   677    10x          foreach ($this->streams as $stream) {
+   678    10x              if (($stream->sendWindow += $delta) > self::MAX_WINDOW) {
+   679     1x                  throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server raised the window of stream %d above 2^31 - 1 with SETTINGS_INITIAL_WINDOW_SIZE', $stream->id));
    680                     }
    681                 }
    682             }
    683
+   684     5x      private function onPing(Frame $frame): void
    685             {
+   686     5x          $this->control();
    687
+   688     5x          if (!$frame->has(Frame::ACK)) {
+   689     5x              $this->reply(Frames::ping($frame->payload, true));
    690                 }
    691             }
    692
+   693   228x      private function control(): void
    694             {
+   695   228x          $now = hrtime(true);
    696
+   697   228x          if ($now - $this->controlSince > 1_000_000_000) {
+   698   228x              $this->controlSince = $now;
+   699   228x              $this->controlFrames = 0;
    700                 }
    701
+   702   228x          if (++$this->controlFrames > self::MAX_CONTROL_FRAMES) {
+   703     2x              throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING, SETTINGS or invalid stream frames in one second', self::MAX_CONTROL_FRAMES));
    704                 }
    705             }
    706
+   707     9x      private function onGoaway(Frame $frame): void
    708             {
+   709     9x          [$last, $code] = Frames::parseGoaway($frame);
+   710     9x          $this->lastStream = min($last, $this->lastStream ?? $last);
+   711     9x          $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);
    712
+   713     9x          foreach ($this->streams as $stream) {
+   714     7x              if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
+   715     5x                  $stream->error = $this->unprocessed();
    716                     }
    717                 }
    718             }
    719
+   720     6x      private function unprocessed(): Unprocessed
    721             {
+   722     6x          return new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    723             }
    724
+   725    13x      private function onWindowUpdate(Frame $frame): void
    726             {
+   727    13x          $increment = Frames::parseWindowUpdate($frame);
    728
+   729    13x          if ($frame->stream === 0) {
+   730     9x              if ($increment === 0) {
+   731     1x                  throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent a connection WINDOW_UPDATE of 0');
    732                     }
    733
+   734     8x              $this->sendWindow += $increment;
    735
+   736     8x              if ($this->sendWindow > self::MAX_WINDOW) {
+   737     1x                  throw new ProtocolError(ErrorCode::FlowControlError, 'the server raised the connection window above 2^31 - 1');
    738                     }
    739
+   740     7x              return;
    741                 }
    742
+   743     7x          $this->opened($frame->stream);
+   744     7x          $stream = $this->stream($frame->stream);
    745
+   746     7x          if (!$stream instanceof Stream) {
+   747     1x              return;
    748                 }
    749
+   750     6x          $stream->sendWindow += $increment;
    751
+   752     6x          if ($increment === 0) {
+   753     1x              $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent a WINDOW_UPDATE of 0 on stream %d', $stream->id)));
+   754     5x          } elseif ($stream->sendWindow > self::MAX_WINDOW) {
+   755     1x              $this->streamError($stream->id, ErrorCode::FlowControlError, new Malformed(sprintf('the server raised the window of stream %d above 2^31 - 1', $stream->id)));
    756                 }
    757             }
    758
+   759   144x      private function unackedOn(int $id, int $length): int
    760             {
+   761   144x          if (isset($this->streams[$id])) {
+   762   144x              return $this->streams[$id]->unacked += $length;
    763                 }
    764
+   765     1x          return isset($this->closed[$id]) ? $this->closed[$id] += $length : 0;
    766             }
    767
+   768   210x      private function opened(int $id): void
    769             {
+   770   210x          if ($id >= $this->nextId || $id % 2 === 0) {
+   771     1x              throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a frame on stream %d, which the client never opened', $id));
    772                 }
    773             }
    774
+   775   206x      private function stream(int $id): ?Stream
    776             {
+   777   206x          $stream = $this->streams[$id] ?? null;
    778
+   779   206x          return $stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable ? $stream : null;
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
+   797    63x              return;
    798                 }
    799
+   800     9x          $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');
+   801     9x          $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    802             }
    803
+   804    31x      private function broken(string $why, bool $dead = false): void
    805             {
+   806    31x          $this->open = false;
+   807    31x          $this->connection->reusable = false;
    808
+   809    31x          foreach ($this->streams as $stream) {
+   810    25x              if (!$stream->ended && !$stream->error instanceof Throwable) {
+   811    24x                  $stream->error = new Failure(NetworkFailure::Closed, $why, $this->sent($stream), $dead && !$stream->answered);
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
