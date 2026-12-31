[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 254 of 254.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Quic/Php/Core.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#99 fix\(http-client\): help a QUIC server recover a handshake whose packets are lost](https://github.com/psr-components/psr-components/pull/99) |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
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
+    96   644x      public function __construct(
     97                 private readonly ClientHandshake $tls,
     98                 TransportParameters $local,
     99                 private readonly string $originalDcid,
    100                 private readonly string $scid,
    101                 private readonly ?int $keyUpdateAfter = null,
    102                 private readonly ?Closure $applicationError = null,
    103                 private readonly bool $keyUpdateOnce = false,
    104                 private readonly ?int $integrityLimit = null,
    105             ) {
+   106   644x          $cc = new NewReno();
+   107   644x          $this->rtt = new Rtt();
+   108   644x          $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+   109   644x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+   110   644x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+   111   644x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+   112   644x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+   113   644x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+   114   644x          [$client, $server] = InitialSecrets::for($originalDcid);
+   115   644x          $this->spaces['Initial']->install($server, $client);
+   116   644x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    117             }
    118
+   119   602x      public function receive(string $datagram, int $now): void
    120             {
+   121   602x          if ($this->lifecycle->ended($now)) {
+   122    21x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   123    20x                  $this->lifecycle->answer($now);
    124                     }
    125
+   126    21x              return;
    127                 }
    128
+   129   602x          $this->spaces['Application']->discardPrevious($now);
    130
    131                 try {
+   132   602x              $first = null;
+   133   602x              $opened = false;
    134
+   135   602x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   136   602x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   137   602x                  $first ??= $dcid;
    138
+   139   602x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   140    28x                      continue;
    141                         }
    142
+   143   599x                  if ($type === PacketType::VersionNegotiation) {
+   144    10x                      $this->versionNegotiation($packet);
+   145   591x                  } elseif ($type === PacketType::Retry) {
+   146    10x                      $this->retry($packet);
    147                         } else {
+   148   589x                      $opened = $this->packet($type, $packet, $now, 0) || $opened;
    149                         }
    150
+   151   594x                  if ($this->lifecycle->failure() instanceof Failure) {
+   152    49x                      return;
    153                         }
    154                     }
    155
+   156   568x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   157   568x                  foreach ($this->space($type)->ready() as [$packet, $arrived]) {
+   158     8x                      $opened = $this->packet($type, $packet, $now, $now - $arrived) || $opened;
    159
+   160     8x                      if ($this->lifecycle->failure() instanceof Failure) {
+   161     1x                          return;
    162                             }
    163                         }
    164                     }
    165
+   166   568x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   167     7x                  $this->draining = true;
+   168     7x                  $this->lifecycle->fail(Failures::statelessReset());
    169
+   170     7x                  return;
    171                     }
    172
+   173   568x              $this->transfer->flow();
+   174    47x          } catch (ProtocolError $error) {
+   175    22x              $this->fail(Failures::local($error->getCode(), $error->getMessage()), $error);
+   176    26x          } catch (HandshakeFailure $failure) {
+   177    24x              $this->fail(Failures::handshake($failure->alert->value, $failure->getMessage(), $failure->getPrevious()), new ProtocolError(0x0100 + $failure->alert->value, '', self::CRYPTO_FRAME_TYPE));
+   178     2x          } catch (Throwable $error) {
+   179     2x              $this->fail(Failures::internal($error), new ProtocolError(TransportError::InternalError, ''));
    180                 }
    181             }
    182
+   183   644x      public function transmit(int $now): ?string
    184             {
+   185   644x          if ($this->lifecycle->ended($now)) {
+   186   238x              $close = $this->lifecycle->closing($now);
    187
+   188   238x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    189                 }
    190
+   191   643x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   192     4x              $this->spaces['Application']->update();
+   193     4x              $this->keyUpdated = true;
    194                 }
    195
+   196   643x          foreach ($this->spaces as $space) {
+   197   643x              if ($space->probes > 0) {
+   198    90x                  $space->resendCrypto();
+   199    90x                  $oldest = $this->recovery->oldest($space->space);
    200
+   201    90x                  if ($oldest instanceof SentPacket) {
+   202    84x                      $this->resend($oldest);
    203                         }
    204                     }
    205                 }
    206
+   207   643x          $elicited = $this->elicited();
+   208   643x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   209   643x          $this->hastened = false;
    210
+   211   643x          if ($this->elicited() > $elicited) {
+   212   643x              $this->lifecycle->sent($now);
    213                 }
    214
+   215   643x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   216   546x              $this->discard($this->spaces['Initial']);
    217                 }
    218
+   219   643x          return $datagram;
    220             }
    221
+   222   614x      public function timer(): ?int
    223             {
+   224   614x          if ($this->lifecycle->failure() instanceof Failure) {
+   225   107x              return $this->lifecycle->timer();
    226                 }
    227
+   228   612x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    229
+   230   612x          foreach ($this->spaces as $space) {
+   231   612x              if ($space->write() instanceof Keys) {
+   232   612x                  $times[] = $this->assembler->due($space);
    233                     }
    234                 }
    235
+   236   612x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    237
+   238   612x          return $times === [] ? null : min($times);
    239             }
    240
+   241   558x      public function expire(int $now): void
    242             {
+   243   558x          if ($this->lifecycle->ended($now)) {
+   244    26x              return;
    245                 }
    246
+   247   554x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   248   554x          $this->lost($lost);
    249
+   250   554x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   251     9x              $this->draining = true;
+   252     9x              $this->lifecycle->fail(Failures::unreachable($this->established()));
    253
+   254     9x              return;
    255                 }
    256
+   257   554x          if ($space instanceof Space) {
+   258    88x              $this->probe($space, $probes);
    259                 }
    260
+   261   554x          if ($this->lifecycle->pingDue($now)) {
+   262     3x              $this->spaces['Application']->ping();
    263                 }
    264
+   265   554x          $this->spaces['Application']->discardPrevious($now);
    266             }
    267
+   268   290x      public function keepAlive(bool $on): void
    269             {
+   270   290x          $this->lifecycle->keepAlive($on);
    271             }
    272
+   273   113x      public function close(int $applicationCode, string $reason): void
    274             {
+   275   113x          if ($this->lifecycle->failure() instanceof Failure) {
+   276     2x              return;
    277                 }
    278
+   279   113x          $established = $this->peer instanceof TransportParameters;
+   280   113x          $this->lifecycle->close(
+   281   113x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   282   113x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   283   113x              $established
+   284    85x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   285   113x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   286   113x          );
    287             }
    288
+   289   526x      public function established(): bool
    290             {
+   291   526x          return $this->connected()->peer instanceof TransportParameters;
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
+   304   572x      public function failure(): ?Failure
    305             {
+   306   572x          return $this->lifecycle->failure();
    307             }
    308
+   309    22x      public function unreachable(): void
    310             {
+   311    22x          $this->unreachable = true;
    312             }
    313
+   314    75x      public function answered(): bool
    315             {
+   316    75x          return $this->answered;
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
+   329   403x      public function openBidirectional(): ?int
    330             {
+   331   403x          return $this->established() ? $this->transfer->openBidirectional() : null;
    332             }
    333
+   334   293x      public function availableBidirectional(): int
    335             {
+   336   293x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    337             }
    338
+   339   295x      public function openUnidirectional(): ?int
    340             {
+   341   295x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    342             }
    343
+   344   404x      public function write(int $id, string $bytes, bool $fin): int
    345             {
+   346   404x          return $this->connected()->transfer->write($id, $bytes, $fin);
    347             }
    348
+   349    23x      public function writable(int $id): int
    350             {
+   351    23x          return $this->connected()->transfer->writable($id);
    352             }
    353
+   354   393x      public function read(int $id): string
    355             {
+   356   393x          $bytes = $this->buffered()->transfer->read($id);
    357
+   358   385x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   359   373x              $this->connected();
    360                 }
    361
+   362   376x          return $bytes;
    363             }
    364
+   365   368x      public function finished(int $id): bool
    366             {
+   367   368x          return $this->buffered()->transfer->finished($id);
    368             }
    369
    370             /**
    371              * @return list<int>
    372              */
+   373   309x      public function incoming(): array
    374             {
+   375   309x          return $this->buffered()->transfer->incoming();
    376             }
    377
+   378   321x      public function resetReceived(int $id): ?int
    379             {
+   380   321x          return $this->buffered()->transfer->resetReceived($id);
    381             }
    382
+   383    25x      public function resetFinalSize(int $id): ?int
    384             {
+   385    25x          return $this->buffered()->transfer->resetFinalSize($id);
    386             }
    387
+   388   295x      public function stopReceived(int $id): ?int
    389             {
+   390   295x          return $this->connected()->transfer->stopReceived($id);
    391             }
    392
+   393    58x      public function reset(int $id, int $code): void
    394             {
+   395    58x          $this->connected()->transfer->reset($id, $code);
    396             }
    397
+   398    59x      public function stop(int $id, int $code): void
    399             {
+   400    59x          $this->connected()->transfer->stop($id, $code);
    401             }
    402
+   403   545x      private function connected(): self
    404             {
+   405   545x          $failure = $this->lifecycle->failure();
    406
+   407   545x          if ($failure instanceof Failure) {
+   408    38x              throw $failure;
    409                 }
    410
+   411   536x          return $this;
    412             }
    413
+   414   398x      private function buffered(): self
    415             {
+   416   398x          return $this->draining ? $this : $this->connected();
    417             }
    418
+   419   643x      private function elicited(): int
    420             {
+   421   643x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    422             }
    423
+   424   598x      private function space(PacketType $type): PacketSpace
    425             {
    426                 return match ($type) {
+   427   598x              PacketType::Initial => $this->spaces['Initial'],
+   428   593x              PacketType::Handshake => $this->spaces['Handshake'],
+   429   598x              default => $this->spaces['Application'],
    430                 };
    431             }
    432
+   433    10x      private function versionNegotiation(string $packet): void
    434             {
+   435    10x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   436    10x          $this->answered = $this->answered || $versions !== null;
    437
+   438    10x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   439     7x              $this->lifecycle->fail(Failures::versionNegotiation());
    440                 }
    441             }
    442
+   443    10x      private function retry(string $packet): void
    444             {
+   445    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    446
+   447    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   448     5x              return;
    449                 }
    450
+   451     6x          $this->answered = true;
+   452     6x          $this->retryScid = $retry['scid'];
+   453     6x          $this->token = $retry['token'];
+   454     6x          $this->cids->replaceInitial($retry['scid']);
+   455     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   456     6x          $this->spaces['Initial']->install($server, $client);
+   457     6x          $this->recovery->discard(Space::Initial);
+   458     6x          $this->spaces['Initial']->resendCrypto();
    459             }
    460
+   461    20x      private function contacted(): bool
    462             {
+   463    20x          return $this->serverScid !== null || $this->retryScid !== null;
    464             }
    465
+   466   589x      private function packet(PacketType $type, string $bytes, int $now, int $held): bool
    467             {
+   468   589x          $space = $this->space($type);
+   469   589x          $repeated = $type === PacketType::Initial && $this->remember($bytes);
    470
+   471   589x          if (!$space->readable()) {
+   472    27x              if (!$space->discarded()) {
+   473     8x                  $space->buffer($bytes, $now);
+   474    21x              } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
+   475    11x                  $this->initialHastenedAt = $now;
    476                     }
    477
+   478    27x              return false;
    479                 }
    480
+   481   589x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    482
+   483   589x          if (!$packet instanceof Packet) {
+   484    13x              $limit = $this->integrityLimit ?? $space->integrityLimit();
    485
+   486    13x              if (++$this->unauthenticated > $limit) {
+   487     2x                  throw new ProtocolError(TransportError::AeadLimitReached, sprintf('More than %d packets failed authentication on this connection, the integrity limit of its cipher (RFC 9001 section 6.6).', $limit));
    488                     }
    489
+   490    13x              return false;
    491                 }
    492
+   493   589x          if ($type === PacketType::Initial) {
+   494   589x              if ($packet->token !== '') {
+   495     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    496                     }
    497
+   498   587x              if ($this->serverScid === null) {
+   499   587x                  $this->serverScid = $packet->scid;
+   500   587x                  $this->cids->replaceInitial($packet->scid);
    501                     }
    502                 }
    503
+   504   587x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   505     3x              return true;
    506                 }
    507
+   508   587x          $frames = FrameCodec::parse($packet->payload, $type);
+   509   587x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    510
+   511   587x          if (!$space->accept($packet, $eliciting, $now, $held)) {
+   512    12x              return true;
    513                 }
    514
+   515   587x          $this->answered = true;
+   516   587x          $this->lifecycle->received($now);
+   517   587x          $this->unreachable = false;
+   518   587x          $this->silentProbes = 0;
    519
+   520   587x          foreach ($frames as $frame) {
+   521   587x              if ($frame instanceof Ack) {
+   522   586x                  $this->ack($space, $frame, $now);
+   523   586x              } elseif ($frame instanceof Crypto) {
+   524   583x                  $this->crypto($space, $frame);
+   525   497x              } elseif ($frame instanceof HandshakeDone) {
+   526   477x                  $this->confirmed = true;
+   527   477x                  $this->discard($this->spaces['Handshake']);
+   528   437x              } elseif ($frame instanceof RetireConnectionId) {
+   529     5x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   530   435x              } elseif ($frame instanceof ConnectionClose) {
+   531    44x                  $this->draining = true;
+   532    44x                  $this->lifecycle->fail(Failures::peerClosed($frame->application, $frame->code, $frame->reason, $this->applicationError));
    533
+   534    43x                  return true;
    535                     } else {
+   536   424x                  $this->transfer->frame($frame);
    537                     }
    538                 }
    539
+   540   584x          return true;
    541             }
    542
+   543   586x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    544             {
+   545   586x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   546   586x          $space->peerAcked($ack->largest);
    547
+   548   586x          foreach ($acked as $packet) {
+   549   586x              foreach ($packet->frames as $frame) {
+   550   586x                  if ($frame instanceof Crypto) {
+   551   586x                      $space->cryptoAcked($frame);
+   552   481x                  } elseif ($frame instanceof Ack) {
+   553   481x                      $space->acks->acknowledged($frame->largest);
    554                         } else {
+   555   385x                      $this->transfer->acked($frame);
    556                         }
    557                     }
    558                 }
    559
+   560   586x          $this->lost($lost);
    561             }
    562
    563             /**
    564              * @param list<SentPacket> $packets
    565              */
+   566   595x      private function lost(array $packets): void
    567             {
+   568   595x          $this->losses += \count($packets);
    569
+   570   595x          foreach ($packets as $packet) {
+   571    39x              $this->resend($packet);
    572                 }
    573             }
    574
+   575    88x      private function probe(Space $expired, int $probes): void
    576             {
+   577    88x          foreach ($this->spaces as $space) {
+   578    88x              if ($space->space === $expired) {
+   579    88x                  $space->probe($probes);
+   580    88x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   581    10x                  $space->probe(1);
    582                     }
    583                 }
    584             }
    585
+   586    86x      private function resend(SentPacket $packet): void
    587             {
+   588    86x          foreach ($packet->frames as $frame) {
+   589    79x              if ($frame instanceof Crypto) {
+   590    42x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    591                     } else {
+   592    57x                  $this->transfer->lost($frame);
    593                     }
    594                 }
    595             }
    596
+   597   583x      private function crypto(PacketSpace $space, Crypto $frame): void
    598             {
+   599   583x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   600     3x              $this->hasten();
    601                 }
    602
+   603   583x          $bytes = $space->receiveCrypto($frame);
    604
+   605   583x          if ($bytes === '') {
+   606     9x              return;
    607                 }
    608
+   609   583x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   610   577x              if ($event instanceof SecretsReady) {
+   611   577x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   612   550x              } elseif ($event instanceof Send) {
+   613   550x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    614                     } else {
+   615   550x                  $this->complete($event);
    616                     }
    617                 }
    618             }
    619
+   620   589x      private function remember(string $initial): bool
    621             {
+   622   589x          $hash = hash('xxh128', $initial);
    623
+   624   589x          if (isset($this->serverInitials[$hash])) {
+   625     6x              return true;
    626                 }
    627
+   628   589x          if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
+   629     4x              array_shift($this->serverInitials);
    630                 }
    631
+   632   589x          $this->serverInitials[$hash] = true;
    633
+   634   589x          return false;
    635             }
    636
+   637    11x      private function hasten(): bool
    638             {
+   639    11x          if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
+   640     4x              return false;
    641                 }
    642
+   643    11x          ++$this->earlyResends;
    644
+   645    11x          return $this->hastened = true;
    646             }
    647
+   648   583x      private static function epoch(Space $space): Epoch
    649             {
    650                 return match ($space) {
+   651   583x              Space::Initial => Epoch::Initial,
+   652   568x              Space::Handshake => Epoch::Handshake,
+   653   583x              Space::Application => Epoch::Application,
    654                 };
    655             }
    656
+   657   550x      private function complete(Completed $completed): void
    658             {
+   659   550x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   660   550x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   661   544x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
+   662   544x          $this->recovery->handshakeComplete();
    663
+   664   544x          if ($peer->statelessResetToken !== null) {
+   665   544x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    666                 }
    667
+   668   544x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   669   544x          $this->alpn = $completed->alpn;
+   670   544x          $this->peer = $peer;
+   671   544x          $this->transfer->establish($peer);
    672             }
    673
+   674   546x      private function discard(PacketSpace $space): void
    675             {
+   676   546x          $this->recovery->discard($space->space);
+   677   546x          $space->discard();
    678             }
    679
+   680    47x      private function fail(Failure $failure, ProtocolError $error): void
    681             {
+   682    47x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    683             }
    684
+   685    76x      private function closeSpace(): PacketSpace
    686             {
+   687    76x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    688             }
    689         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
