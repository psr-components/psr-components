[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http3/Session.php`

**100.0%** of lines covered: 160 of 160.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Http3/Session.php) at `2eb68e9`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#84 fix\(http-client\): do not resend a request over HTTP/3 once its response has begun](https://github.com/psr-components/psr-components/pull/84) |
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
+    58   269x      public function __construct(
     59                 private readonly QuicConnection $quic,
     60                 private readonly Encoder $encoder = new Encoder(),
     61                 private readonly Decoder $decoder = new Decoder(),
     62                 private readonly ?Closure $onLimit = null,
     63             ) {
+    64   269x          $this->peers = new PeerStreams($quic);
+    65   269x          $this->preface = VarInt::encode(PeerStreams::CONTROL) . Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => $decoder->maxSize]);
+    66   269x          $this->credit = $quic->availableBidirectional();
+    67   269x          $this->settle();
     68             }
     69
     70             /**
     71              * @param list<array{string, string}> $fields
     72              * @param Closure(): ?string $body
     73              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     74              * @return array{int, list<array{string, string}>, BodySink}
     75              */
     76             #[Override]
+    77   267x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
     78             {
+    79   267x          $stream = new RequestStream($head, $sinkFor, $this->decoder);
     80
     81                 try {
+    82   267x              $this->open($stream, $fields, $deadline);
+    83   267x              $this->upload($stream, $fields, $body, $deadline);
+    84   267x              $this->await(static fn(): bool => !$stream->open(), $deadline);
+    85   260x              $result = $stream->result();
+    86   204x              $this->quietly(fn() => $this->conclude($stream, ErrorCode::NoError));
     87
+    88   204x              return $result;
+    89   107x          } catch (Throwable $error) {
+    90   107x              $this->quietly(function () use ($stream): void {
+    91   107x                  if ($stream->id >= 0 && $stream->open() && !$this->closed()) {
+    92    14x                      $this->abandon($stream, ErrorCode::RequestCancelled);
     93                         }
     94
+    95   106x                  $this->conclude($stream, ErrorCode::RequestCancelled);
+    96   107x              });
     97
+    98   107x              if ($error instanceof Failure && $error->sent === null) {
+    99    14x                  $error = new Failure($error->failure, $error->failure === NetworkFailure::Timeout ? 'the timeout passed' : $error->getMessage(), $stream->written > 0, $error->stale, $error);
    100                     }
    101
+   102   107x              throw $error;
    103                 } finally {
+   104   267x              unset($this->requests[$stream->id]);
+   105   267x              $this->quic->keepAlive($this->requests !== []);
+   106   267x              $this->drive();
    107
+   108   267x              if ($this->pumping instanceof Fiber) {
+   109     7x                  Loop::running()->interrupt($this->pumping);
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
+   121    26x      public function limit(): int
    122             {
+   123    26x          return $this->closed() ? 0 : count($this->requests) + $this->quic->availableBidirectional();
    124             }
    125
    126             #[Override]
+   127   268x      public function draining(): bool
    128             {
+   129   268x          return $this->peers->goaway() !== null;
    130             }
    131
    132             #[Override]
+   133   268x      public function closed(): bool
    134             {
+   135   268x          return !$this->open || $this->quic->closed();
    136             }
    137
    138             #[Override]
+   139   159x      public function alive(): bool
    140             {
+   141   159x          $this->drive();
    142
+   143   159x          return !$this->closed() && !$this->draining();
    144             }
    145
+   146   268x      private function drive(): void
    147             {
    148                 try {
+   149   268x              if (!$this->closed()) {
+   150   268x                  $this->guarded(function (): void {
+   151   224x                      $this->quic->process();
+   152   224x                      $this->pass();
+   153   268x                  });
    154                     }
+   155     1x          } catch (Failure $failure) {
+   156     1x              $this->broken($failure);
    157                 }
    158             }
    159
    160             /** @param list<array{string, string}> $fields */
+   161   267x      private function open(RequestStream $stream, array $fields, Deadline $deadline): void
    162             {
+   163   267x          $this->await(fn(): bool => $this->closed() || $this->draining() || $this->quic->availableBidirectional() > 0, $deadline);
    164
+   165   267x          if ($this->closed()) {
+   166    11x              throw new Failure(NetworkFailure::Closed, 'the HTTP/3 connection closed before the request was sent', false, true);
    167                 }
    168
+   169   267x          if ($this->draining()) {
+   170     1x              throw self::goingAway();
    171                 }
    172
+   173   267x          Oversized::check($fields, $this->peers->maxFieldSection, 'SETTINGS_MAX_FIELD_SECTION_SIZE');
+   174   267x          $stream->opened($this->quic->openBidirectional() ?? throw new LogicException('QUIC granted no bidirectional stream despite reporting credit.'));
+   175   267x          $this->requests[$stream->id] = $stream;
+   176   267x          $this->quic->keepAlive(true);
+   177   267x          --$this->credit;
    178             }
    179
    180             /**
    181              * @param list<array{string, string}> $fields
    182              * @param Closure(): ?string $body
    183              */
+   184   267x      private function upload(RequestStream $stream, array $fields, Closure $body, Deadline $deadline): void
    185             {
+   186   267x          $pending = $body();
+   187   267x          $this->write($stream, Frames::encode(FrameType::HEADERS, $this->encoder->encode($fields)), $pending === null, $deadline);
    188
+   189   267x          while ($pending !== null && $stream->uploading()) {
+   190    59x              $next = $body();
+   191    59x              $this->write($stream, Frames::encode(FrameType::DATA, $pending), $next === null, $deadline);
+   192    59x              $pending = $next;
    193                 }
    194             }
    195
+   196   267x      private function write(RequestStream $stream, string $bytes, bool $fin, Deadline $deadline): void
    197             {
+   198   267x          while ($stream->uploading()) {
+   199   267x              $written = $this->quic->write($stream->id, $bytes, $fin);
+   200   267x              $stream->wrote($written);
+   201   267x              $bytes = substr($bytes, $written);
    202
+   203   267x              if ($bytes === '') {
+   204   267x                  if ($fin) {
+   205   265x                      $stream->closeSending();
    206                         }
    207
+   208   267x                  return;
    209                     }
    210
+   211    16x              $this->await(fn(): bool => !$stream->uploading() || $this->quic->writable($stream->id) > 0, $deadline);
    212                 }
    213             }
    214
    215             /** @param Closure(): bool $done */
+   216   267x      private function await(Closure $done, Deadline $deadline): void
    217             {
+   218   267x          while (!$done()) {
+   219   267x              if ($this->pumping instanceof Fiber) {
+   220    21x                  $this->park($deadline);
    221
+   222    21x                  continue;
    223                     }
    224
+   225   267x              $this->pumping = Fiber::getCurrent();
    226
    227                     try {
+   228   267x                  $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
+   229   267x                      $this->pass();
    230
+   231   267x                      return $done();
+   232   267x                  }, $deadline));
    233                     } finally {
+   234   267x                  $this->pumping = null;
+   235   267x                  $this->wake();
    236                     }
    237                 }
    238             }
    239
    240             /** @param Closure(): void $cleanup */
+   241   267x      private function quietly(Closure $cleanup): void
    242             {
    243                 try {
+   244   267x              $cleanup();
+   245     2x          } catch (Failure) {
    246                 }
    247             }
    248
    249             /** @param Closure(): void $run */
+   250   268x      private function guarded(Closure $run): void
    251             {
    252                 try {
+   253   268x              $run();
+   254    81x          } catch (ProtocolError $error) {
+   255    34x              $this->fail($error);
+   256    47x          } catch (Failure $failure) {
+   257    47x              if (!$this->quic->closed()) {
+   258    14x                  throw $failure;
    259                     }
    260
+   261    33x              $this->broken($failure);
    262                 }
    263             }
    264
+   265    21x      private function park(Deadline $deadline): void
    266             {
+   267    21x          $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/3 stream waits only inside Loop::run().');
+   268    21x          $id = spl_object_id($fiber);
+   269    21x          $this->parked[$id] = $fiber;
    270
+   271    21x          $timer = $this->closed() ? null : $this->quic->nextTimer();
+   272    21x          $due = $timer === null ? null : hrtime(true) + (int) ($timer * 1e9);
    273
    274                 try {
+   275    21x              $woken = Loop::running()->park($timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
    276                 } finally {
+   277    21x              unset($this->parked[$id]);
    278                 }
    279
+   280    21x          if ($woken) {
+   281    21x              return;
    282                 }
    283
+   284     7x          if ($deadline->passed()) {
+   285     4x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    286                 }
    287
+   288     4x          if ($due !== null && $this->passed >= $due) {
+   289     2x              return;
    290                 }
    291
+   292     2x          $this->drive();
    293
+   294     2x          if ($this->pumping instanceof Fiber) {
+   295     2x              Loop::running()->interrupt($this->pumping);
    296                 }
    297             }
    298
+   299   268x      private function wake(): void
    300             {
+   301   268x          foreach ($this->parked as $fiber) {
+   302    21x              Loop::running()->wake($fiber);
    303                 }
    304             }
    305
+   306   268x      private function pass(): void
    307             {
+   308   268x          $this->passed = hrtime(true);
+   309   268x          $this->settle();
    310
+   311   268x          if ($this->control !== null && $this->quic->stopReceived($this->control) !== null) {
+   312     1x              throw new ProtocolError(ErrorCode::ClosedCriticalStream, "the server sent STOP_SENDING on this client's control stream, which must stay open as long as the connection");
    313                 }
    314
+   315   268x          $this->peers->read();
+   316   268x          $goaway = $this->peers->goaway();
    317
+   318   268x          foreach ($this->requests as $stream) {
+   319   267x              if ($stream->open()) {
+   320   267x                  $this->receive($stream);
    321                     }
    322
+   323   267x              if ($stream->open() && $goaway !== null && $stream->id >= $goaway) {
+   324     3x                  $stream->fail(self::goingAway($stream->begun()));
+   325     3x                  $this->abandon($stream, ErrorCode::RequestCancelled);
    326                     }
    327                 }
    328
+   329   268x          $this->wake();
+   330   268x          $available = $this->quic->availableBidirectional();
    331
+   332   268x          if ($available > $this->credit && $this->onLimit instanceof Closure) {
+   333     2x              ($this->onLimit)();
    334                 }
    335
+   336   268x          $this->credit = $available;
    337             }
    338
+   339   269x      private function settle(): void
    340             {
+   341   269x          if ($this->preface === '') {
+   342   268x              return;
    343                 }
    344
+   345   269x          $this->control ??= $this->quic->openUnidirectional();
    346
+   347   268x          if ($this->control !== null) {
+   348   268x              $this->preface = substr($this->preface, $this->quic->write($this->control, $this->preface));
    349                 }
    350             }
    351
+   352   267x      private function receive(RequestStream $stream): void
    353             {
+   354   267x          $reset = $this->quic->resetReceived($stream->id);
    355
+   356   267x          if ($reset !== null) {
+   357    14x              $stream->fail(self::refused($reset, $stream->begun()));
    358
+   359    14x              return;
    360                 }
    361
+   362   267x          if ($this->quic->stopReceived($stream->id) !== null) {
+   363    11x              $stream->stoppedByServer();
    364                 }
    365
+   366   267x          $code = $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    367
+   368   267x          if ($code instanceof ErrorCode) {
+   369    23x              $this->abandon($stream, $code);
    370                 }
    371             }
    372
+   373    14x      private static function refused(int $code, bool $begun): Unprocessed|Failure
    374             {
+   375    14x          if ($code === ErrorCode::RequestRejected->value) {
+   376     9x              return $begun
+   377     5x                  ? new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s after it had begun to answer, so sending the request again may repeat its effect', ErrorCode::describe($code)), true)
+   378     9x                  : new Unprocessed(sprintf('the server refused the request with %s before processing it', ErrorCode::describe($code)));
    379                 }
    380
+   381     5x          return new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s. Retry the request; if it keeps happening, report it to the server operator.', ErrorCode::describe($code)), true);
    382             }
    383
+   384     3x      private static function goingAway(bool $begun = false): Unprocessed|Failure
    385             {
+   386     3x          return $begun
+   387     1x              ? new Failure(NetworkFailure::Closed, 'the server is closing the HTTP/3 connection (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', true)
+   388     3x              : new Unprocessed('the server is closing the HTTP/3 connection (GOAWAY) before processing the request');
    389             }
    390
+   391    40x      private function abandon(RequestStream $stream, ErrorCode $code): void
    392             {
+   393    40x          $this->quic->stop($stream->id, $code->value);
+   394    40x          $this->quic->reset($stream->id, $code->value);
+   395    39x          $stream->closeSending();
    396             }
    397
+   398   266x      private function conclude(RequestStream $stream, ErrorCode $code): void
    399             {
+   400   266x          if ($stream->id >= 0 && !$stream->sendClosed && !$this->closed() && $this->quic->stopReceived($stream->id) === null) {
+   401     7x              $this->quic->reset($stream->id, $code->value);
+   402     6x              $stream->closeSending();
    403                 }
    404             }
    405
+   406    34x      private function fail(ProtocolError $error): void
    407             {
+   408    34x          $broke = new ProtocolError($error->error, sprintf('the server broke HTTP/3: %s, so this client closed the connection with %s', lcfirst(rtrim($error->getMessage(), '.')), ErrorCode::describe($error->error->value)));
+   409    34x          $this->open = false;
    410
+   411    34x          foreach ($this->requests as $stream) {
+   412    34x              if ($stream->open()) {
+   413    34x                  $stream->fail($broke);
    414                     }
    415                 }
    416
+   417    34x          $this->quic->close($error->error->value, $error->getMessage());
    418             }
    419
+   420    34x      private function broken(Failure $failure): void
    421             {
+   422    34x          $this->open = false;
    423
+   424    34x          foreach ($this->requests as $stream) {
+   425    28x              $this->salvage($stream);
    426
+   427    28x              if ($stream->open()) {
+   428    14x                  $stream->fail(new Failure($failure->failure, $failure->getMessage(), $stream->written > 0, !$stream->answered(), $failure));
    429                     }
    430                 }
    431             }
    432
+   433    28x      private function salvage(RequestStream $stream): void
    434             {
    435                 try {
+   436    28x              if ($stream->open()) {
+   437    28x                  $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    438                     }
+   439    10x          } catch (Failure|ProtocolError) {
    440                 }
    441             }
    442         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
