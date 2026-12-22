[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http3/Session.php`

**100.0%** of lines covered: 160 of 160.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Http3/Session.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    58   228x      public function __construct(
     59                 private readonly QuicConnection $quic,
     60                 private readonly Encoder $encoder = new Encoder(),
     61                 private readonly Decoder $decoder = new Decoder(),
     62                 private readonly ?Closure $onLimit = null,
     63             ) {
+    64   228x          $this->peers = new PeerStreams($quic);
+    65   228x          $this->preface = VarInt::encode(PeerStreams::CONTROL) . Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => $decoder->maxSize]);
+    66   228x          $this->credit = $quic->availableBidirectional();
+    67   228x          $this->settle();
     68             }
     69
     70             /**
     71              * @param list<array{string, string}> $fields
     72              * @param Closure(): ?string $body
     73              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     74              * @return array{int, list<array{string, string}>, BodySink}
     75              */
     76             #[Override]
+    77   226x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
     78             {
+    79   226x          $stream = new RequestStream($head, $sinkFor, $this->decoder);
     80
     81                 try {
+    82   226x              $this->open($stream, $fields, $deadline);
+    83   226x              $this->upload($stream, $fields, $body, $deadline);
+    84   226x              $this->await(static fn(): bool => !$stream->open(), $deadline);
+    85   219x              $result = $stream->result();
+    86   173x              $this->quietly(fn() => $this->conclude($stream, ErrorCode::NoError));
     87
+    88   173x              return $result;
+    89    88x          } catch (Throwable $error) {
+    90    88x              $this->quietly(function () use ($stream): void {
+    91    88x                  if ($stream->id >= 0 && $stream->open() && !$this->closed()) {
+    92    10x                      $this->abandon($stream, ErrorCode::RequestCancelled);
     93                         }
     94
+    95    87x                  $this->conclude($stream, ErrorCode::RequestCancelled);
+    96    88x              });
     97
+    98    88x              if ($error instanceof Failure && $error->sent === null) {
+    99    10x                  $error = new Failure($error->failure, $error->failure === NetworkFailure::Timeout ? 'the timeout passed' : $error->getMessage(), $stream->written > 0, $error->stale, $error);
    100                     }
    101
+   102    88x              throw $error;
    103                 } finally {
+   104   226x              unset($this->requests[$stream->id]);
+   105   226x              $this->quic->keepAlive($this->requests !== []);
+   106   226x              $this->drive();
    107
+   108   226x              if ($this->pumping instanceof Fiber) {
+   109     5x                  Loop::running()->interrupt($this->pumping);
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
+   127   227x      public function draining(): bool
    128             {
+   129   227x          return $this->peers->goaway() !== null;
    130             }
    131
    132             #[Override]
+   133   227x      public function closed(): bool
    134             {
+   135   227x          return !$this->open || $this->quic->closed();
    136             }
    137
    138             #[Override]
+   139   149x      public function alive(): bool
    140             {
+   141   149x          $this->drive();
    142
+   143   149x          return !$this->closed() && !$this->draining();
    144             }
    145
+   146   227x      private function drive(): void
    147             {
    148                 try {
+   149   227x              if (!$this->closed()) {
+   150   227x                  $this->guarded(function (): void {
+   151   187x                      $this->quic->process();
+   152   187x                      $this->pass();
+   153   227x                  });
    154                     }
+   155     1x          } catch (Failure $failure) {
+   156     1x              $this->broken($failure);
    157                 }
    158             }
    159
    160             /** @param list<array{string, string}> $fields */
+   161   226x      private function open(RequestStream $stream, array $fields, Deadline $deadline): void
    162             {
+   163   226x          $this->await(fn(): bool => $this->closed() || $this->draining() || $this->quic->availableBidirectional() > 0, $deadline);
    164
+   165   226x          if ($this->closed()) {
+   166     9x              throw new Failure(NetworkFailure::Closed, 'the HTTP/3 connection closed before the request was sent', false, true);
    167                 }
    168
+   169   226x          if ($this->draining()) {
+   170     1x              throw self::goingAway();
    171                 }
    172
+   173   226x          Oversized::check($fields, $this->peers->maxFieldSection, 'SETTINGS_MAX_FIELD_SECTION_SIZE');
+   174   226x          $stream->opened($this->quic->openBidirectional() ?? throw new LogicException('QUIC granted no bidirectional stream despite reporting credit.'));
+   175   226x          $this->requests[$stream->id] = $stream;
+   176   226x          $this->quic->keepAlive(true);
+   177   226x          --$this->credit;
    178             }
    179
    180             /**
    181              * @param list<array{string, string}> $fields
    182              * @param Closure(): ?string $body
    183              */
+   184   226x      private function upload(RequestStream $stream, array $fields, Closure $body, Deadline $deadline): void
    185             {
+   186   226x          $pending = $body();
+   187   226x          $this->write($stream, Frames::encode(FrameType::HEADERS, $this->encoder->encode($fields)), $pending === null, $deadline);
    188
+   189   226x          while ($pending !== null && $stream->uploading()) {
+   190    39x              $next = $body();
+   191    39x              $this->write($stream, Frames::encode(FrameType::DATA, $pending), $next === null, $deadline);
+   192    39x              $pending = $next;
    193                 }
    194             }
    195
+   196   226x      private function write(RequestStream $stream, string $bytes, bool $fin, Deadline $deadline): void
    197             {
+   198   226x          while ($stream->uploading()) {
+   199   226x              $written = $this->quic->write($stream->id, $bytes, $fin);
+   200   226x              $stream->wrote($written);
+   201   226x              $bytes = substr($bytes, $written);
    202
+   203   226x              if ($bytes === '') {
+   204   226x                  if ($fin) {
+   205   224x                      $stream->closeSending();
    206                         }
    207
+   208   226x                  return;
    209                     }
    210
+   211    10x              $this->await(fn(): bool => !$stream->uploading() || $this->quic->writable($stream->id) > 0, $deadline);
    212                 }
    213             }
    214
    215             /** @param Closure(): bool $done */
+   216   226x      private function await(Closure $done, Deadline $deadline): void
    217             {
+   218   226x          while (!$done()) {
+   219   226x              if ($this->pumping instanceof Fiber) {
+   220    16x                  $this->park($deadline);
    221
+   222    16x                  continue;
    223                     }
    224
+   225   226x              $this->pumping = Fiber::getCurrent();
    226
    227                     try {
+   228   226x                  $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
+   229   226x                      $this->pass();
    230
+   231   226x                      return $done();
+   232   226x                  }, $deadline));
    233                     } finally {
+   234   226x                  $this->pumping = null;
+   235   226x                  $this->wake();
    236                     }
    237                 }
    238             }
    239
    240             /** @param Closure(): void $cleanup */
+   241   226x      private function quietly(Closure $cleanup): void
    242             {
    243                 try {
+   244   226x              $cleanup();
+   245     2x          } catch (Failure) {
    246                 }
    247             }
    248
    249             /** @param Closure(): void $run */
+   250   227x      private function guarded(Closure $run): void
    251             {
    252                 try {
+   253   227x              $run();
+   254    71x          } catch (ProtocolError $error) {
+   255    31x              $this->fail($error);
+   256    40x          } catch (Failure $failure) {
+   257    40x              if (!$this->quic->closed()) {
+   258    10x                  throw $failure;
    259                     }
    260
+   261    30x              $this->broken($failure);
    262                 }
    263             }
    264
+   265    16x      private function park(Deadline $deadline): void
    266             {
+   267    16x          $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/3 stream waits only inside Loop::run().');
+   268    16x          $id = spl_object_id($fiber);
+   269    16x          $this->parked[$id] = $fiber;
    270
+   271    16x          $timer = $this->closed() ? null : $this->quic->nextTimer();
+   272    16x          $due = $timer === null ? null : hrtime(true) + (int) ($timer * 1e9);
    273
    274                 try {
+   275    16x              $woken = Loop::running()->park($timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
    276                 } finally {
+   277    16x              unset($this->parked[$id]);
    278                 }
    279
+   280    16x          if ($woken) {
+   281    16x              return;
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
+   299   227x      private function wake(): void
    300             {
+   301   227x          foreach ($this->parked as $fiber) {
+   302    16x              Loop::running()->wake($fiber);
    303                 }
    304             }
    305
+   306   227x      private function pass(): void
    307             {
+   308   227x          $this->passed = hrtime(true);
+   309   227x          $this->settle();
    310
+   311   227x          if ($this->control !== null && $this->quic->stopReceived($this->control) !== null) {
+   312     1x              throw new ProtocolError(ErrorCode::ClosedCriticalStream, "the server sent STOP_SENDING on this client's control stream, which must stay open as long as the connection");
    313                 }
    314
+   315   227x          $this->peers->read();
+   316   227x          $goaway = $this->peers->goaway();
    317
+   318   227x          foreach ($this->requests as $stream) {
+   319   226x              if ($stream->open() && $goaway !== null && $stream->id >= $goaway) {
+   320     2x                  $stream->fail(self::goingAway());
+   321     2x                  $this->abandon($stream, ErrorCode::RequestCancelled);
+   322   226x              } elseif ($stream->open()) {
+   323   226x                  $this->receive($stream);
    324                     }
    325                 }
    326
+   327   227x          $this->wake();
+   328   227x          $available = $this->quic->availableBidirectional();
    329
+   330   227x          if ($available > $this->credit && $this->onLimit instanceof Closure) {
+   331     2x              ($this->onLimit)();
    332                 }
    333
+   334   227x          $this->credit = $available;
    335             }
    336
+   337   228x      private function settle(): void
    338             {
+   339   228x          if ($this->preface === '') {
+   340   227x              return;
    341                 }
    342
+   343   228x          $this->control ??= $this->quic->openUnidirectional();
    344
+   345   227x          if ($this->control !== null) {
+   346   227x              $this->preface = substr($this->preface, $this->quic->write($this->control, $this->preface));
    347                 }
    348             }
    349
+   350   226x      private function receive(RequestStream $stream): void
    351             {
+   352   226x          $reset = $this->quic->resetReceived($stream->id);
    353
+   354   226x          if ($reset !== null) {
+   355     5x              $stream->fail(self::refused($reset, 'reset'));
    356
+   357     5x              return;
    358                 }
    359
+   360   226x          $stop = $this->quic->stopReceived($stream->id);
    361
+   362   226x          if ($stop !== null) {
+   363     6x              $stream->stoppedByServer();
    364                 }
    365
+   366   226x          $code = $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    367
+   368   226x          if ($code instanceof ErrorCode) {
+   369    20x              $this->abandon($stream, $code);
+   370   226x          } elseif ($stop !== null && $stop !== ErrorCode::NoError->value && $stream->open() && !$stream->answered()) {
+   371     3x              $stream->fail(self::refused($stop, 'stopped', ' before responding'));
+   372     3x              $this->quic->stop($stream->id, ErrorCode::RequestCancelled->value);
    373                 }
    374             }
    375
+   376     8x      private static function refused(int $code, string $verb, string $when = ''): Unprocessed|Failure
    377             {
+   378     8x          if ($code === ErrorCode::RequestRejected->value) {
+   379     4x              return new Unprocessed(sprintf('the server refused the request with %s before processing it', ErrorCode::describe($code)));
    380                 }
    381
+   382     4x          return new Failure(NetworkFailure::Closed, sprintf('the server %s the request stream with %s%s. Retry the request; if it keeps happening, report it to the server operator.', $verb, ErrorCode::describe($code), $when), true);
    383             }
    384
+   385     2x      private static function goingAway(): Unprocessed
    386             {
+   387     2x          return new Unprocessed('the server is closing the HTTP/3 connection (GOAWAY) before processing the request');
    388             }
    389
+   390    32x      private function abandon(RequestStream $stream, ErrorCode $code): void
    391             {
+   392    32x          $this->quic->stop($stream->id, $code->value);
+   393    32x          $this->quic->reset($stream->id, $code->value);
+   394    31x          $stream->closeSending();
    395             }
    396
+   397   225x      private function conclude(RequestStream $stream, ErrorCode $code): void
    398             {
+   399   225x          if ($stream->id >= 0 && !$stream->sendClosed && !$this->closed() && $this->quic->stopReceived($stream->id) === null) {
+   400     4x              $this->quic->reset($stream->id, $code->value);
+   401     3x              $stream->closeSending();
    402                 }
    403             }
    404
+   405    31x      private function fail(ProtocolError $error): void
    406             {
+   407    31x          $broke = new ProtocolError($error->error, sprintf('the server broke HTTP/3: %s, so this client closed the connection with %s', lcfirst(rtrim($error->getMessage(), '.')), ErrorCode::describe($error->error->value)));
+   408    31x          $this->open = false;
    409
+   410    31x          foreach ($this->requests as $stream) {
+   411    31x              if ($stream->open()) {
+   412    31x                  $stream->fail($broke);
    413                     }
    414                 }
    415
+   416    31x          $this->quic->close($error->error->value, $error->getMessage());
    417             }
    418
+   419    31x      private function broken(Failure $failure): void
    420             {
+   421    31x          $this->open = false;
    422
+   423    31x          foreach ($this->requests as $stream) {
+   424    25x              $this->salvage($stream);
    425
+   426    25x              if ($stream->open()) {
+   427    12x                  $stream->fail(new Failure($failure->failure, $failure->getMessage(), $stream->written > 0, !$stream->answered(), $failure));
    428                     }
    429                 }
    430             }
    431
+   432    25x      private function salvage(RequestStream $stream): void
    433             {
    434                 try {
+   435    25x              if ($stream->open()) {
+   436    25x                  $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    437                     }
+   438     8x          } catch (Failure|ProtocolError) {
    439                 }
    440             }
    441         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
