[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 234 of 234.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Quic/Php/Core.php) at `76e303a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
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
     31             private const int EARLY_CRYPTO_RESENDS = 4;
     32
     33             private const int MAX_REASON_LENGTH = 256;
     34
     35             private const int CRYPTO_FRAME_TYPE = 0x06;
     36
     37             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     38
     39             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     40
     41             private readonly Recovery $recovery;
     42
     43             private readonly Assembler $assembler;
     44
     45             private readonly ConnectionIds $cids;
     46
     47             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     48             private readonly array $spaces;
     49
     50             private string $token = '';
     51
     52             private ?string $serverScid = null;
     53
     54             private ?string $retryScid = null;
     55
     56             private bool $confirmed = false;
     57
     58             private string $alpn = '';
     59
     60             private ?TransportParameters $peer = null;
     61
     62             private readonly Transfer $transfer;
     63
     64             private readonly Lifecycle $lifecycle;
     65
     66             private int $losses = 0;
     67
     68             private bool $draining = false;
     69
     70             private bool $answered = false;
     71
     72             private bool $unreachable = false;
     73
     74             private int $silentProbes = 0;
     75
     76             private int $earlyResends = 0;
     77
     78             private bool $hastened = false;
     79
     80             private bool $keyUpdated = false;
     81
     82             /** @param (Closure(int): string)|null $applicationError */
+    83   496x      public function __construct(
     84                 private readonly ClientHandshake $tls,
     85                 TransportParameters $local,
     86                 private readonly string $originalDcid,
     87                 private readonly string $scid,
     88                 private readonly ?int $keyUpdateAfter = null,
     89                 private readonly ?Closure $applicationError = null,
     90                 private readonly bool $keyUpdateOnce = false,
     91             ) {
+    92   496x          $cc = new NewReno();
+    93   496x          $this->recovery = new Recovery(new Rtt(), $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+    94   496x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+    95   496x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+    96   496x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+    97   496x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+    98   496x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+    99   496x          [$client, $server] = InitialSecrets::for($originalDcid);
+   100   496x          $this->spaces['Initial']->install($server, $client);
+   101   496x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    102             }
    103
+   104   472x      public function receive(string $datagram, int $now): void
    105             {
+   106   472x          if ($this->lifecycle->ended($now)) {
+   107    17x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   108    15x                  $this->lifecycle->answer($now);
    109                     }
    110
+   111    17x              return;
    112                 }
    113
+   114   472x          $this->spaces['Application']->discardPrevious($now);
    115
    116                 try {
+   117   472x              $first = null;
+   118   472x              $opened = false;
    119
+   120   472x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   121   472x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   122   472x                  $first ??= $dcid;
    123
+   124   472x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   125    19x                      continue;
    126                         }
    127
+   128   470x                  if ($type === PacketType::VersionNegotiation) {
+   129     5x                      $this->versionNegotiation($packet);
+   130   467x                  } elseif ($type === PacketType::Retry) {
+   131    10x                      $this->retry($packet);
    132                         } else {
+   133   465x                      $opened = $this->packet($type, $packet, $now) || $opened;
    134                         }
    135
+   136   468x                  if ($this->lifecycle->failure() instanceof Failure) {
+   137    41x                      return;
    138                         }
    139                     }
    140
+   141   449x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   142   449x                  foreach ($this->space($type)->ready() as $packet) {
+   143     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    144
+   145     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   146     1x                          return;
    147                             }
    148                         }
    149                     }
    150
+   151   449x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   152     6x                  $this->draining = true;
+   153     6x                  $this->lifecycle->fail(Failures::statelessReset());
    154
+   155     6x                  return;
    156                     }
    157
+   158   449x              $this->transfer->flow();
+   159    27x          } catch (ProtocolError $error) {
+   160    15x              $this->fail(Failures::local($error), $error);
+   161    12x          } catch (HandshakeFailure $failure) {
+   162    12x              $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    163                 }
    164             }
    165
+   166   496x      public function transmit(int $now): ?string
    167             {
+   168   496x          if ($this->lifecycle->ended($now)) {
+   169   176x              $close = $this->lifecycle->closing($now);
    170
+   171   176x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    172                 }
    173
+   174   495x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   175     4x              $this->spaces['Application']->update();
+   176     4x              $this->keyUpdated = true;
    177                 }
    178
+   179   495x          foreach ($this->spaces as $space) {
+   180   495x              if ($space->probes > 0 && ($oldest = $this->recovery->oldest($space->space)) instanceof SentPacket) {
+   181    57x                  $this->resend($oldest);
    182                     }
    183                 }
    184
+   185   495x          $elicited = $this->elicited();
+   186   495x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   187   495x          $this->hastened = false;
    188
+   189   495x          if ($this->elicited() > $elicited) {
+   190   495x              $this->lifecycle->sent($now);
    191                 }
    192
+   193   495x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   194   439x              $this->discard($this->spaces['Initial']);
    195                 }
    196
+   197   495x          return $datagram;
    198             }
    199
+   200   479x      public function timer(): ?int
    201             {
+   202   479x          if ($this->lifecycle->failure() instanceof Failure) {
+   203    83x              return $this->lifecycle->timer();
    204                 }
    205
+   206   478x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    207
+   208   478x          foreach ($this->spaces as $space) {
+   209   478x              if ($space->write() instanceof Keys) {
+   210   478x                  $times[] = $this->assembler->due($space);
    211                     }
    212                 }
    213
+   214   478x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    215
+   216   478x          return $times === [] ? null : min($times);
    217             }
    218
+   219   442x      public function expire(int $now): void
    220             {
+   221   442x          if ($this->lifecycle->ended($now)) {
+   222    16x              return;
    223                 }
    224
+   225   441x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   226   441x          $this->lost($lost);
    227
+   228   441x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   229     4x              $this->draining = true;
+   230     4x              $this->lifecycle->fail(Failures::unreachable());
    231
+   232     4x              return;
    233                 }
    234
+   235   441x          if ($space instanceof Space) {
+   236    58x              $this->probe($space, $probes);
    237                 }
    238
+   239   441x          if ($this->lifecycle->pingDue($now)) {
+   240     1x              $this->spaces['Application']->ping();
    241                 }
    242
+   243   441x          $this->spaces['Application']->discardPrevious($now);
    244             }
    245
+   246   237x      public function keepAlive(bool $on): void
    247             {
+   248   237x          $this->lifecycle->keepAlive($on);
    249             }
    250
+   251    87x      public function close(int $applicationCode, string $reason): void
    252             {
+   253    87x          if ($this->lifecycle->failure() instanceof Failure) {
+   254     2x              return;
    255                 }
    256
+   257    87x          $established = $this->peer instanceof TransportParameters;
+   258    87x          $this->lifecycle->close(
+   259    87x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   260    87x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   261    87x              $established
+   262    73x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   263    87x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   264    87x          );
    265             }
    266
+   267   418x      public function established(): bool
    268             {
+   269   418x          return $this->connected()->peer instanceof TransportParameters;
    270             }
    271
+   272     5x      public function alpn(): string
    273             {
+   274     5x          return $this->connected()->alpn;
    275             }
    276
+   277     9x      public function peer(): ?TransportParameters
    278             {
+   279     9x          return $this->connected()->peer;
    280             }
    281
+   282   430x      public function failure(): ?Failure
    283             {
+   284   430x          return $this->lifecycle->failure();
    285             }
    286
+   287    10x      public function unreachable(): void
    288             {
+   289    10x          $this->unreachable = true;
    290             }
    291
+   292    24x      public function answered(): bool
    293             {
+   294    24x          return $this->answered;
    295             }
    296
+   297    14x      public function losses(): int
    298             {
+   299    14x          return $this->losses;
    300             }
    301
+   302     1x      public function tracked(): int
    303             {
+   304     1x          return $this->recovery->tracked();
    305             }
    306
+   307   324x      public function openBidirectional(): ?int
    308             {
+   309   324x          return $this->established() ? $this->transfer->openBidirectional() : null;
    310             }
    311
+   312   243x      public function availableBidirectional(): int
    313             {
+   314   243x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    315             }
    316
+   317   243x      public function openUnidirectional(): ?int
    318             {
+   319   243x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    320             }
    321
+   322   325x      public function write(int $id, string $bytes, bool $fin): int
    323             {
+   324   325x          return $this->connected()->transfer->write($id, $bytes, $fin);
    325             }
    326
+   327    14x      public function writable(int $id): int
    328             {
+   329    14x          return $this->connected()->transfer->writable($id);
    330             }
    331
+   332   319x      public function read(int $id): string
    333             {
+   334   319x          $bytes = $this->buffered()->transfer->read($id);
    335
+   336   315x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   337   309x              $this->connected();
    338                 }
    339
+   340   307x          return $bytes;
    341             }
    342
+   343   301x      public function finished(int $id): bool
    344             {
+   345   301x          return $this->buffered()->transfer->finished($id);
    346             }
    347
    348             /**
    349              * @return list<int>
    350              */
+   351   253x      public function incoming(): array
    352             {
+   353   253x          return $this->buffered()->transfer->incoming();
    354             }
    355
+   356   265x      public function resetReceived(int $id): ?int
    357             {
+   358   265x          return $this->buffered()->transfer->resetReceived($id);
    359             }
    360
+   361   246x      public function stopReceived(int $id): ?int
    362             {
+   363   246x          return $this->connected()->transfer->stopReceived($id);
    364             }
    365
+   366    42x      public function reset(int $id, int $code): void
    367             {
+   368    42x          $this->connected()->transfer->reset($id, $code);
    369             }
    370
+   371    47x      public function stop(int $id, int $code): void
    372             {
+   373    47x          $this->connected()->transfer->stop($id, $code);
    374             }
    375
+   376   437x      private function connected(): self
    377             {
+   378   437x          $failure = $this->lifecycle->failure();
    379
+   380   437x          if ($failure instanceof Failure) {
+   381    28x              throw $failure;
    382                 }
    383
+   384   428x          return $this;
    385             }
    386
+   387   322x      private function buffered(): self
    388             {
+   389   322x          return $this->draining ? $this : $this->connected();
    390             }
    391
+   392   495x      private function elicited(): int
    393             {
+   394   495x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    395             }
    396
+   397   470x      private function space(PacketType $type): PacketSpace
    398             {
    399                 return match ($type) {
+   400   470x              PacketType::Initial => $this->spaces['Initial'],
+   401   468x              PacketType::Handshake => $this->spaces['Handshake'],
+   402   470x              default => $this->spaces['Application'],
    403                 };
    404             }
    405
+   406     5x      private function versionNegotiation(string $packet): void
    407             {
+   408     5x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   409     5x          $this->answered = $this->answered || $versions !== null;
    410
+   411     5x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   412     2x              $this->lifecycle->fail(Failures::versionNegotiation());
    413                 }
    414             }
    415
+   416    10x      private function retry(string $packet): void
    417             {
+   418    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    419
+   420    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   421     5x              return;
    422                 }
    423
+   424     6x          $this->answered = true;
+   425     6x          $this->retryScid = $retry['scid'];
+   426     6x          $this->token = $retry['token'];
+   427     6x          $this->cids->replaceInitial($retry['scid']);
+   428     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   429     6x          $this->spaces['Initial']->install($server, $client);
+   430     6x          $this->recovery->discard(Space::Initial);
+   431     6x          $this->spaces['Initial']->resendCrypto();
    432             }
    433
+   434    15x      private function contacted(): bool
    435             {
+   436    15x          return $this->serverScid !== null || $this->retryScid !== null;
    437             }
    438
+   439   465x      private function packet(PacketType $type, string $bytes, int $now): bool
    440             {
+   441   465x          $space = $this->space($type);
    442
+   443   465x          if (!$space->readable()) {
+   444    19x              if (!$space->discarded()) {
+   445     7x                  $space->buffer($bytes);
+   446    14x              } elseif ($type === PacketType::Initial) {
+   447     7x                  $this->hasten();
    448                     }
    449
+   450    19x              return false;
    451                 }
    452
+   453   465x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    454
+   455   465x          if (!$packet instanceof Packet) {
+   456     8x              return false;
    457                 }
    458
+   459   465x          $this->answered = true;
+   460   465x          $this->lifecycle->received($now);
+   461   465x          $this->unreachable = false;
+   462   465x          $this->silentProbes = 0;
    463
+   464   465x          if ($type === PacketType::Initial) {
+   465   465x              if ($packet->token !== '') {
+   466     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    467                     }
    468
+   469   463x              if ($this->serverScid === null) {
+   470   463x                  $this->serverScid = $packet->scid;
+   471   463x                  $this->cids->replaceInitial($packet->scid);
    472                     }
    473                 }
    474
+   475   463x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   476     1x              return true;
    477                 }
    478
+   479   463x          $frames = FrameCodec::parse($packet->payload, $type);
+   480   463x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    481
+   482   463x          if (!$space->accept($packet, $eliciting, $now)) {
+   483     7x              return true;
    484                 }
    485
+   486   463x          foreach ($frames as $frame) {
+   487   463x              if ($frame instanceof Ack) {
+   488   462x                  $this->ack($space, $frame, $now);
+   489   462x              } elseif ($frame instanceof Crypto) {
+   490   462x                  $this->crypto($space, $frame);
+   491   403x              } elseif ($frame instanceof HandshakeDone) {
+   492   388x                  $this->confirmed = true;
+   493   388x                  $this->discard($this->spaces['Handshake']);
+   494   352x              } elseif ($frame instanceof RetireConnectionId) {
+   495     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   496   350x              } elseif ($frame instanceof ConnectionClose) {
+   497    40x                  $this->draining = true;
+   498    40x                  $this->lifecycle->fail(Failures::peerClosed($frame, $this->applicationError));
    499
+   500    40x                  return true;
    501                     } else {
+   502   340x                  $this->transfer->frame($frame);
    503                     }
    504                 }
    505
+   506   463x          return true;
    507             }
    508
+   509   462x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    510             {
+   511   462x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   512   462x          $space->peerAcked($ack->largest);
    513
+   514   462x          foreach ($acked as $packet) {
+   515   462x              foreach ($packet->frames as $frame) {
+   516   462x                  if ($frame instanceof Crypto) {
+   517   462x                      $space->cryptoAcked($frame);
+   518   388x                  } elseif ($frame instanceof Ack) {
+   519   388x                      $space->acks->acknowledged($frame->largest);
    520                         } else {
+   521   317x                      $this->transfer->acked($frame);
    522                         }
    523                     }
    524                 }
    525
+   526   462x          $this->lost($lost);
    527             }
    528
    529             /**
    530              * @param list<SentPacket> $packets
    531              */
+   532   466x      private function lost(array $packets): void
    533             {
+   534   466x          $this->losses += \count($packets);
    535
+   536   466x          foreach ($packets as $packet) {
+   537    31x              $this->resend($packet);
    538                 }
    539             }
    540
+   541    58x      private function probe(Space $expired, int $probes): void
    542             {
+   543    58x          foreach ($this->spaces as $space) {
+   544    58x              if ($space->space === $expired) {
+   545    58x                  $space->probe($probes);
+   546    58x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   547     8x                  $space->probe(1);
    548                     }
    549                 }
    550             }
    551
+   552    59x      private function resend(SentPacket $packet): void
    553             {
+   554    59x          foreach ($packet->frames as $frame) {
+   555    55x              if ($frame instanceof Crypto) {
+   556    29x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    557                     } else {
+   558    37x                  $this->transfer->lost($frame);
    559                     }
    560                 }
    561             }
    562
+   563   462x      private function crypto(PacketSpace $space, Crypto $frame): void
    564             {
+   565   462x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   566     5x              $this->hasten();
    567                 }
    568
+   569   462x          $bytes = $space->receiveCrypto($frame);
    570
+   571   462x          if ($bytes === '') {
+   572     8x              return;
    573                 }
    574
+   575   462x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   576   462x              if ($event instanceof SecretsReady) {
+   577   462x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   578   446x              } elseif ($event instanceof Send) {
+   579   446x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    580                     } else {
+   581   446x                  $this->complete($event);
    582                     }
    583                 }
    584             }
    585
+   586     8x      private function hasten(): void
    587             {
+   588     8x          if (!$this->hastened && $this->earlyResends < self::EARLY_CRYPTO_RESENDS && $this->spaces['Handshake']->resendCrypto()) {
+   589     6x              ++$this->earlyResends;
+   590     6x              $this->hastened = true;
    591                 }
    592             }
    593
+   594   462x      private static function epoch(Space $space): Epoch
    595             {
    596                 return match ($space) {
+   597   462x              Space::Initial => Epoch::Initial,
+   598   458x              Space::Handshake => Epoch::Handshake,
+   599   462x              Space::Application => Epoch::Application,
    600                 };
    601             }
    602
+   603   446x      private function complete(Completed $completed): void
    604             {
+   605   446x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   606   446x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   607   440x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    608
+   609   440x          if ($peer->statelessResetToken !== null) {
+   610   440x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    611                 }
    612
+   613   440x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   614   440x          $this->alpn = $completed->alpn;
+   615   440x          $this->peer = $peer;
+   616   440x          $this->transfer->establish($peer);
    617             }
    618
+   619   439x      private function discard(PacketSpace $space): void
    620             {
+   621   439x          $this->recovery->discard($space->space);
+   622   439x          $space->discard();
    623             }
    624
+   625    27x      private function fail(Failure $failure, ProtocolError $error): void
    626             {
+   627    27x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    628             }
    629
+   630    42x      private function closeSpace(): PacketSpace
    631             {
+   632    42x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    633             }
    634         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
