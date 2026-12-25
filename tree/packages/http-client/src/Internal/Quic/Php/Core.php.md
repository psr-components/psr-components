[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 249 of 249.

[View on GitHub](https://github.com/psr-components/psr-components/blob/18f113a262f346c5826550808bfa2ea3af904fd9/packages/http-client/src/Internal/Quic/Php/Core.php) at `18f113a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#80 fix\(http-client\): fail the handshake, not the caller, on a cookie it cannot echo](https://github.com/psr-components/psr-components/pull/80) |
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
     22         use Throwable;
     23
     24         /**
     25          * @internal
     26          */
     27         final class Core
     28         {
     29             private const int DEFAULT_MAX_ACK_DELAY_NS = 25_000_000;
     30
     31             private const int UNREACHABLE_PROBES = 2;
     32
     33             private const int EARLY_CRYPTO_RESENDS = 4;
     34
     35             private const int REMEMBERED_INITIALS = 16;
     36
     37             private const int MAX_REASON_LENGTH = 256;
     38
     39             private const int CRYPTO_FRAME_TYPE = 0x06;
     40
     41             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     42
     43             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     44
     45             private readonly Rtt $rtt;
     46
     47             private readonly Recovery $recovery;
     48
     49             private readonly Assembler $assembler;
     50
     51             private readonly ConnectionIds $cids;
     52
     53             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     54             private readonly array $spaces;
     55
     56             private string $token = '';
     57
     58             private ?string $serverScid = null;
     59
     60             private ?string $retryScid = null;
     61
     62             private bool $confirmed = false;
     63
     64             private string $alpn = '';
     65
     66             private ?TransportParameters $peer = null;
     67
     68             private readonly Transfer $transfer;
     69
     70             private readonly Lifecycle $lifecycle;
     71
     72             private int $losses = 0;
     73
     74             private bool $draining = false;
     75
     76             private bool $answered = false;
     77
     78             private bool $unreachable = false;
     79
     80             private int $silentProbes = 0;
     81
     82             private int $earlyResends = 0;
     83
     84             private bool $hastened = false;
     85
     86             private ?int $initialHastenedAt = null;
     87
     88             /** @var array<string, true> */
     89             private array $serverInitials = [];
     90
     91             private bool $keyUpdated = false;
     92
     93             /** @param (Closure(int): string)|null $applicationError */
+    94   546x      public function __construct(
     95                 private readonly ClientHandshake $tls,
     96                 TransportParameters $local,
     97                 private readonly string $originalDcid,
     98                 private readonly string $scid,
     99                 private readonly ?int $keyUpdateAfter = null,
    100                 private readonly ?Closure $applicationError = null,
    101                 private readonly bool $keyUpdateOnce = false,
    102             ) {
+   103   546x          $cc = new NewReno();
+   104   546x          $this->rtt = new Rtt();
+   105   546x          $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+   106   546x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+   107   546x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+   108   546x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+   109   546x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+   110   546x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+   111   546x          [$client, $server] = InitialSecrets::for($originalDcid);
+   112   546x          $this->spaces['Initial']->install($server, $client);
+   113   546x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    114             }
    115
+   116   518x      public function receive(string $datagram, int $now): void
    117             {
+   118   518x          if ($this->lifecycle->ended($now)) {
+   119    18x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   120    16x                  $this->lifecycle->answer($now);
    121                     }
    122
+   123    18x              return;
    124                 }
    125
+   126   518x          $this->spaces['Application']->discardPrevious($now);
    127
    128                 try {
+   129   518x              $first = null;
+   130   518x              $opened = false;
    131
+   132   518x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   133   518x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   134   518x                  $first ??= $dcid;
    135
+   136   518x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   137    24x                      continue;
    138                         }
    139
+   140   515x                  if ($type === PacketType::VersionNegotiation) {
+   141    10x                      $this->versionNegotiation($packet);
+   142   507x                  } elseif ($type === PacketType::Retry) {
+   143    10x                      $this->retry($packet);
    144                         } else {
+   145   505x                      $opened = $this->packet($type, $packet, $now) || $opened;
    146                         }
    147
+   148   513x                  if ($this->lifecycle->failure() instanceof Failure) {
+   149    46x                      return;
    150                         }
    151                     }
    152
+   153   490x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   154   490x                  foreach ($this->space($type)->ready() as $packet) {
+   155     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    156
+   157     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   158     1x                          return;
    159                             }
    160                         }
    161                     }
    162
+   163   490x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   164     6x                  $this->draining = true;
+   165     6x                  $this->lifecycle->fail(Failures::statelessReset());
    166
+   167     6x                  return;
    168                     }
    169
+   170   490x              $this->transfer->flow();
+   171    36x          } catch (ProtocolError $error) {
+   172    17x              $this->fail(Failures::local($error->getCode(), $error->getMessage()), $error);
+   173    19x          } catch (HandshakeFailure $failure) {
+   174    18x              $this->fail(Failures::handshake($failure->alert->value, $failure->getMessage()), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
+   175     1x          } catch (Throwable $error) {
+   176     1x              $this->fail(Failures::internal($error), new ProtocolError(TransportError::InternalError, ''));
    177                 }
    178             }
    179
+   180   546x      public function transmit(int $now): ?string
    181             {
+   182   546x          if ($this->lifecycle->ended($now)) {
+   183   200x              $close = $this->lifecycle->closing($now);
    184
+   185   200x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    186                 }
    187
+   188   545x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   189     4x              $this->spaces['Application']->update();
+   190     4x              $this->keyUpdated = true;
    191                 }
    192
+   193   545x          foreach ($this->spaces as $space) {
+   194   545x              if ($space->probes > 0) {
+   195    72x                  $space->resendCrypto();
+   196    72x                  $oldest = $this->recovery->oldest($space->space);
    197
+   198    72x                  if ($oldest instanceof SentPacket) {
+   199    69x                      $this->resend($oldest);
    200                         }
    201                     }
    202                 }
    203
+   204   545x          $elicited = $this->elicited();
+   205   545x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   206   545x          $this->hastened = false;
    207
+   208   545x          if ($this->elicited() > $elicited) {
+   209   545x              $this->lifecycle->sent($now);
    210                 }
    211
+   212   545x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   213   473x              $this->discard($this->spaces['Initial']);
    214                 }
    215
+   216   545x          return $datagram;
    217             }
    218
+   219   523x      public function timer(): ?int
    220             {
+   221   523x          if ($this->lifecycle->failure() instanceof Failure) {
+   222    97x              return $this->lifecycle->timer();
    223                 }
    224
+   225   521x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    226
+   227   521x          foreach ($this->spaces as $space) {
+   228   521x              if ($space->write() instanceof Keys) {
+   229   521x                  $times[] = $this->assembler->due($space);
    230                     }
    231                 }
    232
+   233   521x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    234
+   235   521x          return $times === [] ? null : min($times);
    236             }
    237
+   238   479x      public function expire(int $now): void
    239             {
+   240   479x          if ($this->lifecycle->ended($now)) {
+   241    17x              return;
    242                 }
    243
+   244   478x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   245   478x          $this->lost($lost);
    246
+   247   478x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   248     5x              $this->draining = true;
+   249     5x              $this->lifecycle->fail(Failures::unreachable());
    250
+   251     5x              return;
    252                 }
    253
+   254   478x          if ($space instanceof Space) {
+   255    70x              $this->probe($space, $probes);
    256                 }
    257
+   258   478x          if ($this->lifecycle->pingDue($now)) {
+   259     2x              $this->spaces['Application']->ping();
    260                 }
    261
+   262   478x          $this->spaces['Application']->discardPrevious($now);
    263             }
    264
+   265   245x      public function keepAlive(bool $on): void
    266             {
+   267   245x          $this->lifecycle->keepAlive($on);
    268             }
    269
+   270    95x      public function close(int $applicationCode, string $reason): void
    271             {
+   272    95x          if ($this->lifecycle->failure() instanceof Failure) {
+   273     2x              return;
    274                 }
    275
+   276    95x          $established = $this->peer instanceof TransportParameters;
+   277    95x          $this->lifecycle->close(
+   278    95x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   279    95x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   280    95x              $established
+   281    76x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   282    95x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   283    95x          );
    284             }
    285
+   286   456x      public function established(): bool
    287             {
+   288   456x          return $this->connected()->peer instanceof TransportParameters;
    289             }
    290
+   291     5x      public function alpn(): string
    292             {
+   293     5x          return $this->connected()->alpn;
    294             }
    295
+   296     9x      public function peer(): ?TransportParameters
    297             {
+   298     9x          return $this->connected()->peer;
    299             }
    300
+   301   478x      public function failure(): ?Failure
    302             {
+   303   478x          return $this->lifecycle->failure();
    304             }
    305
+   306    17x      public function unreachable(): void
    307             {
+   308    17x          $this->unreachable = true;
    309             }
    310
+   311    33x      public function answered(): bool
    312             {
+   313    33x          return $this->answered;
    314             }
    315
+   316    14x      public function losses(): int
    317             {
+   318    14x          return $this->losses;
    319             }
    320
+   321     1x      public function tracked(): int
    322             {
+   323     1x          return $this->recovery->tracked();
    324             }
    325
+   326   347x      public function openBidirectional(): ?int
    327             {
+   328   347x          return $this->established() ? $this->transfer->openBidirectional() : null;
    329             }
    330
+   331   250x      public function availableBidirectional(): int
    332             {
+   333   250x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    334             }
    335
+   336   252x      public function openUnidirectional(): ?int
    337             {
+   338   252x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    339             }
    340
+   341   349x      public function write(int $id, string $bytes, bool $fin): int
    342             {
+   343   349x          return $this->connected()->transfer->write($id, $bytes, $fin);
    344             }
    345
+   346    19x      public function writable(int $id): int
    347             {
+   348    19x          return $this->connected()->transfer->writable($id);
    349             }
    350
+   351   342x      public function read(int $id): string
    352             {
+   353   342x          $bytes = $this->buffered()->transfer->read($id);
    354
+   355   335x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   356   325x              $this->connected();
    357                 }
    358
+   359   327x          return $bytes;
    360             }
    361
+   362   320x      public function finished(int $id): bool
    363             {
+   364   320x          return $this->buffered()->transfer->finished($id);
    365             }
    366
    367             /**
    368              * @return list<int>
    369              */
+   370   263x      public function incoming(): array
    371             {
+   372   263x          return $this->buffered()->transfer->incoming();
    373             }
    374
+   375   275x      public function resetReceived(int $id): ?int
    376             {
+   377   275x          return $this->buffered()->transfer->resetReceived($id);
    378             }
    379
+   380   252x      public function stopReceived(int $id): ?int
    381             {
+   382   252x          return $this->connected()->transfer->stopReceived($id);
    383             }
    384
+   385    49x      public function reset(int $id, int $code): void
    386             {
+   387    49x          $this->connected()->transfer->reset($id, $code);
    388             }
    389
+   390    50x      public function stop(int $id, int $code): void
    391             {
+   392    50x          $this->connected()->transfer->stop($id, $code);
    393             }
    394
+   395   475x      private function connected(): self
    396             {
+   397   475x          $failure = $this->lifecycle->failure();
    398
+   399   475x          if ($failure instanceof Failure) {
+   400    30x              throw $failure;
    401                 }
    402
+   403   466x          return $this;
    404             }
    405
+   406   345x      private function buffered(): self
    407             {
+   408   345x          return $this->draining ? $this : $this->connected();
    409             }
    410
+   411   545x      private function elicited(): int
    412             {
+   413   545x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    414             }
    415
+   416   514x      private function space(PacketType $type): PacketSpace
    417             {
    418                 return match ($type) {
+   419   514x              PacketType::Initial => $this->spaces['Initial'],
+   420   512x              PacketType::Handshake => $this->spaces['Handshake'],
+   421   514x              default => $this->spaces['Application'],
    422                 };
    423             }
    424
+   425    10x      private function versionNegotiation(string $packet): void
    426             {
+   427    10x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   428    10x          $this->answered = $this->answered || $versions !== null;
    429
+   430    10x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   431     7x              $this->lifecycle->fail(Failures::versionNegotiation());
    432                 }
    433             }
    434
+   435    10x      private function retry(string $packet): void
    436             {
+   437    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    438
+   439    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   440     5x              return;
    441                 }
    442
+   443     6x          $this->answered = true;
+   444     6x          $this->retryScid = $retry['scid'];
+   445     6x          $this->token = $retry['token'];
+   446     6x          $this->cids->replaceInitial($retry['scid']);
+   447     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   448     6x          $this->spaces['Initial']->install($server, $client);
+   449     6x          $this->recovery->discard(Space::Initial);
+   450     6x          $this->spaces['Initial']->resendCrypto();
    451             }
    452
+   453    20x      private function contacted(): bool
    454             {
+   455    20x          return $this->serverScid !== null || $this->retryScid !== null;
    456             }
    457
+   458   505x      private function packet(PacketType $type, string $bytes, int $now): bool
    459             {
+   460   505x          $space = $this->space($type);
+   461   505x          $repeated = $type === PacketType::Initial && $this->remember($bytes);
    462
+   463   505x          if (!$space->readable()) {
+   464    23x              if (!$space->discarded()) {
+   465     7x                  $space->buffer($bytes);
+   466    18x              } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
+   467     8x                  $this->initialHastenedAt = $now;
    468                     }
    469
+   470    23x              return false;
    471                 }
    472
+   473   505x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    474
+   475   505x          if (!$packet instanceof Packet) {
+   476     8x              return false;
    477                 }
    478
+   479   505x          $this->answered = true;
+   480   505x          $this->lifecycle->received($now);
+   481   505x          $this->unreachable = false;
+   482   505x          $this->silentProbes = 0;
    483
+   484   505x          if ($type === PacketType::Initial) {
+   485   505x              if ($packet->token !== '') {
+   486     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    487                     }
    488
+   489   503x              if ($this->serverScid === null) {
+   490   503x                  $this->serverScid = $packet->scid;
+   491   503x                  $this->cids->replaceInitial($packet->scid);
    492                     }
    493                 }
    494
+   495   503x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   496     1x              return true;
    497                 }
    498
+   499   503x          $frames = FrameCodec::parse($packet->payload, $type);
+   500   503x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    501
+   502   503x          if (!$space->accept($packet, $eliciting, $now)) {
+   503     7x              return true;
    504                 }
    505
+   506   503x          foreach ($frames as $frame) {
+   507   503x              if ($frame instanceof Ack) {
+   508   502x                  $this->ack($space, $frame, $now);
+   509   502x              } elseif ($frame instanceof Crypto) {
+   510   502x                  $this->crypto($space, $frame);
+   511   433x              } elseif ($frame instanceof HandshakeDone) {
+   512   417x                  $this->confirmed = true;
+   513   417x                  $this->discard($this->spaces['Handshake']);
+   514   378x              } elseif ($frame instanceof RetireConnectionId) {
+   515     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   516   376x              } elseif ($frame instanceof ConnectionClose) {
+   517    41x                  $this->draining = true;
+   518    41x                  $this->lifecycle->fail(Failures::peerClosed($frame->application, $frame->code, $frame->reason, $this->applicationError));
    519
+   520    40x                  return true;
    521                     } else {
+   522   365x                  $this->transfer->frame($frame);
    523                     }
    524                 }
    525
+   526   503x          return true;
    527             }
    528
+   529   502x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    530             {
+   531   502x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   532   502x          $space->peerAcked($ack->largest);
    533
+   534   502x          foreach ($acked as $packet) {
+   535   502x              foreach ($packet->frames as $frame) {
+   536   502x                  if ($frame instanceof Crypto) {
+   537   502x                      $space->cryptoAcked($frame);
+   538   417x                  } elseif ($frame instanceof Ack) {
+   539   417x                      $space->acks->acknowledged($frame->largest);
    540                         } else {
+   541   337x                      $this->transfer->acked($frame);
    542                         }
    543                     }
    544                 }
    545
+   546   502x          $this->lost($lost);
    547             }
    548
    549             /**
    550              * @param list<SentPacket> $packets
    551              */
+   552   510x      private function lost(array $packets): void
    553             {
+   554   510x          $this->losses += \count($packets);
    555
+   556   510x          foreach ($packets as $packet) {
+   557    34x              $this->resend($packet);
    558                 }
    559             }
    560
+   561    70x      private function probe(Space $expired, int $probes): void
    562             {
+   563    70x          foreach ($this->spaces as $space) {
+   564    70x              if ($space->space === $expired) {
+   565    70x                  $space->probe($probes);
+   566    70x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   567     9x                  $space->probe(1);
    568                     }
    569                 }
    570             }
    571
+   572    71x      private function resend(SentPacket $packet): void
    573             {
+   574    71x          foreach ($packet->frames as $frame) {
+   575    67x              if ($frame instanceof Crypto) {
+   576    34x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    577                     } else {
+   578    46x                  $this->transfer->lost($frame);
    579                     }
    580                 }
    581             }
    582
+   583   502x      private function crypto(PacketSpace $space, Crypto $frame): void
    584             {
+   585   502x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   586     3x              $this->hasten();
    587                 }
    588
+   589   502x          $bytes = $space->receiveCrypto($frame);
    590
+   591   502x          if ($bytes === '') {
+   592     7x              return;
    593                 }
    594
+   595   502x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   596   499x              if ($event instanceof SecretsReady) {
+   597   499x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   598   480x              } elseif ($event instanceof Send) {
+   599   480x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    600                     } else {
+   601   480x                  $this->complete($event);
    602                     }
    603                 }
    604             }
    605
+   606   505x      private function remember(string $initial): bool
    607             {
+   608   505x          $hash = hash('xxh128', $initial);
    609
+   610   505x          if (isset($this->serverInitials[$hash])) {
+   611     5x              return true;
    612                 }
    613
+   614   505x          if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
+   615     4x              array_shift($this->serverInitials);
    616                 }
    617
+   618   505x          $this->serverInitials[$hash] = true;
    619
+   620   505x          return false;
    621             }
    622
+   623     8x      private function hasten(): bool
    624             {
+   625     8x          if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
+   626     4x              return false;
    627                 }
    628
+   629     8x          ++$this->earlyResends;
    630
+   631     8x          return $this->hastened = true;
    632             }
    633
+   634   502x      private static function epoch(Space $space): Epoch
    635             {
    636                 return match ($space) {
+   637   502x              Space::Initial => Epoch::Initial,
+   638   495x              Space::Handshake => Epoch::Handshake,
+   639   502x              Space::Application => Epoch::Application,
    640                 };
    641             }
    642
+   643   480x      private function complete(Completed $completed): void
    644             {
+   645   480x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   646   480x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   647   474x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    648
+   649   474x          if ($peer->statelessResetToken !== null) {
+   650   474x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    651                 }
    652
+   653   474x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   654   474x          $this->alpn = $completed->alpn;
+   655   474x          $this->peer = $peer;
+   656   474x          $this->transfer->establish($peer);
    657             }
    658
+   659   473x      private function discard(PacketSpace $space): void
    660             {
+   661   473x          $this->recovery->discard($space->space);
+   662   473x          $space->discard();
    663             }
    664
+   665    36x      private function fail(Failure $failure, ProtocolError $error): void
    666             {
+   667    36x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    668             }
    669
+   670    56x      private function closeSpace(): PacketSpace
    671             {
+   672    56x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    673             }
    674         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
