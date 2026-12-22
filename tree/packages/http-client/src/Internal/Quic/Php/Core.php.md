[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 208 of 208.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/Core.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |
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
     66             private bool $answered = false;
     67
     68             /** @param (Closure(int): string)|null $applicationError */
+    69   447x      public function __construct(
     70                 private readonly ClientHandshake $tls,
     71                 TransportParameters $local,
     72                 private readonly string $originalDcid,
     73                 private readonly string $scid,
     74                 private readonly ?int $keyUpdateAfter = null,
     75                 private readonly ?Closure $applicationError = null,
     76             ) {
+    77   447x          $cc = new NewReno();
+    78   447x          $this->recovery = new Recovery(new Rtt(), $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+    79   447x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+    80   447x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+    81   447x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+    82   447x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+    83   447x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+    84   447x          [$client, $server] = InitialSecrets::for($originalDcid);
+    85   447x          $this->spaces['Initial']->install($server, $client);
+    86   447x          $this->spaces['Initial']->sendCrypto($this->tls->start());
     87             }
     88
+    89   425x      public function receive(string $datagram, int $now): void
     90             {
+    91   425x          if ($this->lifecycle->ended($now)) {
+    92    16x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+    93    15x                  $this->lifecycle->answer($now);
     94                     }
     95
+    96    16x              return;
     97                 }
     98
+    99   425x          $this->spaces['Application']->discardPrevious($now);
    100
    101                 try {
+   102   425x              $first = null;
+   103   425x              $opened = false;
    104
+   105   425x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   106   425x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   107   425x                  $first ??= $dcid;
    108
+   109   425x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   110    18x                      continue;
    111                         }
    112
+   113   423x                  if ($type === PacketType::VersionNegotiation) {
+   114     5x                      $this->versionNegotiation($packet);
+   115   420x                  } elseif ($type === PacketType::Retry) {
+   116    10x                      $this->retry($packet);
    117                         } else {
+   118   418x                      $opened = $this->packet($type, $packet, $now) || $opened;
    119                         }
    120
+   121   421x                  if ($this->lifecycle->failure() instanceof Failure) {
+   122    41x                      return;
    123                         }
    124                     }
    125
+   126   402x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   127   402x                  foreach ($this->space($type)->ready() as $packet) {
+   128     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    129
+   130     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   131     1x                          return;
    132                             }
    133                         }
    134                     }
    135
+   136   402x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   137     5x                  $this->lifecycle->fail(Failures::statelessReset());
    138
+   139     5x                  return;
    140                     }
    141
+   142   402x              $this->transfer->flow();
+   143    27x          } catch (ProtocolError $error) {
+   144    15x              $this->fail(Failures::local($error), $error);
+   145    12x          } catch (HandshakeFailure $failure) {
+   146    12x              $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    147                 }
    148             }
    149
+   150   447x      public function transmit(int $now): ?string
    151             {
+   152   447x          if ($this->lifecycle->ended($now)) {
+   153   148x              $close = $this->lifecycle->closing($now);
    154
+   155   148x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    156                 }
    157
+   158   446x          if ($this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   159     2x              $this->spaces['Application']->update();
    160                 }
    161
+   162   446x          $elicited = $this->elicited();
+   163   446x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
    164
+   165   446x          if ($this->elicited() > $elicited) {
+   166   446x              $this->lifecycle->sent($now);
    167                 }
    168
+   169   446x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   170   393x              $this->discard($this->spaces['Initial']);
    171                 }
    172
+   173   446x          return $datagram;
    174             }
    175
+   176   432x      public function timer(): ?int
    177             {
+   178   432x          if ($this->lifecycle->failure() instanceof Failure) {
+   179    81x              return $this->lifecycle->timer();
    180                 }
    181
+   182   431x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    183
+   184   431x          foreach ($this->spaces as $space) {
+   185   431x              if ($space->write() instanceof Keys) {
+   186   431x                  $times[] = $this->assembler->due($space);
    187                     }
    188                 }
    189
+   190   431x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    191
+   192   431x          return $times === [] ? null : min($times);
    193             }
    194
+   195   397x      public function expire(int $now): void
    196             {
+   197   397x          if ($this->lifecycle->ended($now)) {
+   198    18x              return;
    199                 }
    200
+   201   396x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   202   396x          $this->lost($lost);
    203
+   204   396x          if ($space instanceof Space) {
+   205    43x              $this->spaces[$space->name]->probe($probes);
    206                 }
    207
+   208   396x          if ($this->lifecycle->pingDue($now)) {
+   209     1x              $this->spaces['Application']->ping();
    210                 }
    211
+   212   396x          $this->spaces['Application']->discardPrevious($now);
    213             }
    214
+   215   226x      public function keepAlive(bool $on): void
    216             {
+   217   226x          $this->lifecycle->keepAlive($on);
    218             }
    219
+   220    62x      public function close(int $applicationCode, string $reason): void
    221             {
+   222    62x          if ($this->lifecycle->failure() instanceof Failure) {
+   223     2x              return;
    224                 }
    225
+   226    62x          $established = $this->peer instanceof TransportParameters;
+   227    62x          $this->lifecycle->close(
+   228    62x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   229    62x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   230    62x              $established
+   231    48x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   232    62x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   233    62x          );
    234             }
    235
+   236   375x      public function established(): bool
    237             {
+   238   375x          return $this->connected()->peer instanceof TransportParameters;
    239             }
    240
+   241     5x      public function alpn(): string
    242             {
+   243     5x          return $this->connected()->alpn;
    244             }
    245
+   246     9x      public function peer(): ?TransportParameters
    247             {
+   248     9x          return $this->connected()->peer;
    249             }
    250
+   251   392x      public function failure(): ?Failure
    252             {
+   253   392x          return $this->lifecycle->failure();
    254             }
    255
+   256    24x      public function answered(): bool
    257             {
+   258    24x          return $this->answered;
    259             }
    260
+   261    14x      public function losses(): int
    262             {
+   263    14x          return $this->losses;
    264             }
    265
+   266     1x      public function tracked(): int
    267             {
+   268     1x          return $this->recovery->tracked();
    269             }
    270
+   271   285x      public function openBidirectional(): ?int
    272             {
+   273   285x          return $this->established() ? $this->transfer->openBidirectional() : null;
    274             }
    275
+   276   231x      public function availableBidirectional(): int
    277             {
+   278   231x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    279             }
    280
+   281   232x      public function openUnidirectional(): ?int
    282             {
+   283   232x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    284             }
    285
+   286   286x      public function write(int $id, string $bytes, bool $fin): int
    287             {
+   288   286x          return $this->connected()->transfer->write($id, $bytes, $fin);
    289             }
    290
+   291    14x      public function writable(int $id): int
    292             {
+   293    14x          return $this->connected()->transfer->writable($id);
    294             }
    295
+   296   285x      public function read(int $id): string
    297             {
+   298   285x          $bytes = $this->buffered()->transfer->read($id);
    299
+   300   278x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   301   274x              $this->connected();
    302                 }
    303
+   304   272x          return $bytes;
    305             }
    306
+   307   268x      public function finished(int $id): bool
    308             {
+   309   268x          return $this->buffered()->transfer->finished($id);
    310             }
    311
    312             /**
    313              * @return list<int>
    314              */
+   315   241x      public function incoming(): array
    316             {
+   317   241x          return $this->buffered()->transfer->incoming();
    318             }
    319
+   320   238x      public function resetReceived(int $id): ?int
    321             {
+   322   238x          return $this->buffered()->transfer->resetReceived($id);
    323             }
    324
+   325   233x      public function stopReceived(int $id): ?int
    326             {
+   327   233x          return $this->connected()->transfer->stopReceived($id);
    328             }
    329
+   330    38x      public function reset(int $id, int $code): void
    331             {
+   332    38x          $this->connected()->transfer->reset($id, $code);
    333             }
    334
+   335    41x      public function stop(int $id, int $code): void
    336             {
+   337    41x          $this->connected()->transfer->stop($id, $code);
    338             }
    339
+   340   393x      private function connected(): self
    341             {
+   342   393x          $failure = $this->lifecycle->failure();
    343
+   344   393x          if ($failure instanceof Failure) {
+   345    28x              throw $failure;
    346                 }
    347
+   348   384x          return $this;
    349             }
    350
+   351   288x      private function buffered(): self
    352             {
+   353   288x          return $this->draining ? $this : $this->connected();
    354             }
    355
+   356   446x      private function elicited(): int
    357             {
+   358   446x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    359             }
    360
+   361   423x      private function space(PacketType $type): PacketSpace
    362             {
    363                 return match ($type) {
+   364   423x              PacketType::Initial => $this->spaces['Initial'],
+   365   421x              PacketType::Handshake => $this->spaces['Handshake'],
+   366   423x              default => $this->spaces['Application'],
    367                 };
    368             }
    369
+   370     5x      private function versionNegotiation(string $packet): void
    371             {
+   372     5x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   373     5x          $this->answered = $this->answered || $versions !== null;
    374
+   375     5x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   376     2x              $this->lifecycle->fail(Failures::versionNegotiation());
    377                 }
    378             }
    379
+   380    10x      private function retry(string $packet): void
    381             {
+   382    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    383
+   384    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   385     5x              return;
    386                 }
    387
+   388     6x          $this->answered = true;
+   389     6x          $this->retryScid = $retry['scid'];
+   390     6x          $this->token = $retry['token'];
+   391     6x          $this->cids->replaceInitial($retry['scid']);
+   392     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   393     6x          $this->spaces['Initial']->install($server, $client);
+   394     6x          $this->recovery->discard(Space::Initial);
+   395     6x          $this->spaces['Initial']->resendCrypto();
    396             }
    397
+   398    15x      private function contacted(): bool
    399             {
+   400    15x          return $this->serverScid !== null || $this->retryScid !== null;
    401             }
    402
+   403   418x      private function packet(PacketType $type, string $bytes, int $now): bool
    404             {
+   405   418x          $space = $this->space($type);
    406
+   407   418x          if (!$space->readable()) {
+   408    15x              if (!$space->discarded()) {
+   409     7x                  $space->buffer($bytes);
    410                     }
    411
+   412    15x              return false;
    413                 }
    414
+   415   418x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    416
+   417   418x          if (!$packet instanceof Packet) {
+   418     8x              return false;
    419                 }
    420
+   421   418x          $this->answered = true;
+   422   418x          $this->lifecycle->received($now);
    423
+   424   418x          if ($type === PacketType::Initial) {
+   425   418x              if ($packet->token !== '') {
+   426     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    427                     }
    428
+   429   416x              if ($this->serverScid === null) {
+   430   416x                  $this->serverScid = $packet->scid;
+   431   416x                  $this->cids->replaceInitial($packet->scid);
    432                     }
    433                 }
    434
+   435   416x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   436     1x              return true;
    437                 }
    438
+   439   416x          $frames = FrameCodec::parse($packet->payload, $type);
+   440   416x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    441
+   442   416x          if (!$space->accept($packet, $eliciting, $now)) {
+   443     7x              return true;
    444                 }
    445
+   446   416x          foreach ($frames as $frame) {
+   447   416x              if ($frame instanceof Ack) {
+   448   415x                  $this->ack($space, $frame, $now);
+   449   416x              } elseif ($frame instanceof Crypto) {
+   450   416x                  $this->crypto($space, $frame);
+   451   364x              } elseif ($frame instanceof HandshakeDone) {
+   452   349x                  $this->confirmed = true;
+   453   349x                  $this->discard($this->spaces['Handshake']);
+   454   316x              } elseif ($frame instanceof RetireConnectionId) {
+   455     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   456   314x              } elseif ($frame instanceof ConnectionClose) {
+   457    40x                  $this->draining = true;
+   458    40x                  $this->lifecycle->fail(Failures::peerClosed($frame, $this->applicationError));
    459
+   460    40x                  return true;
    461                     } else {
+   462   304x                  $this->transfer->frame($frame);
    463                     }
    464                 }
    465
+   466   416x          return true;
    467             }
    468
+   469   415x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    470             {
+   471   415x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   472   415x          $space->peerAcked($ack->largest);
    473
+   474   415x          foreach ($acked as $packet) {
+   475   415x              foreach ($packet->frames as $frame) {
+   476   415x                  if ($frame instanceof Crypto) {
+   477   415x                      $space->cryptoAcked($frame);
+   478   349x                  } elseif ($frame instanceof Ack) {
+   479   349x                      $space->acks->acknowledged($frame->largest);
    480                         } else {
+   481   273x                      $this->transfer->acked($frame);
    482                         }
    483                     }
    484                 }
    485
+   486   415x          $this->lost($lost);
    487             }
    488
    489             /**
    490              * @param list<SentPacket> $packets
    491              */
+   492   417x      private function lost(array $packets): void
    493             {
+   494   417x          $this->losses += \count($packets);
    495
+   496   417x          foreach ($packets as $packet) {
+   497    31x              foreach ($packet->frames as $frame) {
+   498    31x                  if ($frame instanceof Crypto) {
+   499    14x                      $this->spaces[$packet->space->name]->cryptoLost($frame);
    500                         } else {
+   501    18x                      $this->transfer->lost($frame);
    502                         }
    503                     }
    504                 }
    505             }
    506
+   507   416x      private function crypto(PacketSpace $space, Crypto $frame): void
    508             {
+   509   416x          $bytes = $space->receiveCrypto($frame);
    510
+   511   416x          if ($bytes === '') {
+   512     4x              return;
    513                 }
    514
+   515   416x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   516   416x              if ($event instanceof SecretsReady) {
+   517   416x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   518   400x              } elseif ($event instanceof Send) {
+   519   400x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    520                     } else {
+   521   400x                  $this->complete($event);
    522                     }
    523                 }
    524             }
    525
+   526   416x      private static function epoch(Space $space): Epoch
    527             {
    528                 return match ($space) {
+   529   416x              Space::Initial => Epoch::Initial,
+   530   412x              Space::Handshake => Epoch::Handshake,
+   531   416x              Space::Application => Epoch::Application,
    532                 };
    533             }
    534
+   535   400x      private function complete(Completed $completed): void
    536             {
+   537   400x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   538   400x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   539   394x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    540
+   541   394x          if ($peer->statelessResetToken !== null) {
+   542   394x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    543                 }
    544
+   545   394x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   546   394x          $this->alpn = $completed->alpn;
+   547   394x          $this->peer = $peer;
+   548   394x          $this->transfer->establish($peer);
    549             }
    550
+   551   393x      private function discard(PacketSpace $space): void
    552             {
+   553   393x          $this->recovery->discard($space->space);
+   554   393x          $space->discard();
    555             }
    556
+   557    27x      private function fail(Failure $failure, ProtocolError $error): void
    558             {
+   559    27x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    560             }
    561
+   562    41x      private function closeSpace(): PacketSpace
    563             {
+   564    41x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    565             }
    566         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
