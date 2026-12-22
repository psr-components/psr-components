[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 216 of 216.

[View on GitHub](https://github.com/psr-components/psr-components/blob/41f66074262d33cb4528052ed64af98d2387a96e/packages/http-client/src/Internal/Quic/Php/Core.php) at `41f6607`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#58 fix\(http-client\): keep responses through a QUIC stateless reset and notice an unreachable server](https://github.com/psr-components/psr-components/pull/58) |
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
     29             private const int UNREACHABLE_PROBES = 2;
     30
     31             private const int MAX_REASON_LENGTH = 256;
     32
     33             private const int CRYPTO_FRAME_TYPE = 0x06;
     34
     35             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     36
     37             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     38
     39             private readonly Recovery $recovery;
     40
     41             private readonly Assembler $assembler;
     42
     43             private readonly ConnectionIds $cids;
     44
     45             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     46             private readonly array $spaces;
     47
     48             private string $token = '';
     49
     50             private ?string $serverScid = null;
     51
     52             private ?string $retryScid = null;
     53
     54             private bool $confirmed = false;
     55
     56             private string $alpn = '';
     57
     58             private ?TransportParameters $peer = null;
     59
     60             private readonly Transfer $transfer;
     61
     62             private readonly Lifecycle $lifecycle;
     63
     64             private int $losses = 0;
     65
     66             private bool $draining = false;
     67
     68             private bool $answered = false;
     69
     70             private bool $unreachable = false;
     71
     72             private int $silentProbes = 0;
     73
     74             /** @param (Closure(int): string)|null $applicationError */
+    75   452x      public function __construct(
     76                 private readonly ClientHandshake $tls,
     77                 TransportParameters $local,
     78                 private readonly string $originalDcid,
     79                 private readonly string $scid,
     80                 private readonly ?int $keyUpdateAfter = null,
     81                 private readonly ?Closure $applicationError = null,
     82             ) {
+    83   452x          $cc = new NewReno();
+    84   452x          $this->recovery = new Recovery(new Rtt(), $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+    85   452x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+    86   452x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+    87   452x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+    88   452x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+    89   452x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+    90   452x          [$client, $server] = InitialSecrets::for($originalDcid);
+    91   452x          $this->spaces['Initial']->install($server, $client);
+    92   452x          $this->spaces['Initial']->sendCrypto($this->tls->start());
     93             }
     94
+    95   430x      public function receive(string $datagram, int $now): void
     96             {
+    97   430x          if ($this->lifecycle->ended($now)) {
+    98    16x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+    99    15x                  $this->lifecycle->answer($now);
    100                     }
    101
+   102    16x              return;
    103                 }
    104
+   105   430x          $this->spaces['Application']->discardPrevious($now);
    106
    107                 try {
+   108   430x              $first = null;
+   109   430x              $opened = false;
    110
+   111   430x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   112   430x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   113   430x                  $first ??= $dcid;
    114
+   115   430x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   116    19x                      continue;
    117                         }
    118
+   119   428x                  if ($type === PacketType::VersionNegotiation) {
+   120     5x                      $this->versionNegotiation($packet);
+   121   425x                  } elseif ($type === PacketType::Retry) {
+   122    10x                      $this->retry($packet);
    123                         } else {
+   124   423x                      $opened = $this->packet($type, $packet, $now) || $opened;
    125                         }
    126
+   127   426x                  if ($this->lifecycle->failure() instanceof Failure) {
+   128    41x                      return;
    129                         }
    130                     }
    131
+   132   407x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   133   407x                  foreach ($this->space($type)->ready() as $packet) {
+   134     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    135
+   136     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   137     1x                          return;
    138                             }
    139                         }
    140                     }
    141
+   142   407x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   143     6x                  $this->draining = true;
+   144     6x                  $this->lifecycle->fail(Failures::statelessReset());
    145
+   146     6x                  return;
    147                     }
    148
+   149   407x              $this->transfer->flow();
+   150    27x          } catch (ProtocolError $error) {
+   151    15x              $this->fail(Failures::local($error), $error);
+   152    12x          } catch (HandshakeFailure $failure) {
+   153    12x              $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    154                 }
    155             }
    156
+   157   452x      public function transmit(int $now): ?string
    158             {
+   159   452x          if ($this->lifecycle->ended($now)) {
+   160   151x              $close = $this->lifecycle->closing($now);
    161
+   162   151x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    163                 }
    164
+   165   451x          if ($this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   166     2x              $this->spaces['Application']->update();
    167                 }
    168
+   169   451x          $elicited = $this->elicited();
+   170   451x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
    171
+   172   451x          if ($this->elicited() > $elicited) {
+   173   451x              $this->lifecycle->sent($now);
    174                 }
    175
+   176   451x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   177   398x              $this->discard($this->spaces['Initial']);
    178                 }
    179
+   180   451x          return $datagram;
    181             }
    182
+   183   437x      public function timer(): ?int
    184             {
+   185   437x          if ($this->lifecycle->failure() instanceof Failure) {
+   186    83x              return $this->lifecycle->timer();
    187                 }
    188
+   189   436x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    190
+   191   436x          foreach ($this->spaces as $space) {
+   192   436x              if ($space->write() instanceof Keys) {
+   193   436x                  $times[] = $this->assembler->due($space);
    194                     }
    195                 }
    196
+   197   436x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    198
+   199   436x          return $times === [] ? null : min($times);
    200             }
    201
+   202   402x      public function expire(int $now): void
    203             {
+   204   402x          if ($this->lifecycle->ended($now)) {
+   205    16x              return;
    206                 }
    207
+   208   401x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   209   401x          $this->lost($lost);
    210
+   211   401x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   212     4x              $this->draining = true;
+   213     4x              $this->lifecycle->fail(Failures::unreachable());
    214
+   215     4x              return;
    216                 }
    217
+   218   401x          if ($space instanceof Space) {
+   219    45x              $this->spaces[$space->name]->probe($probes);
    220                 }
    221
+   222   401x          if ($this->lifecycle->pingDue($now)) {
+   223     1x              $this->spaces['Application']->ping();
    224                 }
    225
+   226   401x          $this->spaces['Application']->discardPrevious($now);
    227             }
    228
+   229   228x      public function keepAlive(bool $on): void
    230             {
+   231   228x          $this->lifecycle->keepAlive($on);
    232             }
    233
+   234    62x      public function close(int $applicationCode, string $reason): void
    235             {
+   236    62x          if ($this->lifecycle->failure() instanceof Failure) {
+   237     2x              return;
    238                 }
    239
+   240    62x          $established = $this->peer instanceof TransportParameters;
+   241    62x          $this->lifecycle->close(
+   242    62x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   243    62x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   244    62x              $established
+   245    48x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   246    62x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   247    62x          );
    248             }
    249
+   250   380x      public function established(): bool
    251             {
+   252   380x          return $this->connected()->peer instanceof TransportParameters;
    253             }
    254
+   255     5x      public function alpn(): string
    256             {
+   257     5x          return $this->connected()->alpn;
    258             }
    259
+   260     9x      public function peer(): ?TransportParameters
    261             {
+   262     9x          return $this->connected()->peer;
    263             }
    264
+   265   397x      public function failure(): ?Failure
    266             {
+   267   397x          return $this->lifecycle->failure();
    268             }
    269
+   270    10x      public function unreachable(): void
    271             {
+   272    10x          $this->unreachable = true;
    273             }
    274
+   275    24x      public function answered(): bool
    276             {
+   277    24x          return $this->answered;
    278             }
    279
+   280    14x      public function losses(): int
    281             {
+   282    14x          return $this->losses;
    283             }
    284
+   285     1x      public function tracked(): int
    286             {
+   287     1x          return $this->recovery->tracked();
    288             }
    289
+   290   290x      public function openBidirectional(): ?int
    291             {
+   292   290x          return $this->established() ? $this->transfer->openBidirectional() : null;
    293             }
    294
+   295   233x      public function availableBidirectional(): int
    296             {
+   297   233x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    298             }
    299
+   300   234x      public function openUnidirectional(): ?int
    301             {
+   302   234x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    303             }
    304
+   305   291x      public function write(int $id, string $bytes, bool $fin): int
    306             {
+   307   291x          return $this->connected()->transfer->write($id, $bytes, $fin);
    308             }
    309
+   310    14x      public function writable(int $id): int
    311             {
+   312    14x          return $this->connected()->transfer->writable($id);
    313             }
    314
+   315   289x      public function read(int $id): string
    316             {
+   317   289x          $bytes = $this->buffered()->transfer->read($id);
    318
+   319   285x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   320   279x              $this->connected();
    321                 }
    322
+   323   277x          return $bytes;
    324             }
    325
+   326   271x      public function finished(int $id): bool
    327             {
+   328   271x          return $this->buffered()->transfer->finished($id);
    329             }
    330
    331             /**
    332              * @return list<int>
    333              */
+   334   243x      public function incoming(): array
    335             {
+   336   243x          return $this->buffered()->transfer->incoming();
    337             }
    338
+   339   240x      public function resetReceived(int $id): ?int
    340             {
+   341   240x          return $this->buffered()->transfer->resetReceived($id);
    342             }
    343
+   344   235x      public function stopReceived(int $id): ?int
    345             {
+   346   235x          return $this->connected()->transfer->stopReceived($id);
    347             }
    348
+   349    38x      public function reset(int $id, int $code): void
    350             {
+   351    38x          $this->connected()->transfer->reset($id, $code);
    352             }
    353
+   354    41x      public function stop(int $id, int $code): void
    355             {
+   356    41x          $this->connected()->transfer->stop($id, $code);
    357             }
    358
+   359   398x      private function connected(): self
    360             {
+   361   398x          $failure = $this->lifecycle->failure();
    362
+   363   398x          if ($failure instanceof Failure) {
+   364    28x              throw $failure;
    365                 }
    366
+   367   389x          return $this;
    368             }
    369
+   370   292x      private function buffered(): self
    371             {
+   372   292x          return $this->draining ? $this : $this->connected();
    373             }
    374
+   375   451x      private function elicited(): int
    376             {
+   377   451x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    378             }
    379
+   380   428x      private function space(PacketType $type): PacketSpace
    381             {
    382                 return match ($type) {
+   383   428x              PacketType::Initial => $this->spaces['Initial'],
+   384   426x              PacketType::Handshake => $this->spaces['Handshake'],
+   385   428x              default => $this->spaces['Application'],
    386                 };
    387             }
    388
+   389     5x      private function versionNegotiation(string $packet): void
    390             {
+   391     5x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   392     5x          $this->answered = $this->answered || $versions !== null;
    393
+   394     5x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   395     2x              $this->lifecycle->fail(Failures::versionNegotiation());
    396                 }
    397             }
    398
+   399    10x      private function retry(string $packet): void
    400             {
+   401    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    402
+   403    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   404     5x              return;
    405                 }
    406
+   407     6x          $this->answered = true;
+   408     6x          $this->retryScid = $retry['scid'];
+   409     6x          $this->token = $retry['token'];
+   410     6x          $this->cids->replaceInitial($retry['scid']);
+   411     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   412     6x          $this->spaces['Initial']->install($server, $client);
+   413     6x          $this->recovery->discard(Space::Initial);
+   414     6x          $this->spaces['Initial']->resendCrypto();
    415             }
    416
+   417    15x      private function contacted(): bool
    418             {
+   419    15x          return $this->serverScid !== null || $this->retryScid !== null;
    420             }
    421
+   422   423x      private function packet(PacketType $type, string $bytes, int $now): bool
    423             {
+   424   423x          $space = $this->space($type);
    425
+   426   423x          if (!$space->readable()) {
+   427    15x              if (!$space->discarded()) {
+   428     7x                  $space->buffer($bytes);
    429                     }
    430
+   431    15x              return false;
    432                 }
    433
+   434   423x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    435
+   436   423x          if (!$packet instanceof Packet) {
+   437     8x              return false;
    438                 }
    439
+   440   423x          $this->answered = true;
+   441   423x          $this->lifecycle->received($now);
+   442   423x          $this->unreachable = false;
+   443   423x          $this->silentProbes = 0;
    444
+   445   423x          if ($type === PacketType::Initial) {
+   446   423x              if ($packet->token !== '') {
+   447     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    448                     }
    449
+   450   421x              if ($this->serverScid === null) {
+   451   421x                  $this->serverScid = $packet->scid;
+   452   421x                  $this->cids->replaceInitial($packet->scid);
    453                     }
    454                 }
    455
+   456   421x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   457     1x              return true;
    458                 }
    459
+   460   421x          $frames = FrameCodec::parse($packet->payload, $type);
+   461   421x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    462
+   463   421x          if (!$space->accept($packet, $eliciting, $now)) {
+   464     7x              return true;
    465                 }
    466
+   467   421x          foreach ($frames as $frame) {
+   468   421x              if ($frame instanceof Ack) {
+   469   420x                  $this->ack($space, $frame, $now);
+   470   421x              } elseif ($frame instanceof Crypto) {
+   471   421x                  $this->crypto($space, $frame);
+   472   369x              } elseif ($frame instanceof HandshakeDone) {
+   473   354x                  $this->confirmed = true;
+   474   354x                  $this->discard($this->spaces['Handshake']);
+   475   320x              } elseif ($frame instanceof RetireConnectionId) {
+   476     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   477   318x              } elseif ($frame instanceof ConnectionClose) {
+   478    40x                  $this->draining = true;
+   479    40x                  $this->lifecycle->fail(Failures::peerClosed($frame, $this->applicationError));
    480
+   481    40x                  return true;
    482                     } else {
+   483   308x                  $this->transfer->frame($frame);
    484                     }
    485                 }
    486
+   487   421x          return true;
    488             }
    489
+   490   420x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    491             {
+   492   420x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   493   420x          $space->peerAcked($ack->largest);
    494
+   495   420x          foreach ($acked as $packet) {
+   496   420x              foreach ($packet->frames as $frame) {
+   497   420x                  if ($frame instanceof Crypto) {
+   498   420x                      $space->cryptoAcked($frame);
+   499   354x                  } elseif ($frame instanceof Ack) {
+   500   354x                      $space->acks->acknowledged($frame->largest);
    501                         } else {
+   502   277x                      $this->transfer->acked($frame);
    503                         }
    504                     }
    505                 }
    506
+   507   420x          $this->lost($lost);
    508             }
    509
    510             /**
    511              * @param list<SentPacket> $packets
    512              */
+   513   422x      private function lost(array $packets): void
    514             {
+   515   422x          $this->losses += \count($packets);
    516
+   517   422x          foreach ($packets as $packet) {
+   518    31x              foreach ($packet->frames as $frame) {
+   519    31x                  if ($frame instanceof Crypto) {
+   520    14x                      $this->spaces[$packet->space->name]->cryptoLost($frame);
    521                         } else {
+   522    18x                      $this->transfer->lost($frame);
    523                         }
    524                     }
    525                 }
    526             }
    527
+   528   421x      private function crypto(PacketSpace $space, Crypto $frame): void
    529             {
+   530   421x          $bytes = $space->receiveCrypto($frame);
    531
+   532   421x          if ($bytes === '') {
+   533     5x              return;
    534                 }
    535
+   536   421x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   537   421x              if ($event instanceof SecretsReady) {
+   538   421x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   539   405x              } elseif ($event instanceof Send) {
+   540   405x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    541                     } else {
+   542   405x                  $this->complete($event);
    543                     }
    544                 }
    545             }
    546
+   547   421x      private static function epoch(Space $space): Epoch
    548             {
    549                 return match ($space) {
+   550   421x              Space::Initial => Epoch::Initial,
+   551   417x              Space::Handshake => Epoch::Handshake,
+   552   421x              Space::Application => Epoch::Application,
    553                 };
    554             }
    555
+   556   405x      private function complete(Completed $completed): void
    557             {
+   558   405x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   559   405x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   560   399x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    561
+   562   399x          if ($peer->statelessResetToken !== null) {
+   563   399x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    564                 }
    565
+   566   399x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   567   399x          $this->alpn = $completed->alpn;
+   568   399x          $this->peer = $peer;
+   569   399x          $this->transfer->establish($peer);
    570             }
    571
+   572   398x      private function discard(PacketSpace $space): void
    573             {
+   574   398x          $this->recovery->discard($space->space);
+   575   398x          $space->discard();
    576             }
    577
+   578    27x      private function fail(Failure $failure, ProtocolError $error): void
    579             {
+   580    27x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    581             }
    582
+   583    41x      private function closeSpace(): PacketSpace
    584             {
+   585    41x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    586             }
    587         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
