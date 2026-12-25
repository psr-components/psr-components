[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 247 of 247.

[View on GitHub](https://github.com/psr-components/psr-components/blob/6c618952a4ea398a32f6e4a07089384ab1caec5e/packages/http-client/src/Internal/Quic/Php/Core.php) at `6c61895`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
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
      9         use PsrComponents\Http\Client\Internal\Quic\Failures;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
     15         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     16         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     17         use PsrComponents\Http\Client\Internal\Tls13\Completed;
     18         use PsrComponents\Http\Client\Internal\Tls13\Epoch;
     19         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     20         use PsrComponents\Http\Client\Internal\Tls13\SecretsReady;
     21         use PsrComponents\Http\Client\Internal\Tls13\Send;
     22
     23         /**
     24          * @internal
     25          */
     26         final class Core
     27         {
     28             private const int DEFAULT_MAX_ACK_DELAY_NS = 25_000_000;
     29
     30             private const int UNREACHABLE_PROBES = 2;
     31
     32             private const int EARLY_CRYPTO_RESENDS = 4;
     33
     34             private const int REMEMBERED_INITIALS = 16;
     35
     36             private const int MAX_REASON_LENGTH = 256;
     37
     38             private const int CRYPTO_FRAME_TYPE = 0x06;
     39
     40             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     41
     42             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     43
     44             private readonly Rtt $rtt;
     45
     46             private readonly Recovery $recovery;
     47
     48             private readonly Assembler $assembler;
     49
     50             private readonly ConnectionIds $cids;
     51
     52             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     53             private readonly array $spaces;
     54
     55             private string $token = '';
     56
     57             private ?string $serverScid = null;
     58
     59             private ?string $retryScid = null;
     60
     61             private bool $confirmed = false;
     62
     63             private string $alpn = '';
     64
     65             private ?TransportParameters $peer = null;
     66
     67             private readonly Transfer $transfer;
     68
     69             private readonly Lifecycle $lifecycle;
     70
     71             private int $losses = 0;
     72
     73             private bool $draining = false;
     74
     75             private bool $answered = false;
     76
     77             private bool $unreachable = false;
     78
     79             private int $silentProbes = 0;
     80
     81             private int $earlyResends = 0;
     82
     83             private bool $hastened = false;
     84
     85             private ?int $initialHastenedAt = null;
     86
     87             /** @var array<string, true> */
     88             private array $serverInitials = [];
     89
     90             private bool $keyUpdated = false;
     91
     92             /** @param (Closure(int): string)|null $applicationError */
+    93   542x      public function __construct(
     94                 private readonly ClientHandshake $tls,
     95                 TransportParameters $local,
     96                 private readonly string $originalDcid,
     97                 private readonly string $scid,
     98                 private readonly ?int $keyUpdateAfter = null,
     99                 private readonly ?Closure $applicationError = null,
    100                 private readonly bool $keyUpdateOnce = false,
    101             ) {
+   102   542x          $cc = new NewReno();
+   103   542x          $this->rtt = new Rtt();
+   104   542x          $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+   105   542x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+   106   542x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+   107   542x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+   108   542x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+   109   542x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+   110   542x          [$client, $server] = InitialSecrets::for($originalDcid);
+   111   542x          $this->spaces['Initial']->install($server, $client);
+   112   542x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    113             }
    114
+   115   514x      public function receive(string $datagram, int $now): void
    116             {
+   117   514x          if ($this->lifecycle->ended($now)) {
+   118    16x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   119    15x                  $this->lifecycle->answer($now);
    120                     }
    121
+   122    16x              return;
    123                 }
    124
+   125   514x          $this->spaces['Application']->discardPrevious($now);
    126
    127                 try {
+   128   514x              $first = null;
+   129   514x              $opened = false;
    130
+   131   514x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   132   514x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   133   514x                  $first ??= $dcid;
    134
+   135   514x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   136    24x                      continue;
    137                         }
    138
+   139   511x                  if ($type === PacketType::VersionNegotiation) {
+   140    10x                      $this->versionNegotiation($packet);
+   141   503x                  } elseif ($type === PacketType::Retry) {
+   142    10x                      $this->retry($packet);
    143                         } else {
+   144   501x                      $opened = $this->packet($type, $packet, $now) || $opened;
    145                         }
    146
+   147   509x                  if ($this->lifecycle->failure() instanceof Failure) {
+   148    46x                      return;
    149                         }
    150                     }
    151
+   152   486x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   153   486x                  foreach ($this->space($type)->ready() as $packet) {
+   154     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    155
+   156     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   157     1x                          return;
    158                             }
    159                         }
    160                     }
    161
+   162   486x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   163     6x                  $this->draining = true;
+   164     6x                  $this->lifecycle->fail(Failures::statelessReset());
    165
+   166     6x                  return;
    167                     }
    168
+   169   486x              $this->transfer->flow();
+   170    32x          } catch (ProtocolError $error) {
+   171    17x              $this->fail(Failures::local($error->getCode(), $error->getMessage()), $error);
+   172    15x          } catch (HandshakeFailure $failure) {
+   173    15x              $this->fail(Failures::handshake($failure->alert->value, $failure->getMessage()), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    174                 }
    175             }
    176
+   177   542x      public function transmit(int $now): ?string
    178             {
+   179   542x          if ($this->lifecycle->ended($now)) {
+   180   196x              $close = $this->lifecycle->closing($now);
    181
+   182   196x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    183                 }
    184
+   185   541x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   186     4x              $this->spaces['Application']->update();
+   187     4x              $this->keyUpdated = true;
    188                 }
    189
+   190   541x          foreach ($this->spaces as $space) {
+   191   541x              if ($space->probes > 0) {
+   192    71x                  $space->resendCrypto();
+   193    71x                  $oldest = $this->recovery->oldest($space->space);
    194
+   195    71x                  if ($oldest instanceof SentPacket) {
+   196    68x                      $this->resend($oldest);
    197                         }
    198                     }
    199                 }
    200
+   201   541x          $elicited = $this->elicited();
+   202   541x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   203   541x          $this->hastened = false;
    204
+   205   541x          if ($this->elicited() > $elicited) {
+   206   541x              $this->lifecycle->sent($now);
    207                 }
    208
+   209   541x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   210   472x              $this->discard($this->spaces['Initial']);
    211                 }
    212
+   213   541x          return $datagram;
    214             }
    215
+   216   519x      public function timer(): ?int
    217             {
+   218   519x          if ($this->lifecycle->failure() instanceof Failure) {
+   219    93x              return $this->lifecycle->timer();
    220                 }
    221
+   222   517x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    223
+   224   517x          foreach ($this->spaces as $space) {
+   225   517x              if ($space->write() instanceof Keys) {
+   226   517x                  $times[] = $this->assembler->due($space);
    227                     }
    228                 }
    229
+   230   517x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    231
+   232   517x          return $times === [] ? null : min($times);
    233             }
    234
+   235   476x      public function expire(int $now): void
    236             {
+   237   476x          if ($this->lifecycle->ended($now)) {
+   238    17x              return;
    239                 }
    240
+   241   475x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   242   475x          $this->lost($lost);
    243
+   244   475x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   245     5x              $this->draining = true;
+   246     5x              $this->lifecycle->fail(Failures::unreachable());
    247
+   248     5x              return;
    249                 }
    250
+   251   475x          if ($space instanceof Space) {
+   252    69x              $this->probe($space, $probes);
    253                 }
    254
+   255   475x          if ($this->lifecycle->pingDue($now)) {
+   256     2x              $this->spaces['Application']->ping();
    257                 }
    258
+   259   475x          $this->spaces['Application']->discardPrevious($now);
    260             }
    261
+   262   245x      public function keepAlive(bool $on): void
    263             {
+   264   245x          $this->lifecycle->keepAlive($on);
    265             }
    266
+   267    95x      public function close(int $applicationCode, string $reason): void
    268             {
+   269    95x          if ($this->lifecycle->failure() instanceof Failure) {
+   270     2x              return;
    271                 }
    272
+   273    95x          $established = $this->peer instanceof TransportParameters;
+   274    95x          $this->lifecycle->close(
+   275    95x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   276    95x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   277    95x              $established
+   278    76x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   279    95x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   280    95x          );
    281             }
    282
+   283   453x      public function established(): bool
    284             {
+   285   453x          return $this->connected()->peer instanceof TransportParameters;
    286             }
    287
+   288     5x      public function alpn(): string
    289             {
+   290     5x          return $this->connected()->alpn;
    291             }
    292
+   293     9x      public function peer(): ?TransportParameters
    294             {
+   295     9x          return $this->connected()->peer;
    296             }
    297
+   298   474x      public function failure(): ?Failure
    299             {
+   300   474x          return $this->lifecycle->failure();
    301             }
    302
+   303    17x      public function unreachable(): void
    304             {
+   305    17x          $this->unreachable = true;
    306             }
    307
+   308    32x      public function answered(): bool
    309             {
+   310    32x          return $this->answered;
    311             }
    312
+   313    14x      public function losses(): int
    314             {
+   315    14x          return $this->losses;
    316             }
    317
+   318     1x      public function tracked(): int
    319             {
+   320     1x          return $this->recovery->tracked();
    321             }
    322
+   323   347x      public function openBidirectional(): ?int
    324             {
+   325   347x          return $this->established() ? $this->transfer->openBidirectional() : null;
    326             }
    327
+   328   250x      public function availableBidirectional(): int
    329             {
+   330   250x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    331             }
    332
+   333   252x      public function openUnidirectional(): ?int
    334             {
+   335   252x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    336             }
    337
+   338   349x      public function write(int $id, string $bytes, bool $fin): int
    339             {
+   340   349x          return $this->connected()->transfer->write($id, $bytes, $fin);
    341             }
    342
+   343    19x      public function writable(int $id): int
    344             {
+   345    19x          return $this->connected()->transfer->writable($id);
    346             }
    347
+   348   342x      public function read(int $id): string
    349             {
+   350   342x          $bytes = $this->buffered()->transfer->read($id);
    351
+   352   335x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   353   325x              $this->connected();
    354                 }
    355
+   356   327x          return $bytes;
    357             }
    358
+   359   320x      public function finished(int $id): bool
    360             {
+   361   320x          return $this->buffered()->transfer->finished($id);
    362             }
    363
    364             /**
    365              * @return list<int>
    366              */
+   367   263x      public function incoming(): array
    368             {
+   369   263x          return $this->buffered()->transfer->incoming();
    370             }
    371
+   372   275x      public function resetReceived(int $id): ?int
    373             {
+   374   275x          return $this->buffered()->transfer->resetReceived($id);
    375             }
    376
+   377   252x      public function stopReceived(int $id): ?int
    378             {
+   379   252x          return $this->connected()->transfer->stopReceived($id);
    380             }
    381
+   382    49x      public function reset(int $id, int $code): void
    383             {
+   384    49x          $this->connected()->transfer->reset($id, $code);
    385             }
    386
+   387    50x      public function stop(int $id, int $code): void
    388             {
+   389    50x          $this->connected()->transfer->stop($id, $code);
    390             }
    391
+   392   472x      private function connected(): self
    393             {
+   394   472x          $failure = $this->lifecycle->failure();
    395
+   396   472x          if ($failure instanceof Failure) {
+   397    30x              throw $failure;
    398                 }
    399
+   400   463x          return $this;
    401             }
    402
+   403   345x      private function buffered(): self
    404             {
+   405   345x          return $this->draining ? $this : $this->connected();
    406             }
    407
+   408   541x      private function elicited(): int
    409             {
+   410   541x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    411             }
    412
+   413   510x      private function space(PacketType $type): PacketSpace
    414             {
    415                 return match ($type) {
+   416   510x              PacketType::Initial => $this->spaces['Initial'],
+   417   508x              PacketType::Handshake => $this->spaces['Handshake'],
+   418   510x              default => $this->spaces['Application'],
    419                 };
    420             }
    421
+   422    10x      private function versionNegotiation(string $packet): void
    423             {
+   424    10x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   425    10x          $this->answered = $this->answered || $versions !== null;
    426
+   427    10x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   428     7x              $this->lifecycle->fail(Failures::versionNegotiation());
    429                 }
    430             }
    431
+   432    10x      private function retry(string $packet): void
    433             {
+   434    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    435
+   436    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   437     5x              return;
    438                 }
    439
+   440     6x          $this->answered = true;
+   441     6x          $this->retryScid = $retry['scid'];
+   442     6x          $this->token = $retry['token'];
+   443     6x          $this->cids->replaceInitial($retry['scid']);
+   444     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   445     6x          $this->spaces['Initial']->install($server, $client);
+   446     6x          $this->recovery->discard(Space::Initial);
+   447     6x          $this->spaces['Initial']->resendCrypto();
    448             }
    449
+   450    20x      private function contacted(): bool
    451             {
+   452    20x          return $this->serverScid !== null || $this->retryScid !== null;
    453             }
    454
+   455   501x      private function packet(PacketType $type, string $bytes, int $now): bool
    456             {
+   457   501x          $space = $this->space($type);
+   458   501x          $repeated = $type === PacketType::Initial && $this->remember($bytes);
    459
+   460   501x          if (!$space->readable()) {
+   461    25x              if (!$space->discarded()) {
+   462     7x                  $space->buffer($bytes);
+   463    20x              } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
+   464     8x                  $this->initialHastenedAt = $now;
    465                     }
    466
+   467    25x              return false;
    468                 }
    469
+   470   501x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    471
+   472   501x          if (!$packet instanceof Packet) {
+   473     8x              return false;
    474                 }
    475
+   476   501x          $this->answered = true;
+   477   501x          $this->lifecycle->received($now);
+   478   501x          $this->unreachable = false;
+   479   501x          $this->silentProbes = 0;
    480
+   481   501x          if ($type === PacketType::Initial) {
+   482   501x              if ($packet->token !== '') {
+   483     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    484                     }
    485
+   486   499x              if ($this->serverScid === null) {
+   487   499x                  $this->serverScid = $packet->scid;
+   488   499x                  $this->cids->replaceInitial($packet->scid);
    489                     }
    490                 }
    491
+   492   499x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   493     1x              return true;
    494                 }
    495
+   496   499x          $frames = FrameCodec::parse($packet->payload, $type);
+   497   499x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    498
+   499   499x          if (!$space->accept($packet, $eliciting, $now)) {
+   500     7x              return true;
    501                 }
    502
+   503   499x          foreach ($frames as $frame) {
+   504   499x              if ($frame instanceof Ack) {
+   505   498x                  $this->ack($space, $frame, $now);
+   506   498x              } elseif ($frame instanceof Crypto) {
+   507   498x                  $this->crypto($space, $frame);
+   508   432x              } elseif ($frame instanceof HandshakeDone) {
+   509   417x                  $this->confirmed = true;
+   510   417x                  $this->discard($this->spaces['Handshake']);
+   511   377x              } elseif ($frame instanceof RetireConnectionId) {
+   512     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   513   375x              } elseif ($frame instanceof ConnectionClose) {
+   514    40x                  $this->draining = true;
+   515    40x                  $this->lifecycle->fail(Failures::peerClosed($frame->application, $frame->code, $frame->reason, $this->applicationError));
    516
+   517    40x                  return true;
    518                     } else {
+   519   365x                  $this->transfer->frame($frame);
    520                     }
    521                 }
    522
+   523   499x          return true;
    524             }
    525
+   526   498x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    527             {
+   528   498x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   529   498x          $space->peerAcked($ack->largest);
    530
+   531   498x          foreach ($acked as $packet) {
+   532   498x              foreach ($packet->frames as $frame) {
+   533   498x                  if ($frame instanceof Crypto) {
+   534   498x                      $space->cryptoAcked($frame);
+   535   417x                  } elseif ($frame instanceof Ack) {
+   536   417x                      $space->acks->acknowledged($frame->largest);
    537                         } else {
+   538   337x                      $this->transfer->acked($frame);
    539                         }
    540                     }
    541                 }
    542
+   543   498x          $this->lost($lost);
    544             }
    545
    546             /**
    547              * @param list<SentPacket> $packets
    548              */
+   549   506x      private function lost(array $packets): void
    550             {
+   551   506x          $this->losses += \count($packets);
    552
+   553   506x          foreach ($packets as $packet) {
+   554    34x              $this->resend($packet);
    555                 }
    556             }
    557
+   558    69x      private function probe(Space $expired, int $probes): void
    559             {
+   560    69x          foreach ($this->spaces as $space) {
+   561    69x              if ($space->space === $expired) {
+   562    69x                  $space->probe($probes);
+   563    69x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   564     9x                  $space->probe(1);
    565                     }
    566                 }
    567             }
    568
+   569    70x      private function resend(SentPacket $packet): void
    570             {
+   571    70x          foreach ($packet->frames as $frame) {
+   572    66x              if ($frame instanceof Crypto) {
+   573    35x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    574                     } else {
+   575    45x                  $this->transfer->lost($frame);
    576                     }
    577                 }
    578             }
    579
+   580   498x      private function crypto(PacketSpace $space, Crypto $frame): void
    581             {
+   582   498x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   583     3x              $this->hasten();
    584                 }
    585
+   586   498x          $bytes = $space->receiveCrypto($frame);
    587
+   588   498x          if ($bytes === '') {
+   589     6x              return;
    590                 }
    591
+   592   498x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   593   498x              if ($event instanceof SecretsReady) {
+   594   498x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   595   479x              } elseif ($event instanceof Send) {
+   596   479x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    597                     } else {
+   598   479x                  $this->complete($event);
    599                     }
    600                 }
    601             }
    602
+   603   501x      private function remember(string $initial): bool
    604             {
+   605   501x          $hash = hash('xxh128', $initial);
    606
+   607   501x          if (isset($this->serverInitials[$hash])) {
+   608     5x              return true;
    609                 }
    610
+   611   501x          if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
+   612     1x              array_shift($this->serverInitials);
    613                 }
    614
+   615   501x          $this->serverInitials[$hash] = true;
    616
+   617   501x          return false;
    618             }
    619
+   620     8x      private function hasten(): bool
    621             {
+   622     8x          if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
+   623     4x              return false;
    624                 }
    625
+   626     8x          ++$this->earlyResends;
    627
+   628     8x          return $this->hastened = true;
    629             }
    630
+   631   498x      private static function epoch(Space $space): Epoch
    632             {
    633                 return match ($space) {
+   634   498x              Space::Initial => Epoch::Initial,
+   635   494x              Space::Handshake => Epoch::Handshake,
+   636   498x              Space::Application => Epoch::Application,
    637                 };
    638             }
    639
+   640   479x      private function complete(Completed $completed): void
    641             {
+   642   479x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   643   479x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   644   473x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    645
+   646   473x          if ($peer->statelessResetToken !== null) {
+   647   473x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    648                 }
    649
+   650   473x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   651   473x          $this->alpn = $completed->alpn;
+   652   473x          $this->peer = $peer;
+   653   473x          $this->transfer->establish($peer);
    654             }
    655
+   656   472x      private function discard(PacketSpace $space): void
    657             {
+   658   472x          $this->recovery->discard($space->space);
+   659   472x          $space->discard();
    660             }
    661
+   662    32x      private function fail(Failure $failure, ProtocolError $error): void
    663             {
+   664    32x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    665             }
    666
+   667    52x      private function closeSpace(): PacketSpace
    668             {
+   669    52x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    670             }
    671         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
