[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 204 of 204.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Quic/Php/Core.php) at `ec97527`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |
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
      7         use Closure;
      8         use PsrComponents\Http\Client\Internal\Io\Failure;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     15         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     16         use PsrComponents\Http\Client\Internal\Tls13\Completed;
     17         use PsrComponents\Http\Client\Internal\Tls13\Epoch;
     18         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     19         use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
     20         use PsrComponents\Http\Client\Internal\Tls13\Send;
     21
     22         /**
     23          * @internal
     24          */
     25         final class Core
     26         {
     27             private const int DEFAULT_MAX_ACK_DELAY_NS = 25_000_000;
     28
     29             private const int MAX_REASON_LENGTH = 256;
     30
     31             private const int CRYPTO_FRAME_TYPE = 0x06;
     32
     33             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     34
     35             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     36
     37             private readonly Recovery $recovery;
     38
     39             private readonly Assembler $assembler;
     40
     41             private readonly ConnectionIds $cids;
     42
     43             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     44             private readonly array $spaces;
     45
     46             private string $token = '';
     47
     48             private ?string $serverScid = null;
     49
     50             private ?string $retryScid = null;
     51
     52             private bool $confirmed = false;
     53
     54             private string $alpn = '';
     55
     56             private ?TransportParameters $peer = null;
     57
     58             private readonly Transfer $transfer;
     59
     60             private readonly Lifecycle $lifecycle;
     61
     62             private int $losses = 0;
     63
     64             private bool $draining = false;
     65
     66             /** @param (Closure(int): string)|null $applicationError */
+    67   404x      public function __construct(
     68                 private readonly ClientHandshake $tls,
     69                 TransportParameters $local,
     70                 private readonly string $originalDcid,
     71                 private readonly string $scid,
     72                 private readonly ?int $keyUpdateAfter = null,
     73                 private readonly ?Closure $applicationError = null,
     74             ) {
+    75   404x          $cc = new NewReno();
+    76   404x          $this->recovery = new Recovery(new Rtt(), $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+    77   404x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+    78   404x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+    79   404x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+    80   404x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+    81   404x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+    82   404x          [$client, $server] = InitialSecrets::for($originalDcid);
+    83   404x          $this->spaces['Initial']->install($server, $client);
+    84   404x          $this->spaces['Initial']->sendCrypto($this->tls->start());
     85             }
     86
+    87   393x      public function receive(string $datagram, int $now): void
     88             {
+    89   393x          if ($this->lifecycle->ended($now)) {
+    90    13x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+    91    12x                  $this->lifecycle->answer($now);
     92                     }
     93
+    94    13x              return;
     95                 }
     96
+    97   393x          $this->spaces['Application']->discardPrevious($now);
     98
     99                 try {
+   100   393x              $first = null;
+   101   393x              $opened = false;
    102
+   103   393x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   104   393x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   105   393x                  $first ??= $dcid;
    106
+   107   393x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   108    14x                      continue;
    109                         }
    110
+   111   391x                  if ($type === PacketType::VersionNegotiation) {
+   112     3x                      $this->versionNegotiation($packet);
+   113   390x                  } elseif ($type === PacketType::Retry) {
+   114     8x                      $this->retry($packet);
    115                         } else {
+   116   390x                      $opened = $this->packet($type, $packet, $now) || $opened;
    117                         }
    118
+   119   389x                  if ($this->lifecycle->failure() instanceof Failure) {
+   120    38x                      return;
    121                         }
    122                     }
    123
+   124   377x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   125   377x                  foreach ($this->space($type)->ready() as $packet) {
+   126     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    127
+   128     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   129     1x                          return;
    130                             }
    131                         }
    132                     }
    133
+   134   377x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   135     5x                  $this->lifecycle->fail(Failures::statelessReset());
    136
+   137     5x                  return;
    138                     }
    139
+   140   377x              $this->transfer->flow();
+   141    21x          } catch (ProtocolError $error) {
+   142    15x              $this->fail(Failures::local($error), $error);
+   143     6x          } catch (HandshakeFailure $failure) {
+   144     6x              $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    145                 }
    146             }
    147
+   148   404x      public function transmit(int $now): ?string
    149             {
+   150   404x          if ($this->lifecycle->ended($now)) {
+   151   122x              $close = $this->lifecycle->closing($now);
    152
+   153   122x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    154                 }
    155
+   156   403x          if ($this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   157     2x              $this->spaces['Application']->update();
    158                 }
    159
+   160   403x          $elicited = $this->elicited();
+   161   403x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
    162
+   163   403x          if ($this->elicited() > $elicited) {
+   164   403x              $this->lifecycle->sent($now);
    165                 }
    166
+   167   403x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   168   372x              $this->discard($this->spaces['Initial']);
    169                 }
    170
+   171   403x          return $datagram;
    172             }
    173
+   174   397x      public function timer(): ?int
    175             {
+   176   397x          if ($this->lifecycle->failure() instanceof Failure) {
+   177    73x              return $this->lifecycle->timer();
    178                 }
    179
+   180   396x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    181
+   182   396x          foreach ($this->spaces as $space) {
+   183   396x              if ($space->write() instanceof Keys) {
+   184   396x                  $times[] = $this->assembler->due($space);
    185                     }
    186                 }
    187
+   188   396x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    189
+   190   396x          return $times === [] ? null : min($times);
    191             }
    192
+   193   373x      public function expire(int $now): void
    194             {
+   195   373x          if ($this->lifecycle->ended($now)) {
+   196    18x              return;
    197                 }
    198
+   199   372x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   200   372x          $this->lost($lost);
    201
+   202   372x          if ($space instanceof Space) {
+   203    33x              $this->spaces[$space->name]->probe($probes);
    204                 }
    205
+   206   372x          if ($this->lifecycle->pingDue($now)) {
+   207     1x              $this->spaces['Application']->ping();
    208                 }
    209
+   210   372x          $this->spaces['Application']->discardPrevious($now);
    211             }
    212
+   213   213x      public function keepAlive(bool $on): void
    214             {
+   215   213x          $this->lifecycle->keepAlive($on);
    216             }
    217
+   218    44x      public function close(int $applicationCode, string $reason): void
    219             {
+   220    44x          if ($this->lifecycle->failure() instanceof Failure) {
+   221     2x              return;
    222                 }
    223
+   224    44x          $established = $this->peer instanceof TransportParameters;
+   225    44x          $this->lifecycle->close(
+   226    44x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   227    44x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   228    44x              $established
+   229    41x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   230    44x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   231    44x          );
    232             }
    233
+   234   338x      public function established(): bool
    235             {
+   236   338x          return $this->connected()->peer instanceof TransportParameters;
    237             }
    238
+   239     5x      public function alpn(): string
    240             {
+   241     5x          return $this->connected()->alpn;
    242             }
    243
+   244     9x      public function peer(): ?TransportParameters
    245             {
+   246     9x          return $this->connected()->peer;
    247             }
    248
+   249   353x      public function failure(): ?Failure
    250             {
+   251   353x          return $this->lifecycle->failure();
    252             }
    253
+   254    14x      public function losses(): int
    255             {
+   256    14x          return $this->losses;
    257             }
    258
+   259     1x      public function tracked(): int
    260             {
+   261     1x          return $this->recovery->tracked();
    262             }
    263
+   264   272x      public function openBidirectional(): ?int
    265             {
+   266   272x          return $this->established() ? $this->transfer->openBidirectional() : null;
    267             }
    268
+   269   218x      public function availableBidirectional(): int
    270             {
+   271   218x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    272             }
    273
+   274   219x      public function openUnidirectional(): ?int
    275             {
+   276   219x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    277             }
    278
+   279   273x      public function write(int $id, string $bytes, bool $fin): int
    280             {
+   281   273x          return $this->connected()->transfer->write($id, $bytes, $fin);
    282             }
    283
+   284    14x      public function writable(int $id): int
    285             {
+   286    14x          return $this->connected()->transfer->writable($id);
    287             }
    288
+   289   272x      public function read(int $id): string
    290             {
+   291   272x          $bytes = $this->buffered()->transfer->read($id);
    292
+   293   265x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   294   261x              $this->connected();
    295                 }
    296
+   297   259x          return $bytes;
    298             }
    299
+   300   255x      public function finished(int $id): bool
    301             {
+   302   255x          return $this->buffered()->transfer->finished($id);
    303             }
    304
    305             /**
    306              * @return list<int>
    307              */
+   308   228x      public function incoming(): array
    309             {
+   310   228x          return $this->buffered()->transfer->incoming();
    311             }
    312
+   313   225x      public function resetReceived(int $id): ?int
    314             {
+   315   225x          return $this->buffered()->transfer->resetReceived($id);
    316             }
    317
+   318   220x      public function stopReceived(int $id): ?int
    319             {
+   320   220x          return $this->connected()->transfer->stopReceived($id);
    321             }
    322
+   323    35x      public function reset(int $id, int $code): void
    324             {
+   325    35x          $this->connected()->transfer->reset($id, $code);
    326             }
    327
+   328    38x      public function stop(int $id, int $code): void
    329             {
+   330    38x          $this->connected()->transfer->stop($id, $code);
    331             }
    332
+   333   356x      private function connected(): self
    334             {
+   335   356x          $failure = $this->lifecycle->failure();
    336
+   337   356x          if ($failure instanceof Failure) {
+   338    26x              throw $failure;
    339                 }
    340
+   341   347x          return $this;
    342             }
    343
+   344   275x      private function buffered(): self
    345             {
+   346   275x          return $this->draining ? $this : $this->connected();
    347             }
    348
+   349   403x      private function elicited(): int
    350             {
+   351   403x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    352             }
    353
+   354   392x      private function space(PacketType $type): PacketSpace
    355             {
    356                 return match ($type) {
+   357   392x              PacketType::Initial => $this->spaces['Initial'],
+   358   390x              PacketType::Handshake => $this->spaces['Handshake'],
+   359   392x              default => $this->spaces['Application'],
    360                 };
    361             }
    362
+   363     3x      private function versionNegotiation(string $packet): void
    364             {
+   365     3x          $versions = $this->contacted() ? null : Packets::versions($packet);
    366
+   367     3x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   368     1x              $this->lifecycle->fail(Failures::versionNegotiation());
    369                 }
    370             }
    371
+   372     8x      private function retry(string $packet): void
    373             {
+   374     8x          $retry = $this->contacted() ? null : Packets::retry($packet);
    375
+   376     8x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   377     4x              return;
    378                 }
    379
+   380     5x          $this->retryScid = $retry['scid'];
+   381     5x          $this->token = $retry['token'];
+   382     5x          $this->cids->replaceInitial($retry['scid']);
+   383     5x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   384     5x          $this->spaces['Initial']->install($server, $client);
+   385     5x          $this->recovery->discard(Space::Initial);
+   386     5x          $this->spaces['Initial']->resendCrypto();
    387             }
    388
+   389    11x      private function contacted(): bool
    390             {
+   391    11x          return $this->serverScid !== null || $this->retryScid !== null;
    392             }
    393
+   394   390x      private function packet(PacketType $type, string $bytes, int $now): bool
    395             {
+   396   390x          $space = $this->space($type);
    397
+   398   390x          if (!$space->readable()) {
+   399    16x              if (!$space->discarded()) {
+   400     7x                  $space->buffer($bytes);
    401                     }
    402
+   403    16x              return false;
    404                 }
    405
+   406   390x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    407
+   408   390x          if (!$packet instanceof Packet) {
+   409     8x              return false;
    410                 }
    411
+   412   390x          $this->lifecycle->received($now);
    413
+   414   390x          if ($type === PacketType::Initial) {
+   415   390x              if ($packet->token !== '') {
+   416     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    417                     }
    418
+   419   388x              if ($this->serverScid === null) {
+   420   388x                  $this->serverScid = $packet->scid;
+   421   388x                  $this->cids->replaceInitial($packet->scid);
    422                     }
    423                 }
    424
+   425   388x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   426     1x              return true;
    427                 }
    428
+   429   388x          $frames = FrameCodec::parse($packet->payload, $type);
+   430   388x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    431
+   432   388x          if (!$space->accept($packet, $eliciting, $now)) {
+   433     7x              return true;
    434                 }
    435
+   436   388x          foreach ($frames as $frame) {
+   437   388x              if ($frame instanceof Ack) {
+   438   387x                  $this->ack($space, $frame, $now);
+   439   388x              } elseif ($frame instanceof Crypto) {
+   440   388x                  $this->crypto($space, $frame);
+   441   351x              } elseif ($frame instanceof HandshakeDone) {
+   442   336x                  $this->confirmed = true;
+   443   336x                  $this->discard($this->spaces['Handshake']);
+   444   304x              } elseif ($frame instanceof RetireConnectionId) {
+   445     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   446   302x              } elseif ($frame instanceof ConnectionClose) {
+   447    38x                  $this->draining = true;
+   448    38x                  $this->lifecycle->fail(Failures::peerClosed($frame, $this->applicationError));
    449
+   450    38x                  return true;
    451                     } else {
+   452   292x                  $this->transfer->frame($frame);
    453                     }
    454                 }
    455
+   456   388x          return true;
    457             }
    458
+   459   387x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    460             {
+   461   387x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   462   387x          $space->peerAcked($ack->largest);
    463
+   464   387x          foreach ($acked as $packet) {
+   465   387x              foreach ($packet->frames as $frame) {
+   466   387x                  if ($frame instanceof Crypto) {
+   467   387x                      $space->cryptoAcked($frame);
+   468   336x                  } elseif ($frame instanceof Ack) {
+   469   336x                      $space->acks->acknowledged($frame->largest);
    470                         } else {
+   471   260x                      $this->transfer->acked($frame);
    472                         }
    473                     }
    474                 }
    475
+   476   387x          $this->lost($lost);
    477             }
    478
    479             /**
    480              * @param list<SentPacket> $packets
    481              */
+   482   389x      private function lost(array $packets): void
    483             {
+   484   389x          $this->losses += \count($packets);
    485
+   486   389x          foreach ($packets as $packet) {
+   487    26x              foreach ($packet->frames as $frame) {
+   488    26x                  if ($frame instanceof Crypto) {
+   489     9x                      $this->spaces[$packet->space->name]->cryptoLost($frame);
    490                         } else {
+   491    18x                      $this->transfer->lost($frame);
    492                         }
    493                     }
    494                 }
    495             }
    496
+   497   388x      private function crypto(PacketSpace $space, Crypto $frame): void
    498             {
+   499   388x          $bytes = $space->receiveCrypto($frame);
    500
+   501   388x          if ($bytes === '') {
+   502     4x              return;
    503                 }
    504
+   505   388x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   506   388x              if ($event instanceof SecretsReady) {
+   507   388x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   508   381x              } elseif ($event instanceof Send) {
+   509   381x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    510                     } else {
+   511   381x                  $this->complete($event);
    512                     }
    513                 }
    514             }
    515
+   516   388x      private static function epoch(Space $space): Epoch
    517             {
    518                 return match ($space) {
+   519   388x              Space::Initial => Epoch::Initial,
+   520   387x              Space::Handshake => Epoch::Handshake,
+   521   388x              Space::Application => Epoch::Application,
    522                 };
    523             }
    524
+   525   381x      private function complete(Completed $completed): void
    526             {
+   527   381x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   528   381x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   529   375x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    530
+   531   375x          if ($peer->statelessResetToken !== null) {
+   532   375x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    533                 }
    534
+   535   375x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   536   375x          $this->alpn = $completed->alpn;
+   537   375x          $this->peer = $peer;
+   538   375x          $this->transfer->establish($peer);
    539             }
    540
+   541   372x      private function discard(PacketSpace $space): void
    542             {
+   543   372x          $this->recovery->discard($space->space);
+   544   372x          $space->discard();
    545             }
    546
+   547    21x      private function fail(Failure $failure, ProtocolError $error): void
    548             {
+   549    21x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    550             }
    551
+   552    24x      private function closeSpace(): PacketSpace
    553             {
+   554    24x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    555             }
    556         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
