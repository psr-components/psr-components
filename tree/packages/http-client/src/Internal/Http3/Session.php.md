[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http3/Session.php`

**100.0%** of lines covered: 156 of 156.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c5a85479e03d7b4ac78bfb09d82f297372178c9f/packages/http-client/src/Internal/Http3/Session.php) at `c5a8547`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |
| 2026-12-22 | added | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http3;
      6
      7         use Closure;
      8         use Fiber;
      9         use LogicException;
     10         use Override;
     11         use PsrComponents\Http\Client\Internal\BodySink;
     12         use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
     13         use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
     14         use PsrComponents\Http\Client\Internal\Io\Deadline;
     15         use PsrComponents\Http\Client\Internal\Io\Failure;
     16         use PsrComponents\Http\Client\Internal\Io\Loop;
     17         use PsrComponents\Http\Client\Internal\Io\Multiplexed;
     18         use PsrComponents\Http\Client\Internal\Oversized;
     19         use PsrComponents\Http\Client\Internal\Quic\Driver;
     20         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     21         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     22         use PsrComponents\Http\Client\Internal\Unprocessed;
     23         use PsrComponents\Http\Client\NetworkFailure;
     24         use Throwable;
     25
     26         /**
     27          * @internal
     28          */
     29         final class Session implements Multiplexed
     30         {
     31             private bool $open = true;
     32
     33             /** @var array<int, RequestStream> */
     34             private array $requests = [];
     35
     36             private readonly PeerStreams $peers;
     37
     38             private string $preface;
     39
     40             private ?int $control = null;
     41
     42             private int $credit;
     43
     44             /**
     45              * @psalm-var Fiber|null
     46              * @phpstan-var Fiber<mixed, mixed, mixed, mixed>|null
     47              */
     48             private ?Fiber $pumping = null;
     49
     50             private int $passed = 0;
     51
     52             /**
     53              * @psalm-var array<int, Fiber>
     54              * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     55              */
     56             private array $parked = [];
     57
+    58   246x      public function __construct(
     59                 private readonly QuicConnection $quic,
     60                 private readonly Encoder $encoder = new Encoder(),
     61                 private readonly Decoder $decoder = new Decoder(),
     62                 private readonly ?Closure $onLimit = null,
     63             ) {
+    64   246x          $this->peers = new PeerStreams($quic);
+    65   246x          $this->preface = VarInt::encode(PeerStreams::CONTROL) . Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => $decoder->maxSize]);
+    66   246x          $this->credit = $quic->availableBidirectional();
+    67   246x          $this->settle();
     68             }
     69
     70             /**
     71              * @param list<array{string, string}> $fields
     72              * @param Closure(): ?string $body
     73              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     74              * @return array{int, list<array{string, string}>, BodySink}
     75              */
     76             #[Override]
+    77   244x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
     78             {
+    79   244x          $stream = new RequestStream($head, $sinkFor, $this->decoder);
     80
     81                 try {
+    82   244x              $this->open($stream, $fields, $deadline);
+    83   244x              $this->upload($stream, $fields, $body, $deadline);
+    84   244x              $this->await(static fn(): bool => !$stream->open(), $deadline);
+    85   237x              $result = $stream->result();
+    86   191x              $this->quietly(fn() => $this->conclude($stream, ErrorCode::NoError));
     87
+    88   191x              return $result;
+    89    95x          } catch (Throwable $error) {
+    90    95x              $this->quietly(function () use ($stream): void {
+    91    95x                  if ($stream->id >= 0 && $stream->open() && !$this->closed()) {
+    92    14x                      $this->abandon($stream, ErrorCode::RequestCancelled);
     93                         }
     94
+    95    94x                  $this->conclude($stream, ErrorCode::RequestCancelled);
+    96    95x              });
     97
+    98    95x              if ($error instanceof Failure && $error->sent === null) {
+    99    14x                  $error = new Failure($error->failure, $error->failure === NetworkFailure::Timeout ? 'the timeout passed' : $error->getMessage(), $stream->written > 0, $error->stale, $error);
    100                     }
    101
+   102    95x              throw $error;
    103                 } finally {
+   104   244x              unset($this->requests[$stream->id]);
+   105   244x              $this->quic->keepAlive($this->requests !== []);
+   106   244x              $this->drive();
    107
+   108   244x              if ($this->pumping instanceof Fiber) {
+   109     8x                  Loop::running()->interrupt($this->pumping);
    110                     }
    111                 }
    112             }
    113
    114             #[Override]
+   115     3x      public function streams(): int
    116             {
+   117     3x          return count($this->requests);
    118             }
    119
    120             #[Override]
+   121    23x      public function limit(): int
    122             {
+   123    23x          return $this->closed() ? 0 : count($this->requests) + $this->quic->availableBidirectional();
    124             }
    125
    126             #[Override]
+   127   245x      public function draining(): bool
    128             {
+   129   245x          return $this->peers->goaway() !== null;
    130             }
    131
    132             #[Override]
+   133   245x      public function closed(): bool
    134             {
+   135   245x          return !$this->open || $this->quic->closed();
    136             }
    137
    138             #[Override]
+   139   152x      public function alive(): bool
    140             {
+   141   152x          $this->drive();
    142
+   143   152x          return !$this->closed() && !$this->draining();
    144             }
    145
+   146   245x      private function drive(): void
    147             {
    148                 try {
+   149   245x              if (!$this->closed()) {
+   150   245x                  $this->guarded(function (): void {
+   151   205x                      $this->quic->process();
+   152   205x                      $this->pass();
+   153   245x                  });
    154                     }
+   155     1x          } catch (Failure $failure) {
+   156     1x              $this->broken($failure);
    157                 }
    158             }
    159
    160             /** @param list<array{string, string}> $fields */
+   161   244x      private function open(RequestStream $stream, array $fields, Deadline $deadline): void
    162             {
+   163   244x          $this->await(fn(): bool => $this->closed() || $this->draining() || $this->quic->availableBidirectional() > 0, $deadline);
    164
+   165   244x          if ($this->closed()) {
+   166     9x              throw new Failure(NetworkFailure::Closed, 'the HTTP/3 connection closed before the request was sent', false, true);
    167                 }
    168
+   169   244x          if ($this->draining()) {
+   170     1x              throw self::goingAway();
    171                 }
    172
+   173   244x          Oversized::check($fields, $this->peers->maxFieldSection, 'SETTINGS_MAX_FIELD_SECTION_SIZE');
+   174   244x          $stream->opened($this->quic->openBidirectional() ?? throw new LogicException('QUIC granted no bidirectional stream despite reporting credit.'));
+   175   244x          $this->requests[$stream->id] = $stream;
+   176   244x          $this->quic->keepAlive(true);
+   177   244x          --$this->credit;
    178             }
    179
    180             /**
    181              * @param list<array{string, string}> $fields
    182              * @param Closure(): ?string $body
    183              */
+   184   244x      private function upload(RequestStream $stream, array $fields, Closure $body, Deadline $deadline): void
    185             {
+   186   244x          $pending = $body();
+   187   244x          $this->write($stream, Frames::encode(FrameType::HEADERS, $this->encoder->encode($fields)), $pending === null, $deadline);
    188
+   189   244x          while ($pending !== null && $stream->uploading()) {
+   190    45x              $next = $body();
+   191    45x              $this->write($stream, Frames::encode(FrameType::DATA, $pending), $next === null, $deadline);
+   192    45x              $pending = $next;
    193                 }
    194             }
    195
+   196   244x      private function write(RequestStream $stream, string $bytes, bool $fin, Deadline $deadline): void
    197             {
+   198   244x          while ($stream->uploading()) {
+   199   244x              $written = $this->quic->write($stream->id, $bytes, $fin);
+   200   244x              $stream->wrote($written);
+   201   244x              $bytes = substr($bytes, $written);
    202
+   203   244x              if ($bytes === '') {
+   204   244x                  if ($fin) {
+   205   242x                      $stream->closeSending();
    206                         }
    207
+   208   244x                  return;
    209                     }
    210
+   211    16x              $this->await(fn(): bool => !$stream->uploading() || $this->quic->writable($stream->id) > 0, $deadline);
    212                 }
    213             }
    214
    215             /** @param Closure(): bool $done */
+   216   244x      private function await(Closure $done, Deadline $deadline): void
    217             {
+   218   244x          while (!$done()) {
+   219   244x              if ($this->pumping instanceof Fiber) {
+   220    22x                  $this->park($deadline);
    221
+   222    22x                  continue;
    223                     }
    224
+   225   244x              $this->pumping = Fiber::getCurrent();
    226
    227                     try {
+   228   244x                  $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
+   229   244x                      $this->pass();
    230
+   231   244x                      return $done();
+   232   244x                  }, $deadline));
    233                     } finally {
+   234   244x                  $this->pumping = null;
+   235   244x                  $this->wake();
    236                     }
    237                 }
    238             }
    239
    240             /** @param Closure(): void $cleanup */
+   241   244x      private function quietly(Closure $cleanup): void
    242             {
    243                 try {
+   244   244x              $cleanup();
+   245     2x          } catch (Failure) {
    246                 }
    247             }
    248
    249             /** @param Closure(): void $run */
+   250   245x      private function guarded(Closure $run): void
    251             {
    252                 try {
+   253   245x              $run();
+   254    77x          } catch (ProtocolError $error) {
+   255    31x              $this->fail($error);
+   256    46x          } catch (Failure $failure) {
+   257    46x              if (!$this->quic->closed()) {
+   258    14x                  throw $failure;
    259                     }
    260
+   261    32x              $this->broken($failure);
    262                 }
    263             }
    264
+   265    22x      private function park(Deadline $deadline): void
    266             {
+   267    22x          $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/3 stream waits only inside Loop::run().');
+   268    22x          $id = spl_object_id($fiber);
+   269    22x          $this->parked[$id] = $fiber;
    270
+   271    22x          $timer = $this->closed() ? null : $this->quic->nextTimer();
+   272    22x          $due = $timer === null ? null : hrtime(true) + (int) ($timer * 1e9);
    273
    274                 try {
+   275    22x              $woken = Loop::running()->park($timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
    276                 } finally {
+   277    22x              unset($this->parked[$id]);
    278                 }
    279
+   280    22x          if ($woken) {
+   281    22x              return;
    282                 }
    283
+   284     8x          if ($deadline->passed()) {
+   285     4x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    286                 }
    287
+   288     5x          if ($due !== null && $this->passed >= $due) {
+   289     3x              return;
    290                 }
    291
+   292     2x          $this->drive();
    293
+   294     2x          if ($this->pumping instanceof Fiber) {
+   295     2x              Loop::running()->interrupt($this->pumping);
    296                 }
    297             }
    298
+   299   245x      private function wake(): void
    300             {
+   301   245x          foreach ($this->parked as $fiber) {
+   302    22x              Loop::running()->wake($fiber);
    303                 }
    304             }
    305
+   306   245x      private function pass(): void
    307             {
+   308   245x          $this->passed = hrtime(true);
+   309   245x          $this->settle();
    310
+   311   245x          if ($this->control !== null && $this->quic->stopReceived($this->control) !== null) {
+   312     1x              throw new ProtocolError(ErrorCode::ClosedCriticalStream, "the server sent STOP_SENDING on this client's control stream, which must stay open as long as the connection");
    313                 }
    314
+   315   245x          $this->peers->read();
+   316   245x          $goaway = $this->peers->goaway();
    317
+   318   245x          foreach ($this->requests as $stream) {
+   319   244x              if ($stream->open() && $goaway !== null && $stream->id >= $goaway) {
+   320     2x                  $stream->fail(self::goingAway());
+   321     2x                  $this->abandon($stream, ErrorCode::RequestCancelled);
+   322   244x              } elseif ($stream->open()) {
+   323   244x                  $this->receive($stream);
    324                     }
    325                 }
    326
+   327   245x          $this->wake();
+   328   245x          $available = $this->quic->availableBidirectional();
    329
+   330   245x          if ($available > $this->credit && $this->onLimit instanceof Closure) {
+   331     2x              ($this->onLimit)();
    332                 }
    333
+   334   245x          $this->credit = $available;
    335             }
    336
+   337   246x      private function settle(): void
    338             {
+   339   246x          if ($this->preface === '') {
+   340   245x              return;
    341                 }
    342
+   343   246x          $this->control ??= $this->quic->openUnidirectional();
    344
+   345   245x          if ($this->control !== null) {
+   346   245x              $this->preface = substr($this->preface, $this->quic->write($this->control, $this->preface));
    347                 }
    348             }
    349
+   350   244x      private function receive(RequestStream $stream): void
    351             {
+   352   244x          $reset = $this->quic->resetReceived($stream->id);
    353
+   354   244x          if ($reset !== null) {
+   355     8x              $stream->fail(self::refused($reset));
    356
+   357     8x              return;
    358                 }
    359
+   360   244x          if ($this->quic->stopReceived($stream->id) !== null) {
+   361    11x              $stream->stoppedByServer();
    362                 }
    363
+   364   244x          $code = $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    365
+   366   244x          if ($code instanceof ErrorCode) {
+   367    23x              $this->abandon($stream, $code);
    368                 }
    369             }
    370
+   371     8x      private static function refused(int $code): Unprocessed|Failure
    372             {
+   373     8x          if ($code === ErrorCode::RequestRejected->value) {
+   374     3x              return new Unprocessed(sprintf('the server refused the request with %s before processing it', ErrorCode::describe($code)));
    375                 }
    376
+   377     5x          return new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s. Retry the request; if it keeps happening, report it to the server operator.', ErrorCode::describe($code)), true);
    378             }
    379
+   380     2x      private static function goingAway(): Unprocessed
    381             {
+   382     2x          return new Unprocessed('the server is closing the HTTP/3 connection (GOAWAY) before processing the request');
    383             }
    384
+   385    39x      private function abandon(RequestStream $stream, ErrorCode $code): void
    386             {
+   387    39x          $this->quic->stop($stream->id, $code->value);
+   388    39x          $this->quic->reset($stream->id, $code->value);
+   389    38x          $stream->closeSending();
    390             }
    391
+   392   243x      private function conclude(RequestStream $stream, ErrorCode $code): void
    393             {
+   394   243x          if ($stream->id >= 0 && !$stream->sendClosed && !$this->closed() && $this->quic->stopReceived($stream->id) === null) {
+   395     7x              $this->quic->reset($stream->id, $code->value);
+   396     6x              $stream->closeSending();
    397                 }
    398             }
    399
+   400    31x      private function fail(ProtocolError $error): void
    401             {
+   402    31x          $broke = new ProtocolError($error->error, sprintf('the server broke HTTP/3: %s, so this client closed the connection with %s', lcfirst(rtrim($error->getMessage(), '.')), ErrorCode::describe($error->error->value)));
+   403    31x          $this->open = false;
    404
+   405    31x          foreach ($this->requests as $stream) {
+   406    31x              if ($stream->open()) {
+   407    31x                  $stream->fail($broke);
    408                     }
    409                 }
    410
+   411    31x          $this->quic->close($error->error->value, $error->getMessage());
    412             }
    413
+   414    33x      private function broken(Failure $failure): void
    415             {
+   416    33x          $this->open = false;
    417
+   418    33x          foreach ($this->requests as $stream) {
+   419    26x              $this->salvage($stream);
    420
+   421    26x              if ($stream->open()) {
+   422    12x                  $stream->fail(new Failure($failure->failure, $failure->getMessage(), $stream->written > 0, !$stream->answered(), $failure));
    423                     }
    424                 }
    425             }
    426
+   427    26x      private function salvage(RequestStream $stream): void
    428             {
    429                 try {
+   430    26x              if ($stream->open()) {
+   431    26x                  $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    432                     }
+   433     8x          } catch (Failure|ProtocolError) {
    434                 }
    435             }
    436         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
