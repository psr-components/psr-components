[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http3/Session.php`

**100.0%** of lines covered: 178 of 178.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/http-client/src/Internal/Http3/Session.php) at `c86345e`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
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
      8         use LogicException;
      9         use Override;
     10         use PsrComponents\Async\Condition;
     11         use PsrComponents\Http\Client\Internal\BodySink;
     12         use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
     13         use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
     14         use PsrComponents\Http\Client\Internal\Io\Budget;
     15         use PsrComponents\Http\Client\Internal\Io\Deadline;
     16         use PsrComponents\Http\Client\Internal\Io\Failure;
     17         use PsrComponents\Http\Client\Internal\Io\Multiplexed;
     18         use PsrComponents\Http\Client\Internal\Oversized;
     19         use PsrComponents\Http\Client\Internal\Quic\Driver;
     20         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     21         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     22         use PsrComponents\Http\Client\Internal\Unprocessed;
     23         use PsrComponents\Http\Client\NetworkFailure;
     24
     25         /**
     26          * @internal
     27          */
     28         final class Session implements Multiplexed
     29         {
     30             private bool $open = true;
     31
     32             /** @var array<int, RequestStream> */
     33             private array $requests = [];
     34
     35             /** @var array<int, RequestStream> */
     36             private array $writers = [];
     37
     38             private readonly PeerStreams $peers;
     39
     40             private string $preface;
     41
     42             private ?int $control = null;
     43
     44             private int $credit;
     45
     46             private bool $reading = false;
     47
     48             private bool $stale = false;
     49
     50             private readonly Condition $waiters;
     51
     52             private readonly Condition $kick;
     53
+    54   293x      public function __construct(
     55                 private readonly QuicConnection $quic,
     56                 private readonly Encoder $encoder = new Encoder(),
     57                 private readonly Decoder $decoder = new Decoder(),
     58                 private readonly ?Closure $onLimit = null,
     59                 ?Condition $kick = null,
     60                 private readonly Budget $budget = new Budget(),
     61             ) {
+    62   293x          $this->waiters = new Condition();
+    63   293x          $this->kick = $kick ?? new Condition();
+    64   293x          $this->peers = new PeerStreams($quic);
+    65   293x          $this->preface = VarInt::encode(PeerStreams::CONTROL) . Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => $decoder->maxSize]);
+    66   293x          $this->credit = $quic->availableBidirectional();
+    67   293x          $this->settle();
     68             }
     69
     70             /**
     71              * @param list<array{string, string}> $fields
     72              * @param Closure(): ?string $body
     73              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     74              * @return array{int, list<array{string, string}>, BodySink}
     75              */
     76             #[Override]
+    77   290x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
     78             {
+    79   290x          $stream = new RequestStream($head, $sinkFor, $this->decoder);
+    80   290x          $concluded = false;
     81
     82                 try {
+    83   290x              $this->open($stream, $fields, $deadline);
+    84   290x              $this->upload($stream, $fields, $body, $deadline);
+    85   290x              $this->await(static fn(): bool => !$stream->open(), $deadline);
+    86   281x              $result = $stream->result();
+    87   217x              $this->quietly(fn() => $this->conclude($stream, ErrorCode::NoError));
+    88   217x              $concluded = true;
     89
+    90   217x              return $result;
+    91   120x          } catch (Failure $error) {
+    92    58x              throw $error->sent === null ? new Failure($error->failure, $error->failure === NetworkFailure::Timeout ? 'the timeout passed' : $error->getMessage(), $stream->written > 0, $error->stale, $error) : $error;
     93                 } finally {
+    94   290x              if (!$concluded) {
+    95   120x                  $this->quietly(function () use ($stream): void {
+    96   120x                      if ($stream->id >= 0 && $stream->open() && !$this->closed()) {
+    97    19x                          $this->abandon($stream, ErrorCode::RequestCancelled);
     98                             }
     99
+   100   119x                      $this->conclude($stream, ErrorCode::RequestCancelled);
+   101   120x                  });
    102                     }
    103
+   104   290x              unset($this->requests[$stream->id]);
+   105   290x              $this->quic->keepAlive($this->requests !== []);
+   106   290x              $this->drive();
+   107   290x              $this->interrupt();
    108                 }
    109             }
    110
    111             #[Override]
+   112     3x      public function streams(): int
    113             {
+   114     3x          return count($this->requests);
    115             }
    116
    117             #[Override]
+   118    28x      public function limit(): int
    119             {
+   120    28x          return $this->closed() ? 0 : count($this->requests) + $this->quic->availableBidirectional();
    121             }
    122
    123             #[Override]
+   124   292x      public function draining(): bool
    125             {
+   126   292x          return $this->peers->goaway() !== null;
    127             }
    128
    129             #[Override]
+   130   292x      public function closed(): bool
    131             {
+   132   292x          return !$this->open || $this->quic->closed();
    133             }
    134
    135             #[Override]
+   136   168x      public function alive(): bool
    137             {
+   138   168x          $this->drive();
    139
+   140   168x          return !$this->closed() && !$this->draining();
    141             }
    142
+   143   292x      private function drive(): void
    144             {
    145                 try {
+   146   292x              if (!$this->closed()) {
+   147   292x                  $this->guarded(function (): void {
+   148   246x                      $this->quic->process();
+   149   246x                      $this->pass();
+   150   292x                  });
    151                     }
+   152     1x          } catch (Failure $failure) {
+   153     1x              $this->broken($failure);
    154                 }
    155             }
    156
    157             /** @param list<array{string, string}> $fields */
+   158   290x      private function open(RequestStream $stream, array $fields, Deadline $deadline): void
    159             {
+   160   290x          $this->await(fn(): bool => $this->closed() || $this->draining() || $this->quic->availableBidirectional() > 0, $deadline);
    161
+   162   290x          if ($this->closed()) {
+   163    11x              throw new Failure(NetworkFailure::Closed, 'the HTTP/3 connection closed before the request was sent', false, true);
    164                 }
    165
+   166   290x          if ($this->draining()) {
+   167     1x              throw self::goingAway();
    168                 }
    169
+   170   290x          Oversized::check($fields, $this->peers->maxFieldSection, 'SETTINGS_MAX_FIELD_SECTION_SIZE');
+   171   290x          $stream->opened($this->quic->openBidirectional() ?? throw new LogicException('QUIC granted no bidirectional stream despite reporting credit.'));
+   172   290x          $this->stale = true;
+   173   290x          $this->requests[$stream->id] = $stream;
+   174   290x          $this->quic->keepAlive(true);
+   175   290x          --$this->credit;
    176             }
    177
    178             /**
    179              * @param list<array{string, string}> $fields
    180              * @param Closure(): ?string $body
    181              */
+   182   290x      private function upload(RequestStream $stream, array $fields, Closure $body, Deadline $deadline): void
    183             {
+   184   290x          $pending = $body();
+   185   290x          $this->write($stream, Frames::encode(FrameType::HEADERS, $this->encoder->encode($fields)), $pending === null, $deadline);
    186
+   187   290x          while ($pending !== null && $stream->uploading()) {
+   188    65x              $next = $body();
+   189    65x              $this->write($stream, Frames::encode(FrameType::DATA, $pending), $next === null, $deadline);
+   190    65x              $pending = $next;
    191                 }
    192             }
    193
+   194   290x      private function write(RequestStream $stream, string $bytes, bool $fin, Deadline $deadline): void
    195             {
    196                 try {
+   197   290x              while ($stream->uploading()) {
+   198   290x                  if ($this->turn($stream)) {
+   199   290x                      $written = $this->quic->write($stream->id, $bytes, $fin);
+   200   290x                      $this->stale = true;
+   201   290x                      $stream->wrote($written);
+   202   290x                      $bytes = substr($bytes, $written);
    203
+   204   290x                      if ($bytes === '') {
+   205   290x                          if ($fin) {
+   206   288x                              $stream->closeSending();
    207                                 }
    208
+   209   290x                          return;
    210                             }
    211
+   212    17x                      $this->leave($stream);
    213                         }
    214
+   215    17x                  $this->writers[$stream->id] ??= $stream;
+   216    17x                  $this->await(fn(): bool => !$stream->uploading() || ($this->turn($stream) && $this->quic->writable($stream->id) > 0), $deadline);
    217                     }
    218                 } finally {
+   219   290x              $this->leave($stream);
    220                 }
    221             }
    222
+   223   290x      private function turn(RequestStream $stream): bool
    224             {
+   225   290x          foreach ($this->writers as $id => $waiting) {
+   226    17x              if ($id === $stream->id) {
+   227    17x                  return true;
    228                     }
    229
+   230     1x              if ($waiting->uploading() && $this->quic->writable($id) > 0) {
+   231     1x                  return false;
    232                     }
    233                 }
    234
+   235   290x          return true;
    236             }
    237
+   238   290x      private function leave(RequestStream $stream): void
    239             {
+   240   290x          if (!isset($this->writers[$stream->id])) {
+   241   290x              return;
    242                 }
    243
+   244    17x          unset($this->writers[$stream->id]);
+   245    17x          $this->interrupt();
    246             }
    247
    248             /** @param Closure(): bool $done */
+   249   290x      private function await(Closure $done, Deadline $deadline): void
    250             {
+   251   290x          while (!$done()) {
+   252   290x              $this->take($done, $deadline);
    253                 }
    254             }
    255
    256             /** @param Closure(): bool $done */
+   257   290x      private function take(Closure $done, Deadline $deadline): void
    258             {
+   259   290x          if ($this->reading) {
+   260    26x              if ($this->stale) {
+   261    25x                  $this->stale = false;
+   262    25x                  $this->kick->wake();
    263                     }
    264
+   265    26x              if (!$this->waiters->wait($deadline->remaining())) {
+   266     3x                  throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    267                     }
    268
+   269    26x              return;
    270                 }
    271
+   272   290x          $this->reading = true;
    273
    274                 try {
+   275   290x              $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
+   276   290x                  $this->pass($this->budget->pace(...));
+   277   290x                  $this->stale = false;
    278
+   279   290x                  if ($done()) {
+   280   225x                      return true;
    281                         }
    282
+   283   285x                  $this->budget->rest();
    284
+   285   285x                  return false;
+   286   290x              }, $deadline, $this->kick));
    287                 } finally {
+   288   290x              $this->reading = false;
+   289   290x              $this->waiters->wakeAll();
    290                 }
    291             }
    292
+   293   290x      private function interrupt(): void
    294             {
+   295   290x          if ($this->reading) {
+   296     8x              $this->kick->wake();
    297                 }
    298             }
    299
    300             /** @param Closure(): void $cleanup */
+   301   290x      private function quietly(Closure $cleanup): void
    302             {
    303                 try {
+   304   290x              $cleanup();
+   305     2x          } catch (Failure) {
    306                 }
    307             }
    308
    309             /** @param Closure(): void $run */
+   310   292x      private function guarded(Closure $run): void
    311             {
    312                 try {
+   313   292x              $run();
+   314    89x          } catch (ProtocolError $error) {
+   315    34x              $this->fail($error);
+   316    55x          } catch (Failure $failure) {
+   317    49x              if (!$this->quic->closed()) {
+   318    14x                  throw $failure;
    319                     }
    320
+   321    35x              $this->broken($failure);
    322                 }
    323             }
    324
    325             /** @param ?Closure(): bool $pace */
+   326   292x      private function pass(?Closure $pace = null): void
    327             {
+   328   292x          $this->settle();
    329
+   330   292x          if ($this->control !== null && $this->quic->stopReceived($this->control) !== null) {
+   331     1x              throw new ProtocolError(ErrorCode::ClosedCriticalStream, "the server sent STOP_SENDING on this client's control stream, which must stay open as long as the connection");
    332                 }
    333
+   334   292x          $this->peers->read();
+   335   292x          $goaway = $this->peers->goaway();
    336
+   337   292x          foreach ($this->requests as $stream) {
+   338   290x              if ($stream->open()) {
+   339   290x                  $this->receive($stream, $pace);
    340                     }
    341
+   342   290x              if ($stream->open() && $goaway !== null && $stream->id >= $goaway) {
+   343     3x                  $stream->fail(self::goingAway($stream->begun()));
+   344     3x                  $this->abandon($stream, ErrorCode::RequestCancelled);
    345                     }
    346                 }
    347
+   348   292x          $this->waiters->wakeAll();
+   349   292x          $available = $this->quic->availableBidirectional();
    350
+   351   292x          if ($available > $this->credit && $this->onLimit instanceof Closure) {
+   352     2x              ($this->onLimit)();
    353                 }
    354
+   355   292x          $this->credit = $available;
    356             }
    357
+   358   293x      private function settle(): void
    359             {
+   360   293x          if ($this->preface === '') {
+   361   292x              return;
    362                 }
    363
+   364   293x          $this->control ??= $this->quic->openUnidirectional();
+   365   292x          $this->stale = true;
    366
+   367   292x          if ($this->control !== null) {
+   368   292x              $this->preface = substr($this->preface, $this->quic->write($this->control, $this->preface));
    369                 }
    370             }
    371
    372             /** @param ?Closure(): bool $pace */
+   373   290x      private function receive(RequestStream $stream, ?Closure $pace): void
    374             {
+   375   290x          $reset = $this->quic->resetReceived($stream->id);
    376
+   377   290x          if ($reset !== null) {
+   378    18x              $stream->fail(self::refused($reset, $stream->begun() || ($this->quic->resetFinalSize($stream->id) ?? 0) > 0));
    379
+   380    18x              return;
    381                 }
    382
+   383   290x          if ($this->quic->stopReceived($stream->id) !== null) {
+   384    11x              $stream->stoppedByServer();
    385                 }
    386
+   387   290x          $received = false;
    388
    389                 try {
+   390   290x              $code = $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id), $pace);
+   391   290x              $received = true;
    392                 } finally {
+   393   290x              if (!$received && !$stream->open() && isset($this->requests[$stream->id]) && !$this->closed()) {
+   394     3x                  $this->quietly(fn() => $this->abandon($stream, ErrorCode::RequestCancelled));
    395                     }
    396                 }
    397
+   398   290x          if ($code instanceof ErrorCode) {
+   399    24x              $this->abandon($stream, $code);
    400                 }
    401             }
    402
+   403    18x      private static function refused(int $code, bool $begun): Unprocessed|Failure
    404             {
+   405    18x          if ($code === ErrorCode::RequestRejected->value) {
+   406    13x              return $begun
+   407     9x                  ? new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s after it had begun to answer, so sending the request again may repeat its effect', ErrorCode::describe($code)), true)
+   408    13x                  : new Unprocessed(sprintf('the server refused the request with %s before processing it', ErrorCode::describe($code)));
    409                 }
    410
+   411     5x          return new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s. Retry the request; if it keeps happening, report it to the server operator.', ErrorCode::describe($code)), true);
    412             }
    413
+   414     3x      private static function goingAway(bool $begun = false): Unprocessed|Failure
    415             {
+   416     3x          return $begun
+   417     1x              ? new Failure(NetworkFailure::Closed, 'the server is closing the HTTP/3 connection (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', true)
+   418     3x              : new Unprocessed('the server is closing the HTTP/3 connection (GOAWAY) before processing the request');
    419             }
    420
+   421    47x      private function abandon(RequestStream $stream, ErrorCode $code): void
    422             {
+   423    47x          $this->quic->stop($stream->id, $code->value);
+   424    47x          $this->quic->reset($stream->id, $code->value);
+   425    46x          $this->stale = true;
+   426    46x          $stream->closeSending();
    427             }
    428
+   429   289x      private function conclude(RequestStream $stream, ErrorCode $code): void
    430             {
+   431   289x          if ($stream->id >= 0 && !$stream->sendClosed && !$this->closed() && $this->quic->stopReceived($stream->id) === null) {
+   432     7x              $this->quic->reset($stream->id, $code->value);
+   433     6x              $this->stale = true;
+   434     6x              $stream->closeSending();
    435                 }
    436             }
    437
+   438    34x      private function fail(ProtocolError $error): void
    439             {
+   440    34x          $broke = new ProtocolError($error->error, sprintf('the server broke HTTP/3: %s, so this client closed the connection with %s', lcfirst(rtrim($error->getMessage(), '.')), ErrorCode::describe($error->error->value)));
+   441    34x          $this->open = false;
    442
+   443    34x          foreach ($this->requests as $stream) {
+   444    34x              if ($stream->open()) {
+   445    34x                  $stream->fail($broke);
    446                     }
    447                 }
    448
+   449    34x          $this->kick->wake();
+   450    34x          $this->quic->close($error->error->value, $error->getMessage());
    451             }
    452
+   453    36x      private function broken(Failure $failure): void
    454             {
+   455    36x          $this->open = false;
    456
+   457    36x          foreach ($this->requests as $stream) {
+   458    30x              $this->salvage($stream);
    459
+   460    30x              if ($stream->open()) {
+   461    16x                  $stream->fail(new Failure($failure->failure, $failure->getMessage(), $stream->written > 0, !$stream->answered(), $failure));
    462                     }
    463                 }
    464             }
    465
+   466    30x      private function salvage(RequestStream $stream): void
    467             {
    468                 try {
+   469    30x              if ($stream->open()) {
+   470    30x                  $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    471                     }
+   472    12x          } catch (Failure|ProtocolError) {
    473                 }
    474             }
    475         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
