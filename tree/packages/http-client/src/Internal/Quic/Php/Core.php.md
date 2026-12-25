[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 252 of 252.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/Core.php) at `2eb68e9`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#89 fix\(http-client\): close four low-severity findings in the PHP QUIC transport](https://github.com/psr-components/psr-components/pull/89) |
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
     93             private int $unauthenticated = 0;
     94
     95             /** @param (Closure(int): string)|null $applicationError */
+    96   590x      public function __construct(
     97                 private readonly ClientHandshake $tls,
     98                 TransportParameters $local,
     99                 private readonly string $originalDcid,
    100                 private readonly string $scid,
    101                 private readonly ?int $keyUpdateAfter = null,
    102                 private readonly ?Closure $applicationError = null,
    103                 private readonly bool $keyUpdateOnce = false,
    104                 private readonly ?int $integrityLimit = null,
    105             ) {
+   106   590x          $cc = new NewReno();
+   107   590x          $this->rtt = new Rtt();
+   108   590x          $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+   109   590x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+   110   590x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+   111   590x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+   112   590x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+   113   590x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+   114   590x          [$client, $server] = InitialSecrets::for($originalDcid);
+   115   590x          $this->spaces['Initial']->install($server, $client);
+   116   590x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    117             }
    118
+   119   562x      public function receive(string $datagram, int $now): void
    120             {
+   121   562x          if ($this->lifecycle->ended($now)) {
+   122    19x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   123    17x                  $this->lifecycle->answer($now);
    124                     }
    125
+   126    19x              return;
    127                 }
    128
+   129   562x          $this->spaces['Application']->discardPrevious($now);
    130
    131                 try {
+   132   562x              $first = null;
+   133   562x              $opened = false;
    134
+   135   562x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   136   562x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   137   562x                  $first ??= $dcid;
    138
+   139   562x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   140    25x                      continue;
    141                         }
    142
+   143   559x                  if ($type === PacketType::VersionNegotiation) {
+   144    10x                      $this->versionNegotiation($packet);
+   145   551x                  } elseif ($type === PacketType::Retry) {
+   146    10x                      $this->retry($packet);
    147                         } else {
+   148   549x                      $opened = $this->packet($type, $packet, $now) || $opened;
    149                         }
    150
+   151   557x                  if ($this->lifecycle->failure() instanceof Failure) {
+   152    46x                      return;
    153                         }
    154                     }
    155
+   156   532x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   157   532x                  foreach ($this->space($type)->ready() as $packet) {
+   158     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    159
+   160     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   161     1x                          return;
    162                             }
    163                         }
    164                     }
    165
+   166   532x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   167     7x                  $this->draining = true;
+   168     7x                  $this->lifecycle->fail(Failures::statelessReset());
    169
+   170     7x                  return;
    171                     }
    172
+   173   532x              $this->transfer->flow();
+   174    40x          } catch (ProtocolError $error) {
+   175    19x              $this->fail(Failures::local($error->getCode(), $error->getMessage()), $error);
+   176    21x          } catch (HandshakeFailure $failure) {
+   177    20x              $this->fail(Failures::handshake($failure->alert->value, $failure->getMessage()), new ProtocolError(0x0100 + $failure->alert->value, '', self::CRYPTO_FRAME_TYPE));
+   178     1x          } catch (Throwable $error) {
+   179     1x              $this->fail(Failures::internal($error), new ProtocolError(TransportError::InternalError, ''));
    180                 }
    181             }
    182
+   183   590x      public function transmit(int $now): ?string
    184             {
+   185   590x          if ($this->lifecycle->ended($now)) {
+   186   214x              $close = $this->lifecycle->closing($now);
    187
+   188   214x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    189                 }
    190
+   191   589x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   192     4x              $this->spaces['Application']->update();
+   193     4x              $this->keyUpdated = true;
    194                 }
    195
+   196   589x          foreach ($this->spaces as $space) {
+   197   589x              if ($space->probes > 0) {
+   198    79x                  $space->resendCrypto();
+   199    79x                  $oldest = $this->recovery->oldest($space->space);
    200
+   201    79x                  if ($oldest instanceof SentPacket) {
+   202    74x                      $this->resend($oldest);
    203                         }
    204                     }
    205                 }
    206
+   207   589x          $elicited = $this->elicited();
+   208   589x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   209   589x          $this->hastened = false;
    210
+   211   589x          if ($this->elicited() > $elicited) {
+   212   589x              $this->lifecycle->sent($now);
    213                 }
    214
+   215   589x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   216   514x              $this->discard($this->spaces['Initial']);
    217                 }
    218
+   219   589x          return $datagram;
    220             }
    221
+   222   566x      public function timer(): ?int
    223             {
+   224   566x          if ($this->lifecycle->failure() instanceof Failure) {
+   225   103x              return $this->lifecycle->timer();
    226                 }
    227
+   228   564x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    229
+   230   564x          foreach ($this->spaces as $space) {
+   231   564x              if ($space->write() instanceof Keys) {
+   232   564x                  $times[] = $this->assembler->due($space);
    233                     }
    234                 }
    235
+   236   564x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    237
+   238   564x          return $times === [] ? null : min($times);
    239             }
    240
+   241   521x      public function expire(int $now): void
    242             {
+   243   521x          if ($this->lifecycle->ended($now)) {
+   244    19x              return;
    245                 }
    246
+   247   519x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   248   519x          $this->lost($lost);
    249
+   250   519x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   251     8x              $this->draining = true;
+   252     8x              $this->lifecycle->fail(Failures::unreachable($this->established()));
    253
+   254     8x              return;
    255                 }
    256
+   257   519x          if ($space instanceof Space) {
+   258    77x              $this->probe($space, $probes);
    259                 }
    260
+   261   519x          if ($this->lifecycle->pingDue($now)) {
+   262     2x              $this->spaces['Application']->ping();
    263                 }
    264
+   265   519x          $this->spaces['Application']->discardPrevious($now);
    266             }
    267
+   268   272x      public function keepAlive(bool $on): void
    269             {
+   270   272x          $this->lifecycle->keepAlive($on);
    271             }
    272
+   273    99x      public function close(int $applicationCode, string $reason): void
    274             {
+   275    99x          if ($this->lifecycle->failure() instanceof Failure) {
+   276     2x              return;
    277                 }
    278
+   279    99x          $established = $this->peer instanceof TransportParameters;
+   280    99x          $this->lifecycle->close(
+   281    99x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   282    99x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   283    99x              $established
+   284    80x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   285    99x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   286    99x          );
    287             }
    288
+   289   487x      public function established(): bool
    290             {
+   291   487x          return $this->connected()->peer instanceof TransportParameters;
    292             }
    293
+   294     5x      public function alpn(): string
    295             {
+   296     5x          return $this->connected()->alpn;
    297             }
    298
+   299     9x      public function peer(): ?TransportParameters
    300             {
+   301     9x          return $this->connected()->peer;
    302             }
    303
+   304   522x      public function failure(): ?Failure
    305             {
+   306   522x          return $this->lifecycle->failure();
    307             }
    308
+   309    21x      public function unreachable(): void
    310             {
+   311    21x          $this->unreachable = true;
    312             }
    313
+   314    61x      public function answered(): bool
    315             {
+   316    61x          return $this->answered;
    317             }
    318
+   319    14x      public function losses(): int
    320             {
+   321    14x          return $this->losses;
    322             }
    323
+   324     2x      public function tracked(): int
    325             {
+   326     2x          return $this->recovery->tracked();
    327             }
    328
+   329   380x      public function openBidirectional(): ?int
    330             {
+   331   380x          return $this->established() ? $this->transfer->openBidirectional() : null;
    332             }
    333
+   334   274x      public function availableBidirectional(): int
    335             {
+   336   274x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    337             }
    338
+   339   276x      public function openUnidirectional(): ?int
    340             {
+   341   276x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    342             }
    343
+   344   380x      public function write(int $id, string $bytes, bool $fin): int
    345             {
+   346   380x          return $this->connected()->transfer->write($id, $bytes, $fin);
    347             }
    348
+   349    22x      public function writable(int $id): int
    350             {
+   351    22x          return $this->connected()->transfer->writable($id);
    352             }
    353
+   354   372x      public function read(int $id): string
    355             {
+   356   372x          $bytes = $this->buffered()->transfer->read($id);
    357
+   358   364x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   359   352x              $this->connected();
    360                 }
    361
+   362   355x          return $bytes;
    363             }
    364
+   365   350x      public function finished(int $id): bool
    366             {
+   367   350x          return $this->buffered()->transfer->finished($id);
    368             }
    369
    370             /**
    371              * @return list<int>
    372              */
+   373   290x      public function incoming(): array
    374             {
+   375   290x          return $this->buffered()->transfer->incoming();
    376             }
    377
+   378   302x      public function resetReceived(int $id): ?int
    379             {
+   380   302x          return $this->buffered()->transfer->resetReceived($id);
    381             }
    382
+   383   276x      public function stopReceived(int $id): ?int
    384             {
+   385   276x          return $this->connected()->transfer->stopReceived($id);
    386             }
    387
+   388    52x      public function reset(int $id, int $code): void
    389             {
+   390    52x          $this->connected()->transfer->reset($id, $code);
    391             }
    392
+   393    53x      public function stop(int $id, int $code): void
    394             {
+   395    53x          $this->connected()->transfer->stop($id, $code);
    396             }
    397
+   398   506x      private function connected(): self
    399             {
+   400   506x          $failure = $this->lifecycle->failure();
    401
+   402   506x          if ($failure instanceof Failure) {
+   403    33x              throw $failure;
    404                 }
    405
+   406   497x          return $this;
    407             }
    408
+   409   375x      private function buffered(): self
    410             {
+   411   375x          return $this->draining ? $this : $this->connected();
    412             }
    413
+   414   589x      private function elicited(): int
    415             {
+   416   589x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    417             }
    418
+   419   558x      private function space(PacketType $type): PacketSpace
    420             {
    421                 return match ($type) {
+   422   558x              PacketType::Initial => $this->spaces['Initial'],
+   423   556x              PacketType::Handshake => $this->spaces['Handshake'],
+   424   558x              default => $this->spaces['Application'],
    425                 };
    426             }
    427
+   428    10x      private function versionNegotiation(string $packet): void
    429             {
+   430    10x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   431    10x          $this->answered = $this->answered || $versions !== null;
    432
+   433    10x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   434     7x              $this->lifecycle->fail(Failures::versionNegotiation());
    435                 }
    436             }
    437
+   438    10x      private function retry(string $packet): void
    439             {
+   440    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    441
+   442    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   443     5x              return;
    444                 }
    445
+   446     6x          $this->answered = true;
+   447     6x          $this->retryScid = $retry['scid'];
+   448     6x          $this->token = $retry['token'];
+   449     6x          $this->cids->replaceInitial($retry['scid']);
+   450     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   451     6x          $this->spaces['Initial']->install($server, $client);
+   452     6x          $this->recovery->discard(Space::Initial);
+   453     6x          $this->spaces['Initial']->resendCrypto();
    454             }
    455
+   456    20x      private function contacted(): bool
    457             {
+   458    20x          return $this->serverScid !== null || $this->retryScid !== null;
    459             }
    460
+   461   549x      private function packet(PacketType $type, string $bytes, int $now): bool
    462             {
+   463   549x          $space = $this->space($type);
+   464   549x          $repeated = $type === PacketType::Initial && $this->remember($bytes);
    465
+   466   549x          if (!$space->readable()) {
+   467    25x              if (!$space->discarded()) {
+   468     7x                  $space->buffer($bytes);
+   469    20x              } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
+   470     8x                  $this->initialHastenedAt = $now;
    471                     }
    472
+   473    25x              return false;
    474                 }
    475
+   476   549x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    477
+   478   549x          if (!$packet instanceof Packet) {
+   479    10x              $limit = $this->integrityLimit ?? $space->integrityLimit();
    480
+   481    10x              if (++$this->unauthenticated > $limit) {
+   482     2x                  throw new ProtocolError(TransportError::AeadLimitReached, sprintf('More than %d packets failed authentication on this connection, the integrity limit of its cipher (RFC 9001 section 6.6).', $limit));
    483                     }
    484
+   485    10x              return false;
    486                 }
    487
+   488   549x          if ($type === PacketType::Initial) {
+   489   549x              if ($packet->token !== '') {
+   490     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    491                     }
    492
+   493   547x              if ($this->serverScid === null) {
+   494   547x                  $this->serverScid = $packet->scid;
+   495   547x                  $this->cids->replaceInitial($packet->scid);
    496                     }
    497                 }
    498
+   499   547x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   500     3x              return true;
    501                 }
    502
+   503   547x          $frames = FrameCodec::parse($packet->payload, $type);
+   504   547x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    505
+   506   547x          if (!$space->accept($packet, $eliciting, $now)) {
+   507    10x              return true;
    508                 }
    509
+   510   547x          $this->answered = true;
+   511   547x          $this->lifecycle->received($now);
+   512   547x          $this->unreachable = false;
+   513   547x          $this->silentProbes = 0;
    514
+   515   547x          foreach ($frames as $frame) {
+   516   547x              if ($frame instanceof Ack) {
+   517   546x                  $this->ack($space, $frame, $now);
+   518   546x              } elseif ($frame instanceof Crypto) {
+   519   546x                  $this->crypto($space, $frame);
+   520   469x              } elseif ($frame instanceof HandshakeDone) {
+   521   452x                  $this->confirmed = true;
+   522   452x                  $this->discard($this->spaces['Handshake']);
+   523   411x              } elseif ($frame instanceof RetireConnectionId) {
+   524     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   525   409x              } elseif ($frame instanceof ConnectionClose) {
+   526    41x                  $this->draining = true;
+   527    41x                  $this->lifecycle->fail(Failures::peerClosed($frame->application, $frame->code, $frame->reason, $this->applicationError));
    528
+   529    40x                  return true;
    530                     } else {
+   531   398x                  $this->transfer->frame($frame);
    532                     }
    533                 }
    534
+   535   547x          return true;
    536             }
    537
+   538   546x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    539             {
+   540   546x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   541   546x          $space->peerAcked($ack->largest);
    542
+   543   546x          foreach ($acked as $packet) {
+   544   546x              foreach ($packet->frames as $frame) {
+   545   546x                  if ($frame instanceof Crypto) {
+   546   546x                      $space->cryptoAcked($frame);
+   547   453x                  } elseif ($frame instanceof Ack) {
+   548   453x                      $space->acks->acknowledged($frame->largest);
    549                         } else {
+   550   367x                      $this->transfer->acked($frame);
    551                         }
    552                     }
    553                 }
    554
+   555   546x          $this->lost($lost);
    556             }
    557
    558             /**
    559              * @param list<SentPacket> $packets
    560              */
+   561   554x      private function lost(array $packets): void
    562             {
+   563   554x          $this->losses += \count($packets);
    564
+   565   554x          foreach ($packets as $packet) {
+   566    35x              $this->resend($packet);
    567                 }
    568             }
    569
+   570    77x      private function probe(Space $expired, int $probes): void
    571             {
+   572    77x          foreach ($this->spaces as $space) {
+   573    77x              if ($space->space === $expired) {
+   574    77x                  $space->probe($probes);
+   575    77x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   576     9x                  $space->probe(1);
    577                     }
    578                 }
    579             }
    580
+   581    76x      private function resend(SentPacket $packet): void
    582             {
+   583    76x          foreach ($packet->frames as $frame) {
+   584    70x              if ($frame instanceof Crypto) {
+   585    35x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    586                     } else {
+   587    49x                  $this->transfer->lost($frame);
    588                     }
    589                 }
    590             }
    591
+   592   546x      private function crypto(PacketSpace $space, Crypto $frame): void
    593             {
+   594   546x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   595     3x              $this->hasten();
    596                 }
    597
+   598   546x          $bytes = $space->receiveCrypto($frame);
    599
+   600   546x          if ($bytes === '') {
+   601     6x              return;
    602                 }
    603
+   604   546x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   605   543x              if ($event instanceof SecretsReady) {
+   606   543x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   607   519x              } elseif ($event instanceof Send) {
+   608   519x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    609                     } else {
+   610   519x                  $this->complete($event);
    611                     }
    612                 }
    613             }
    614
+   615   549x      private function remember(string $initial): bool
    616             {
+   617   549x          $hash = hash('xxh128', $initial);
    618
+   619   549x          if (isset($this->serverInitials[$hash])) {
+   620     6x              return true;
    621                 }
    622
+   623   549x          if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
+   624     4x              array_shift($this->serverInitials);
    625                 }
    626
+   627   549x          $this->serverInitials[$hash] = true;
    628
+   629   549x          return false;
    630             }
    631
+   632     8x      private function hasten(): bool
    633             {
+   634     8x          if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
+   635     4x              return false;
    636                 }
    637
+   638     8x          ++$this->earlyResends;
    639
+   640     8x          return $this->hastened = true;
    641             }
    642
+   643   546x      private static function epoch(Space $space): Epoch
    644             {
    645                 return match ($space) {
+   646   546x              Space::Initial => Epoch::Initial,
+   647   536x              Space::Handshake => Epoch::Handshake,
+   648   546x              Space::Application => Epoch::Application,
    649                 };
    650             }
    651
+   652   519x      private function complete(Completed $completed): void
    653             {
+   654   519x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   655   519x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   656   513x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    657
+   658   513x          if ($peer->statelessResetToken !== null) {
+   659   513x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    660                 }
    661
+   662   513x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   663   513x          $this->alpn = $completed->alpn;
+   664   513x          $this->peer = $peer;
+   665   513x          $this->transfer->establish($peer);
    666             }
    667
+   668   514x      private function discard(PacketSpace $space): void
    669             {
+   670   514x          $this->recovery->discard($space->space);
+   671   514x          $space->discard();
    672             }
    673
+   674    40x      private function fail(Failure $failure, ProtocolError $error): void
    675             {
+   676    40x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    677             }
    678
+   679    60x      private function closeSpace(): PacketSpace
    680             {
+   681    60x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    682             }
    683         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
