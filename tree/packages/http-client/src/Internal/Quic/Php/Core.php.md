[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 200 of 200.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/Core.php) at `999cced`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-21 | added | 100.0% | [#55 feat\(http-client\): QUIC v1 transport in PHP for HTTP/3](https://github.com/psr-components/psr-components/pull/55) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic\Php;
      6
      7         use PsrComponents\Http\Client\Internal\Io\Failure;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     14         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     15         use PsrComponents\Http\Client\Internal\Tls13\Completed;
     16         use PsrComponents\Http\Client\Internal\Tls13\Epoch;
     17         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     18         use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
     19         use PsrComponents\Http\Client\Internal\Tls13\Send;
     20
     21         /**
     22          * @internal
     23          */
     24         final class Core
     25         {
     26             private const int DEFAULT_MAX_ACK_DELAY_NS = 25_000_000;
     27
     28             private const int MAX_REASON_LENGTH = 256;
     29
     30             private const int CRYPTO_FRAME_TYPE = 0x06;
     31
     32             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     33
     34             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     35
     36             private readonly Recovery $recovery;
     37
     38             private readonly Assembler $assembler;
     39
     40             private readonly ConnectionIds $cids;
     41
     42             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     43             private readonly array $spaces;
     44
     45             private string $token = '';
     46
     47             private ?string $serverScid = null;
     48
     49             private ?string $retryScid = null;
     50
     51             private bool $confirmed = false;
     52
     53             private string $alpn = '';
     54
     55             private ?TransportParameters $peer = null;
     56
     57             private readonly Transfer $transfer;
     58
     59             private readonly Lifecycle $lifecycle;
     60
     61             private int $losses = 0;
     62
     63             private bool $draining = false;
     64
+    65   155x      public function __construct(
     66                 private readonly ClientHandshake $tls,
     67                 TransportParameters $local,
     68                 private readonly string $originalDcid,
     69                 private readonly string $scid,
     70                 private readonly ?int $keyUpdateAfter = null,
     71             ) {
+    72   155x          $cc = new NewReno();
+    73   155x          $this->recovery = new Recovery(new Rtt(), $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+    74   155x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+    75   155x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+    76   155x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+    77   155x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+    78   155x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+    79   155x          [$client, $server] = InitialSecrets::for($originalDcid);
+    80   155x          $this->spaces['Initial']->install($server, $client);
+    81   155x          $this->spaces['Initial']->sendCrypto($this->tls->start());
     82             }
     83
+    84   151x      public function receive(string $datagram, int $now): void
     85             {
+    86   151x          if ($this->lifecycle->ended($now)) {
+    87    12x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+    88    12x                  $this->lifecycle->answer($now);
     89                     }
     90
+    91    12x              return;
     92                 }
     93
+    94   151x          $this->spaces['Application']->discardPrevious($now);
     95
     96                 try {
+    97   151x              $first = null;
+    98   151x              $opened = false;
     99
+   100   151x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   101   151x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   102   151x                  $first ??= $dcid;
    103
+   104   151x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   105    11x                      continue;
    106                         }
    107
+   108   149x                  if ($type === PacketType::VersionNegotiation) {
+   109     3x                      $this->versionNegotiation($packet);
+   110   148x                  } elseif ($type === PacketType::Retry) {
+   111     8x                      $this->retry($packet);
    112                         } else {
+   113   148x                      $opened = $this->packet($type, $packet, $now) || $opened;
    114                         }
    115
+   116   147x                  if ($this->lifecycle->failure() instanceof Failure) {
+   117    10x                      return;
    118                         }
    119                     }
    120
+   121   137x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   122   137x                  foreach ($this->space($type)->ready() as $packet) {
+   123     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    124
+   125     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   126     1x                          return;
    127                             }
    128                         }
    129                     }
    130
+   131   137x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   132     2x                  $this->lifecycle->fail(Failures::statelessReset());
    133
+   134     2x                  return;
    135                     }
    136
+   137   137x              $this->transfer->flow();
+   138    19x          } catch (ProtocolError $error) {
+   139    15x              $this->fail(Failures::local($error), $error);
+   140     4x          } catch (HandshakeFailure $failure) {
+   141     4x              $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    142                 }
    143             }
    144
+   145   155x      public function transmit(int $now): ?string
    146             {
+   147   155x          if ($this->lifecycle->ended($now)) {
+   148    49x              $close = $this->lifecycle->closing($now);
    149
+   150    49x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    151                 }
    152
+   153   154x          if ($this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   154     2x              $this->spaces['Application']->update();
    155                 }
    156
+   157   154x          $elicited = $this->elicited();
+   158   154x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
    159
+   160   154x          if ($this->elicited() > $elicited) {
+   161   154x              $this->lifecycle->sent($now);
    162                 }
    163
+   164   154x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   165   132x              $this->discard($this->spaces['Initial']);
    166                 }
    167
+   168   154x          return $datagram;
    169             }
    170
+   171   153x      public function timer(): ?int
    172             {
+   173   153x          if ($this->lifecycle->failure() instanceof Failure) {
+   174    40x              return $this->lifecycle->timer();
    175                 }
    176
+   177   152x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    178
+   179   152x          foreach ($this->spaces as $space) {
+   180   152x              if ($space->write() instanceof Keys) {
+   181   152x                  $times[] = $this->assembler->due($space);
    182                     }
    183                 }
    184
+   185   152x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    186
+   187   152x          return $times === [] ? null : min($times);
    188             }
    189
+   190   133x      public function expire(int $now): void
    191             {
+   192   133x          if ($this->lifecycle->ended($now)) {
+   193    16x              return;
    194                 }
    195
+   196   132x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   197   132x          $this->lost($lost);
    198
+   199   132x          if ($space instanceof Space) {
+   200    29x              $this->spaces[$space->name]->probe($probes);
    201                 }
    202
+   203   132x          $this->spaces['Application']->discardPrevious($now);
    204             }
    205
+   206     6x      public function close(int $applicationCode, string $reason): void
    207             {
+   208     6x          if ($this->lifecycle->failure() instanceof Failure) {
+   209     2x              return;
    210                 }
    211
+   212     6x          $established = $this->peer instanceof TransportParameters;
+   213     6x          $this->lifecycle->close(
+   214     6x              Failures::closed($applicationCode, $reason),
+   215     6x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   216     6x              $established
+   217     5x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   218     6x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   219     6x          );
    220             }
    221
+   222    91x      public function established(): bool
    223             {
+   224    91x          return $this->connected()->peer instanceof TransportParameters;
    225             }
    226
+   227     5x      public function alpn(): string
    228             {
+   229     5x          return $this->connected()->alpn;
    230             }
    231
+   232     9x      public function peer(): ?TransportParameters
    233             {
+   234     9x          return $this->connected()->peer;
    235             }
    236
+   237   106x      public function failure(): ?Failure
    238             {
+   239   106x          return $this->lifecycle->failure();
    240             }
    241
+   242    14x      public function losses(): int
    243             {
+   244    14x          return $this->losses;
    245             }
    246
+   247     1x      public function tracked(): int
    248             {
+   249     1x          return $this->recovery->tracked();
    250             }
    251
+   252    44x      public function openBidirectional(): ?int
    253             {
+   254    44x          return $this->established() ? $this->transfer->openBidirectional() : null;
    255             }
    256
+   257     4x      public function openUnidirectional(): ?int
    258             {
+   259     4x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    260             }
    261
+   262    44x      public function write(int $id, string $bytes, bool $fin): int
    263             {
+   264    44x          return $this->connected()->transfer->write($id, $bytes, $fin);
    265             }
    266
+   267     4x      public function writable(int $id): int
    268             {
+   269     4x          return $this->connected()->transfer->writable($id);
    270             }
    271
+   272    46x      public function read(int $id): string
    273             {
+   274    46x          $bytes = $this->buffered()->transfer->read($id);
    275
+   276    39x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   277    36x              $this->connected();
    278                 }
    279
+   280    33x          return $bytes;
    281             }
    282
+   283    32x      public function finished(int $id): bool
    284             {
+   285    32x          return $this->buffered()->transfer->finished($id);
    286             }
    287
    288             /**
    289              * @return list<int>
    290              */
+   291    12x      public function incoming(): array
    292             {
+   293    12x          return $this->buffered()->transfer->incoming();
    294             }
    295
+   296    11x      public function resetReceived(int $id): ?int
    297             {
+   298    11x          return $this->buffered()->transfer->resetReceived($id);
    299             }
    300
+   301     4x      public function stopReceived(int $id): ?int
    302             {
+   303     4x          return $this->connected()->transfer->stopReceived($id);
    304             }
    305
+   306     3x      public function reset(int $id, int $code): void
    307             {
+   308     3x          $this->connected()->transfer->reset($id, $code);
    309             }
    310
+   311     3x      public function stop(int $id, int $code): void
    312             {
+   313     3x          $this->connected()->transfer->stop($id, $code);
    314             }
    315
+   316   108x      private function connected(): self
    317             {
+   318   108x          $failure = $this->lifecycle->failure();
    319
+   320   108x          if ($failure instanceof Failure) {
+   321    19x              throw $failure;
    322                 }
    323
+   324    99x          return $this;
    325             }
    326
+   327    47x      private function buffered(): self
    328             {
+   329    47x          return $this->draining ? $this : $this->connected();
    330             }
    331
+   332   154x      private function elicited(): int
    333             {
+   334   154x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    335             }
    336
+   337   150x      private function space(PacketType $type): PacketSpace
    338             {
    339                 return match ($type) {
+   340   150x              PacketType::Initial => $this->spaces['Initial'],
+   341   148x              PacketType::Handshake => $this->spaces['Handshake'],
+   342   150x              default => $this->spaces['Application'],
    343                 };
    344             }
    345
+   346     3x      private function versionNegotiation(string $packet): void
    347             {
+   348     3x          $versions = $this->contacted() ? null : Packets::versions($packet);
    349
+   350     3x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   351     1x              $this->lifecycle->fail(Failures::versionNegotiation());
    352                 }
    353             }
    354
+   355     8x      private function retry(string $packet): void
    356             {
+   357     8x          $retry = $this->contacted() ? null : Packets::retry($packet);
    358
+   359     8x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   360     4x              return;
    361                 }
    362
+   363     5x          $this->retryScid = $retry['scid'];
+   364     5x          $this->token = $retry['token'];
+   365     5x          $this->cids->replaceInitial($retry['scid']);
+   366     5x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   367     5x          $this->spaces['Initial']->install($server, $client);
+   368     5x          $this->recovery->discard(Space::Initial);
+   369     5x          $this->spaces['Initial']->resendCrypto();
    370             }
    371
+   372    11x      private function contacted(): bool
    373             {
+   374    11x          return $this->serverScid !== null || $this->retryScid !== null;
    375             }
    376
+   377   148x      private function packet(PacketType $type, string $bytes, int $now): bool
    378             {
+   379   148x          $space = $this->space($type);
    380
+   381   148x          if (!$space->readable()) {
+   382    14x              if (!$space->discarded()) {
+   383     7x                  $space->buffer($bytes);
    384                     }
    385
+   386    14x              return false;
    387                 }
    388
+   389   148x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    390
+   391   148x          if (!$packet instanceof Packet) {
+   392    11x              return false;
    393                 }
    394
+   395   148x          $this->lifecycle->received($now);
    396
+   397   148x          if ($type === PacketType::Initial) {
+   398   148x              if ($packet->token !== '') {
+   399     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    400                     }
    401
+   402   146x              if ($this->serverScid === null) {
+   403   146x                  $this->serverScid = $packet->scid;
+   404   146x                  $this->cids->replaceInitial($packet->scid);
    405                     }
    406                 }
    407
+   408   146x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   409     1x              return true;
    410                 }
    411
+   412   146x          $frames = FrameCodec::parse($packet->payload, $type);
+   413   146x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    414
+   415   146x          if (!$space->accept($packet, $eliciting, $now)) {
+   416     7x              return true;
    417                 }
    418
+   419   146x          foreach ($frames as $frame) {
+   420   146x              if ($frame instanceof Ack) {
+   421   145x                  $this->ack($space, $frame, $now);
+   422   146x              } elseif ($frame instanceof Crypto) {
+   423   146x                  $this->crypto($space, $frame);
+   424   118x              } elseif ($frame instanceof HandshakeDone) {
+   425   106x                  $this->confirmed = true;
+   426   106x                  $this->discard($this->spaces['Handshake']);
+   427    72x              } elseif ($frame instanceof RetireConnectionId) {
+   428     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   429    70x              } elseif ($frame instanceof ConnectionClose) {
+   430    10x                  $this->draining = true;
+   431    10x                  $this->lifecycle->fail(Failures::peerClosed($frame));
    432
+   433    10x                  return true;
    434                     } else {
+   435    62x                  $this->transfer->frame($frame);
    436                     }
    437                 }
    438
+   439   146x          return true;
    440             }
    441
+   442   145x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    443             {
+   444   145x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   445   145x          $space->peerAcked($ack->largest);
    446
+   447   145x          foreach ($acked as $packet) {
+   448   145x              foreach ($packet->frames as $frame) {
+   449   145x                  if ($frame instanceof Crypto) {
+   450   145x                      $space->cryptoAcked($frame);
+   451   106x                  } elseif ($frame instanceof Ack) {
+   452   106x                      $space->acks->acknowledged($frame->largest);
    453                         } else {
+   454    32x                      $this->transfer->acked($frame);
    455                         }
    456                     }
    457                 }
    458
+   459   145x          $this->lost($lost);
    460             }
    461
    462             /**
    463              * @param list<SentPacket> $packets
    464              */
+   465   147x      private function lost(array $packets): void
    466             {
+   467   147x          $this->losses += \count($packets);
    468
+   469   147x          foreach ($packets as $packet) {
+   470    24x              foreach ($packet->frames as $frame) {
+   471    24x                  if ($frame instanceof Crypto) {
+   472     9x                      $this->spaces[$packet->space->name]->cryptoLost($frame);
    473                         } else {
+   474    16x                      $this->transfer->lost($frame);
    475                         }
    476                     }
    477                 }
    478             }
    479
+   480   146x      private function crypto(PacketSpace $space, Crypto $frame): void
    481             {
+   482   146x          $bytes = $space->receiveCrypto($frame);
    483
+   484   146x          if ($bytes === '') {
+   485     4x              return;
    486                 }
    487
+   488   146x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   489   146x              if ($event instanceof SecretsReady) {
+   490   146x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   491   141x              } elseif ($event instanceof Send) {
+   492   141x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    493                     } else {
+   494   141x                  $this->complete($event);
    495                     }
    496                 }
    497             }
    498
+   499   146x      private static function epoch(Space $space): Epoch
    500             {
    501                 return match ($space) {
+   502   146x              Space::Initial => Epoch::Initial,
+   503   145x              Space::Handshake => Epoch::Handshake,
+   504   146x              Space::Application => Epoch::Application,
    505                 };
    506             }
    507
+   508   141x      private function complete(Completed $completed): void
    509             {
+   510   141x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   511   141x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   512   135x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    513
+   514   135x          if ($peer->statelessResetToken !== null) {
+   515   135x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    516                 }
    517
+   518   135x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   519   135x          $this->alpn = $completed->alpn;
+   520   135x          $this->peer = $peer;
+   521   135x          $this->transfer->establish($peer);
    522             }
    523
+   524   132x      private function discard(PacketSpace $space): void
    525             {
+   526   132x          $this->recovery->discard($space->space);
+   527   132x          $space->discard();
    528             }
    529
+   530    19x      private function fail(Failure $failure, ProtocolError $error): void
    531             {
+   532    19x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    533             }
    534
+   535    20x      private function closeSpace(): PacketSpace
    536             {
+   537    20x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    538             }
    539         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
