[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `Session.php`

# `packages/http-client/src/Internal/Http3/Session.php`

**100.0%** of lines covered: 176 of 176.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bffd0d35987cbdc057bfc1f38c8ffa148a41ad88/packages/http-client/src/Internal/Http3/Session.php) at `bffd0d3`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     36             /** @var array<int, RequestStream> */
     37             private array $writers = [];
     38
     39             private readonly PeerStreams $peers;
     40
     41             private string $preface;
     42
     43             private ?int $control = null;
     44
     45             private int $credit;
     46
     47             /**
     48              * @psalm-var Fiber|null
     49              * @phpstan-var Fiber<mixed, mixed, mixed, mixed>|null
     50              */
     51             private ?Fiber $pumping = null;
     52
     53             private int $passed = 0;
     54
     55             /**
     56              * @psalm-var array<int, Fiber>
     57              * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     58              */
     59             private array $parked = [];
     60
+    61   280x      public function __construct(
     62                 private readonly QuicConnection $quic,
     63                 private readonly Encoder $encoder = new Encoder(),
     64                 private readonly Decoder $decoder = new Decoder(),
     65                 private readonly ?Closure $onLimit = null,
     66             ) {
+    67   280x          $this->peers = new PeerStreams($quic);
+    68   280x          $this->preface = VarInt::encode(PeerStreams::CONTROL) . Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => $decoder->maxSize]);
+    69   280x          $this->credit = $quic->availableBidirectional();
+    70   280x          $this->settle();
     71             }
     72
     73             /**
     74              * @param list<array{string, string}> $fields
     75              * @param Closure(): ?string $body
     76              * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     77              * @return array{int, list<array{string, string}>, BodySink}
     78              */
     79             #[Override]
+    80   278x      public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
     81             {
+    82   278x          $stream = new RequestStream($head, $sinkFor, $this->decoder);
     83
     84                 try {
+    85   278x              $this->open($stream, $fields, $deadline);
+    86   278x              $this->upload($stream, $fields, $body, $deadline);
+    87   278x              $this->await(static fn(): bool => !$stream->open(), $deadline);
+    88   271x              $result = $stream->result();
+    89   210x              $this->quietly(fn() => $this->conclude($stream, ErrorCode::NoError));
     90
+    91   210x              return $result;
+    92   113x          } catch (Throwable $error) {
+    93   113x              $this->quietly(function () use ($stream): void {
+    94   113x                  if ($stream->id >= 0 && $stream->open() && !$this->closed()) {
+    95    14x                      $this->abandon($stream, ErrorCode::RequestCancelled);
     96                         }
     97
+    98   112x                  $this->conclude($stream, ErrorCode::RequestCancelled);
+    99   113x              });
    100
+   101   113x              if ($error instanceof Failure && $error->sent === null) {
+   102    14x                  $error = new Failure($error->failure, $error->failure === NetworkFailure::Timeout ? 'the timeout passed' : $error->getMessage(), $stream->written > 0, $error->stale, $error);
    103                     }
    104
+   105   113x              throw $error;
    106                 } finally {
+   107   278x              unset($this->requests[$stream->id]);
+   108   278x              $this->quic->keepAlive($this->requests !== []);
+   109   278x              $this->drive();
    110
+   111   278x              if ($this->pumping instanceof Fiber) {
+   112     8x                  Loop::running()->interrupt($this->pumping);
    113                     }
    114                 }
    115             }
    116
    117             #[Override]
+   118     3x      public function streams(): int
    119             {
+   120     3x          return count($this->requests);
    121             }
    122
    123             #[Override]
+   124    28x      public function limit(): int
    125             {
+   126    28x          return $this->closed() ? 0 : count($this->requests) + $this->quic->availableBidirectional();
    127             }
    128
    129             #[Override]
+   130   279x      public function draining(): bool
    131             {
+   132   279x          return $this->peers->goaway() !== null;
    133             }
    134
    135             #[Override]
+   136   279x      public function closed(): bool
    137             {
+   138   279x          return !$this->open || $this->quic->closed();
    139             }
    140
    141             #[Override]
+   142   167x      public function alive(): bool
    143             {
+   144   167x          $this->drive();
    145
+   146   167x          return !$this->closed() && !$this->draining();
    147             }
    148
+   149   279x      private function drive(): void
    150             {
    151                 try {
+   152   279x              if (!$this->closed()) {
+   153   279x                  $this->guarded(function (): void {
+   154   234x                      $this->quic->process();
+   155   234x                      $this->pass();
+   156   279x                  });
    157                     }
+   158     1x          } catch (Failure $failure) {
+   159     1x              $this->broken($failure);
    160                 }
    161             }
    162
    163             /** @param list<array{string, string}> $fields */
+   164   278x      private function open(RequestStream $stream, array $fields, Deadline $deadline): void
    165             {
+   166   278x          $this->await(fn(): bool => $this->closed() || $this->draining() || $this->quic->availableBidirectional() > 0, $deadline);
    167
+   168   278x          if ($this->closed()) {
+   169    11x              throw new Failure(NetworkFailure::Closed, 'the HTTP/3 connection closed before the request was sent', false, true);
    170                 }
    171
+   172   278x          if ($this->draining()) {
+   173     1x              throw self::goingAway();
    174                 }
    175
+   176   278x          Oversized::check($fields, $this->peers->maxFieldSection, 'SETTINGS_MAX_FIELD_SECTION_SIZE');
+   177   278x          $stream->opened($this->quic->openBidirectional() ?? throw new LogicException('QUIC granted no bidirectional stream despite reporting credit.'));
+   178   278x          $this->requests[$stream->id] = $stream;
+   179   278x          $this->quic->keepAlive(true);
+   180   278x          --$this->credit;
    181             }
    182
    183             /**
    184              * @param list<array{string, string}> $fields
    185              * @param Closure(): ?string $body
    186              */
+   187   278x      private function upload(RequestStream $stream, array $fields, Closure $body, Deadline $deadline): void
    188             {
+   189   278x          $pending = $body();
+   190   278x          $this->write($stream, Frames::encode(FrameType::HEADERS, $this->encoder->encode($fields)), $pending === null, $deadline);
    191
+   192   278x          while ($pending !== null && $stream->uploading()) {
+   193    65x              $next = $body();
+   194    65x              $this->write($stream, Frames::encode(FrameType::DATA, $pending), $next === null, $deadline);
+   195    65x              $pending = $next;
    196                 }
    197             }
    198
+   199   278x      private function write(RequestStream $stream, string $bytes, bool $fin, Deadline $deadline): void
    200             {
    201                 try {
+   202   278x              while ($stream->uploading()) {
+   203   278x                  if ($this->turn($stream)) {
+   204   278x                      $written = $this->quic->write($stream->id, $bytes, $fin);
+   205   278x                      $stream->wrote($written);
+   206   278x                      $bytes = substr($bytes, $written);
    207
+   208   278x                      if ($bytes === '') {
+   209   278x                          if ($fin) {
+   210   276x                              $stream->closeSending();
    211                                 }
    212
+   213   278x                          return;
    214                             }
    215
+   216    17x                      $this->leave($stream);
    217                         }
    218
+   219    17x                  $this->writers[$stream->id] ??= $stream;
+   220    17x                  $this->await(fn(): bool => !$stream->uploading() || ($this->turn($stream) && $this->quic->writable($stream->id) > 0), $deadline);
    221                     }
    222                 } finally {
+   223   278x              $this->leave($stream);
    224                 }
    225             }
    226
+   227   278x      private function turn(RequestStream $stream): bool
    228             {
+   229   278x          foreach ($this->writers as $id => $waiting) {
+   230    17x              if ($id === $stream->id) {
+   231    17x                  return true;
    232                     }
    233
+   234     1x              if ($waiting->uploading() && $this->quic->writable($id) > 0) {
+   235     1x                  return false;
    236                     }
    237                 }
    238
+   239   278x          return true;
    240             }
    241
+   242   278x      private function leave(RequestStream $stream): void
    243             {
+   244   278x          if (!isset($this->writers[$stream->id])) {
+   245   278x              return;
    246                 }
    247
+   248    17x          unset($this->writers[$stream->id]);
+   249    17x          $this->wake();
    250
+   251    17x          if ($this->pumping instanceof Fiber && $this->pumping !== Fiber::getCurrent()) {
+   252     1x              Loop::running()->interrupt($this->pumping);
    253                 }
    254             }
    255
    256             /** @param Closure(): bool $done */
+   257   278x      private function await(Closure $done, Deadline $deadline): void
    258             {
+   259   278x          while (!$done()) {
+   260   278x              if ($this->pumping instanceof Fiber) {
+   261    23x                  $this->park($deadline);
    262
+   263    23x                  continue;
    264                     }
    265
+   266   278x              $this->pumping = Fiber::getCurrent();
    267
    268                     try {
+   269   278x                  $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
+   270   278x                      $this->pass();
    271
+   272   278x                      return $done();
+   273   278x                  }, $deadline));
    274                     } finally {
+   275   278x                  $this->pumping = null;
+   276   278x                  $this->wake();
    277                     }
    278                 }
    279             }
    280
    281             /** @param Closure(): void $cleanup */
+   282   278x      private function quietly(Closure $cleanup): void
    283             {
    284                 try {
+   285   278x              $cleanup();
+   286     2x          } catch (Failure) {
    287                 }
    288             }
    289
    290             /** @param Closure(): void $run */
+   291   279x      private function guarded(Closure $run): void
    292             {
    293                 try {
+   294   279x              $run();
+   295    82x          } catch (ProtocolError $error) {
+   296    34x              $this->fail($error);
+   297    48x          } catch (Failure $failure) {
+   298    48x              if (!$this->quic->closed()) {
+   299    14x                  throw $failure;
    300                     }
    301
+   302    34x              $this->broken($failure);
    303                 }
    304             }
    305
+   306    23x      private function park(Deadline $deadline): void
    307             {
+   308    23x          $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/3 stream waits only inside Loop::run().');
+   309    23x          $id = spl_object_id($fiber);
+   310    23x          $this->parked[$id] = $fiber;
    311
+   312    23x          $timer = $this->closed() ? null : $this->quic->nextTimer();
+   313    23x          $due = $timer === null ? null : hrtime(true) + (int) ($timer * 1e9);
    314
    315                 try {
+   316    23x              $woken = Loop::running()->park($timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
    317                 } finally {
+   318    23x              unset($this->parked[$id]);
    319                 }
    320
+   321    23x          if ($woken) {
+   322    23x              return;
    323                 }
    324
+   325     8x          if ($deadline->passed()) {
+   326     4x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    327                 }
    328
+   329     5x          if ($due !== null && $this->passed >= $due) {
+   330     3x              return;
    331                 }
    332
+   333     2x          $this->drive();
    334
+   335     2x          if ($this->pumping instanceof Fiber) {
+   336     2x              Loop::running()->interrupt($this->pumping);
    337                 }
    338             }
    339
+   340   279x      private function wake(): void
    341             {
+   342   279x          foreach ($this->parked as $fiber) {
+   343    23x              Loop::running()->wake($fiber);
    344                 }
    345             }
    346
+   347   279x      private function pass(): void
    348             {
+   349   279x          $this->passed = hrtime(true);
+   350   279x          $this->settle();
    351
+   352   279x          if ($this->control !== null && $this->quic->stopReceived($this->control) !== null) {
+   353     1x              throw new ProtocolError(ErrorCode::ClosedCriticalStream, "the server sent STOP_SENDING on this client's control stream, which must stay open as long as the connection");
    354                 }
    355
+   356   279x          $this->peers->read();
+   357   279x          $goaway = $this->peers->goaway();
    358
+   359   279x          foreach ($this->requests as $stream) {
+   360   278x              if ($stream->open()) {
+   361   278x                  $this->receive($stream);
    362                     }
    363
+   364   278x              if ($stream->open() && $goaway !== null && $stream->id >= $goaway) {
+   365     3x                  $stream->fail(self::goingAway($stream->begun()));
+   366     3x                  $this->abandon($stream, ErrorCode::RequestCancelled);
    367                     }
    368                 }
    369
+   370   279x          $this->wake();
+   371   279x          $available = $this->quic->availableBidirectional();
    372
+   373   279x          if ($available > $this->credit && $this->onLimit instanceof Closure) {
+   374     2x              ($this->onLimit)();
    375                 }
    376
+   377   279x          $this->credit = $available;
    378             }
    379
+   380   280x      private function settle(): void
    381             {
+   382   280x          if ($this->preface === '') {
+   383   279x              return;
    384                 }
    385
+   386   280x          $this->control ??= $this->quic->openUnidirectional();
    387
+   388   279x          if ($this->control !== null) {
+   389   279x              $this->preface = substr($this->preface, $this->quic->write($this->control, $this->preface));
    390                 }
    391             }
    392
+   393   278x      private function receive(RequestStream $stream): void
    394             {
+   395   278x          $reset = $this->quic->resetReceived($stream->id);
    396
+   397   278x          if ($reset !== null) {
+   398    18x              $stream->fail(self::refused($reset, $stream->begun() || ($this->quic->resetFinalSize($stream->id) ?? 0) > 0));
    399
+   400    18x              return;
    401                 }
    402
+   403   278x          if ($this->quic->stopReceived($stream->id) !== null) {
+   404    11x              $stream->stoppedByServer();
    405                 }
    406
+   407   278x          $code = $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    408
+   409   278x          if ($code instanceof ErrorCode) {
+   410    24x              $this->abandon($stream, $code);
    411                 }
    412             }
    413
+   414    18x      private static function refused(int $code, bool $begun): Unprocessed|Failure
    415             {
+   416    18x          if ($code === ErrorCode::RequestRejected->value) {
+   417    13x              return $begun
+   418     9x                  ? new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s after it had begun to answer, so sending the request again may repeat its effect', ErrorCode::describe($code)), true)
+   419    13x                  : new Unprocessed(sprintf('the server refused the request with %s before processing it', ErrorCode::describe($code)));
    420                 }
    421
+   422     5x          return new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s. Retry the request; if it keeps happening, report it to the server operator.', ErrorCode::describe($code)), true);
    423             }
    424
+   425     3x      private static function goingAway(bool $begun = false): Unprocessed|Failure
    426             {
+   427     3x          return $begun
+   428     1x              ? new Failure(NetworkFailure::Closed, 'the server is closing the HTTP/3 connection (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', true)
+   429     3x              : new Unprocessed('the server is closing the HTTP/3 connection (GOAWAY) before processing the request');
    430             }
    431
+   432    41x      private function abandon(RequestStream $stream, ErrorCode $code): void
    433             {
+   434    41x          $this->quic->stop($stream->id, $code->value);
+   435    41x          $this->quic->reset($stream->id, $code->value);
+   436    40x          $stream->closeSending();
    437             }
    438
+   439   277x      private function conclude(RequestStream $stream, ErrorCode $code): void
    440             {
+   441   277x          if ($stream->id >= 0 && !$stream->sendClosed && !$this->closed() && $this->quic->stopReceived($stream->id) === null) {
+   442     7x              $this->quic->reset($stream->id, $code->value);
+   443     6x              $stream->closeSending();
    444                 }
    445             }
    446
+   447    34x      private function fail(ProtocolError $error): void
    448             {
+   449    34x          $broke = new ProtocolError($error->error, sprintf('the server broke HTTP/3: %s, so this client closed the connection with %s', lcfirst(rtrim($error->getMessage(), '.')), ErrorCode::describe($error->error->value)));
+   450    34x          $this->open = false;
    451
+   452    34x          foreach ($this->requests as $stream) {
+   453    34x              if ($stream->open()) {
+   454    34x                  $stream->fail($broke);
    455                     }
    456                 }
    457
+   458    34x          $this->quic->close($error->error->value, $error->getMessage());
    459             }
    460
+   461    35x      private function broken(Failure $failure): void
    462             {
+   463    35x          $this->open = false;
    464
+   465    35x          foreach ($this->requests as $stream) {
+   466    29x              $this->salvage($stream);
    467
+   468    29x              if ($stream->open()) {
+   469    15x                  $stream->fail(new Failure($failure->failure, $failure->getMessage(), $stream->written > 0, !$stream->answered(), $failure));
    470                     }
    471                 }
    472             }
    473
+   474    29x      private function salvage(RequestStream $stream): void
    475             {
    476                 try {
+   477    29x              if ($stream->open()) {
+   478    29x                  $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
    479                     }
+   480    11x          } catch (Failure|ProtocolError) {
    481                 }
    482             }
    483         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
