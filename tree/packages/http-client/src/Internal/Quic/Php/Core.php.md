[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 253 of 253.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Quic/Php/Core.php) at `715b950`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    96   599x      public function __construct(
     97                 private readonly ClientHandshake $tls,
     98                 TransportParameters $local,
     99                 private readonly string $originalDcid,
    100                 private readonly string $scid,
    101                 private readonly ?int $keyUpdateAfter = null,
    102                 private readonly ?Closure $applicationError = null,
    103                 private readonly bool $keyUpdateOnce = false,
    104                 private readonly ?int $integrityLimit = null,
    105             ) {
+   106   599x          $cc = new NewReno();
+   107   599x          $this->rtt = new Rtt();
+   108   599x          $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+   109   599x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+   110   599x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+   111   599x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+   112   599x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+   113   599x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+   114   599x          [$client, $server] = InitialSecrets::for($originalDcid);
+   115   599x          $this->spaces['Initial']->install($server, $client);
+   116   599x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    117             }
    118
+   119   572x      public function receive(string $datagram, int $now): void
    120             {
+   121   572x          if ($this->lifecycle->ended($now)) {
+   122    22x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   123    20x                  $this->lifecycle->answer($now);
    124                     }
    125
+   126    22x              return;
    127                 }
    128
+   129   572x          $this->spaces['Application']->discardPrevious($now);
    130
    131                 try {
+   132   572x              $first = null;
+   133   572x              $opened = false;
    134
+   135   572x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   136   572x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   137   572x                  $first ??= $dcid;
    138
+   139   572x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   140    29x                      continue;
    141                         }
    142
+   143   568x                  if ($type === PacketType::VersionNegotiation) {
+   144    10x                      $this->versionNegotiation($packet);
+   145   560x                  } elseif ($type === PacketType::Retry) {
+   146    10x                      $this->retry($packet);
    147                         } else {
+   148   558x                      $opened = $this->packet($type, $packet, $now) || $opened;
    149                         }
    150
+   151   566x                  if ($this->lifecycle->failure() instanceof Failure) {
+   152    49x                      return;
    153                         }
    154                     }
    155
+   156   542x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   157   542x                  foreach ($this->space($type)->ready() as $packet) {
+   158     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    159
+   160     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   161     1x                          return;
    162                             }
    163                         }
    164                     }
    165
+   166   542x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   167     7x                  $this->draining = true;
+   168     7x                  $this->lifecycle->fail(Failures::statelessReset());
    169
+   170     7x                  return;
    171                     }
    172
+   173   542x              $this->transfer->flow();
+   174    43x          } catch (ProtocolError $error) {
+   175    22x              $this->fail(Failures::local($error->getCode(), $error->getMessage()), $error);
+   176    22x          } catch (HandshakeFailure $failure) {
+   177    20x              $this->fail(Failures::handshake($failure->alert->value, $failure->getMessage()), new ProtocolError(0x0100 + $failure->alert->value, '', self::CRYPTO_FRAME_TYPE));
+   178     2x          } catch (Throwable $error) {
+   179     2x              $this->fail(Failures::internal($error), new ProtocolError(TransportError::InternalError, ''));
    180                 }
    181             }
    182
+   183   599x      public function transmit(int $now): ?string
    184             {
+   185   599x          if ($this->lifecycle->ended($now)) {
+   186   218x              $close = $this->lifecycle->closing($now);
    187
+   188   218x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    189                 }
    190
+   191   598x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   192     4x              $this->spaces['Application']->update();
+   193     4x              $this->keyUpdated = true;
    194                 }
    195
+   196   598x          foreach ($this->spaces as $space) {
+   197   598x              if ($space->probes > 0) {
+   198    83x                  $space->resendCrypto();
+   199    83x                  $oldest = $this->recovery->oldest($space->space);
    200
+   201    83x                  if ($oldest instanceof SentPacket) {
+   202    78x                      $this->resend($oldest);
    203                         }
    204                     }
    205                 }
    206
+   207   598x          $elicited = $this->elicited();
+   208   598x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   209   598x          $this->hastened = false;
    210
+   211   598x          if ($this->elicited() > $elicited) {
+   212   598x              $this->lifecycle->sent($now);
    213                 }
    214
+   215   598x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   216   523x              $this->discard($this->spaces['Initial']);
    217                 }
    218
+   219   598x          return $datagram;
    220             }
    221
+   222   576x      public function timer(): ?int
    223             {
+   224   576x          if ($this->lifecycle->failure() instanceof Failure) {
+   225   103x              return $this->lifecycle->timer();
    226                 }
    227
+   228   574x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    229
+   230   574x          foreach ($this->spaces as $space) {
+   231   574x              if ($space->write() instanceof Keys) {
+   232   574x                  $times[] = $this->assembler->due($space);
    233                     }
    234                 }
    235
+   236   574x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    237
+   238   574x          return $times === [] ? null : min($times);
    239             }
    240
+   241   531x      public function expire(int $now): void
    242             {
+   243   531x          if ($this->lifecycle->ended($now)) {
+   244    22x              return;
    245                 }
    246
+   247   529x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   248   529x          $this->lost($lost);
    249
+   250   529x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   251     8x              $this->draining = true;
+   252     8x              $this->lifecycle->fail(Failures::unreachable($this->established()));
    253
+   254     8x              return;
    255                 }
    256
+   257   529x          if ($space instanceof Space) {
+   258    81x              $this->probe($space, $probes);
    259                 }
    260
+   261   529x          if ($this->lifecycle->pingDue($now)) {
+   262     2x              $this->spaces['Application']->ping();
    263                 }
    264
+   265   529x          $this->spaces['Application']->discardPrevious($now);
    266             }
    267
+   268   277x      public function keepAlive(bool $on): void
    269             {
+   270   277x          $this->lifecycle->keepAlive($on);
    271             }
    272
+   273   100x      public function close(int $applicationCode, string $reason): void
    274             {
+   275   100x          if ($this->lifecycle->failure() instanceof Failure) {
+   276     2x              return;
    277                 }
    278
+   279   100x          $established = $this->peer instanceof TransportParameters;
+   280   100x          $this->lifecycle->close(
+   281   100x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   282   100x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   283   100x              $established
+   284    80x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   285   100x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   286   100x          );
    287             }
    288
+   289   497x      public function established(): bool
    290             {
+   291   497x          return $this->connected()->peer instanceof TransportParameters;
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
+   304   531x      public function failure(): ?Failure
    305             {
+   306   531x          return $this->lifecycle->failure();
    307             }
    308
+   309    21x      public function unreachable(): void
    310             {
+   311    21x          $this->unreachable = true;
    312             }
    313
+   314    64x      public function answered(): bool
    315             {
+   316    64x          return $this->answered;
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
+   329   389x      public function openBidirectional(): ?int
    330             {
+   331   389x          return $this->established() ? $this->transfer->openBidirectional() : null;
    332             }
    333
+   334   279x      public function availableBidirectional(): int
    335             {
+   336   279x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    337             }
    338
+   339   281x      public function openUnidirectional(): ?int
    340             {
+   341   281x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    342             }
    343
+   344   389x      public function write(int $id, string $bytes, bool $fin): int
    345             {
+   346   389x          return $this->connected()->transfer->write($id, $bytes, $fin);
    347             }
    348
+   349    23x      public function writable(int $id): int
    350             {
+   351    23x          return $this->connected()->transfer->writable($id);
    352             }
    353
+   354   380x      public function read(int $id): string
    355             {
+   356   380x          $bytes = $this->buffered()->transfer->read($id);
    357
+   358   372x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   359   360x              $this->connected();
    360                 }
    361
+   362   363x          return $bytes;
    363             }
    364
+   365   355x      public function finished(int $id): bool
    366             {
+   367   355x          return $this->buffered()->transfer->finished($id);
    368             }
    369
    370             /**
    371              * @return list<int>
    372              */
+   373   295x      public function incoming(): array
    374             {
+   375   295x          return $this->buffered()->transfer->incoming();
    376             }
    377
+   378   308x      public function resetReceived(int $id): ?int
    379             {
+   380   308x          return $this->buffered()->transfer->resetReceived($id);
    381             }
    382
+   383    25x      public function resetFinalSize(int $id): ?int
    384             {
+   385    25x          return $this->buffered()->transfer->resetFinalSize($id);
    386             }
    387
+   388   281x      public function stopReceived(int $id): ?int
    389             {
+   390   281x          return $this->connected()->transfer->stopReceived($id);
    391             }
    392
+   393    52x      public function reset(int $id, int $code): void
    394             {
+   395    52x          $this->connected()->transfer->reset($id, $code);
    396             }
    397
+   398    53x      public function stop(int $id, int $code): void
    399             {
+   400    53x          $this->connected()->transfer->stop($id, $code);
    401             }
    402
+   403   516x      private function connected(): self
    404             {
+   405   516x          $failure = $this->lifecycle->failure();
    406
+   407   516x          if ($failure instanceof Failure) {
+   408    36x              throw $failure;
    409                 }
    410
+   411   507x          return $this;
    412             }
    413
+   414   384x      private function buffered(): self
    415             {
+   416   384x          return $this->draining ? $this : $this->connected();
    417             }
    418
+   419   598x      private function elicited(): int
    420             {
+   421   598x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    422             }
    423
+   424   568x      private function space(PacketType $type): PacketSpace
    425             {
    426                 return match ($type) {
+   427   568x              PacketType::Initial => $this->spaces['Initial'],
+   428   566x              PacketType::Handshake => $this->spaces['Handshake'],
+   429   568x              default => $this->spaces['Application'],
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
+   466   558x      private function packet(PacketType $type, string $bytes, int $now): bool
    467             {
+   468   558x          $space = $this->space($type);
+   469   558x          $repeated = $type === PacketType::Initial && $this->remember($bytes);
    470
+   471   558x          if (!$space->readable()) {
+   472    28x              if (!$space->discarded()) {
+   473     7x                  $space->buffer($bytes);
+   474    22x              } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
+   475    11x                  $this->initialHastenedAt = $now;
    476                     }
    477
+   478    28x              return false;
    479                 }
    480
+   481   558x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    482
+   483   558x          if (!$packet instanceof Packet) {
+   484    13x              $limit = $this->integrityLimit ?? $space->integrityLimit();
    485
+   486    13x              if (++$this->unauthenticated > $limit) {
+   487     2x                  throw new ProtocolError(TransportError::AeadLimitReached, sprintf('More than %d packets failed authentication on this connection, the integrity limit of its cipher (RFC 9001 section 6.6).', $limit));
    488                     }
    489
+   490    13x              return false;
    491                 }
    492
+   493   558x          if ($type === PacketType::Initial) {
+   494   558x              if ($packet->token !== '') {
+   495     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    496                     }
    497
+   498   556x              if ($this->serverScid === null) {
+   499   556x                  $this->serverScid = $packet->scid;
+   500   556x                  $this->cids->replaceInitial($packet->scid);
    501                     }
    502                 }
    503
+   504   556x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   505     3x              return true;
    506                 }
    507
+   508   556x          $frames = FrameCodec::parse($packet->payload, $type);
+   509   556x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    510
+   511   556x          if (!$space->accept($packet, $eliciting, $now)) {
+   512    10x              return true;
    513                 }
    514
+   515   556x          $this->answered = true;
+   516   556x          $this->lifecycle->received($now);
+   517   556x          $this->unreachable = false;
+   518   556x          $this->silentProbes = 0;
    519
+   520   556x          foreach ($frames as $frame) {
+   521   556x              if ($frame instanceof Ack) {
+   522   555x                  $this->ack($space, $frame, $now);
+   523   555x              } elseif ($frame instanceof Crypto) {
+   524   555x                  $this->crypto($space, $frame);
+   525   478x              } elseif ($frame instanceof HandshakeDone) {
+   526   461x                  $this->confirmed = true;
+   527   461x                  $this->discard($this->spaces['Handshake']);
+   528   420x              } elseif ($frame instanceof RetireConnectionId) {
+   529     5x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   530   418x              } elseif ($frame instanceof ConnectionClose) {
+   531    44x                  $this->draining = true;
+   532    44x                  $this->lifecycle->fail(Failures::peerClosed($frame->application, $frame->code, $frame->reason, $this->applicationError));
    533
+   534    43x                  return true;
    535                     } else {
+   536   407x                  $this->transfer->frame($frame);
    537                     }
    538                 }
    539
+   540   556x          return true;
    541             }
    542
+   543   555x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    544             {
+   545   555x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   546   555x          $space->peerAcked($ack->largest);
    547
+   548   555x          foreach ($acked as $packet) {
+   549   555x              foreach ($packet->frames as $frame) {
+   550   555x                  if ($frame instanceof Crypto) {
+   551   555x                      $space->cryptoAcked($frame);
+   552   462x                  } elseif ($frame instanceof Ack) {
+   553   462x                      $space->acks->acknowledged($frame->largest);
    554                         } else {
+   555   373x                      $this->transfer->acked($frame);
    556                         }
    557                     }
    558                 }
    559
+   560   555x          $this->lost($lost);
    561             }
    562
    563             /**
    564              * @param list<SentPacket> $packets
    565              */
+   566   564x      private function lost(array $packets): void
    567             {
+   568   564x          $this->losses += \count($packets);
    569
+   570   564x          foreach ($packets as $packet) {
+   571    36x              $this->resend($packet);
    572                 }
    573             }
    574
+   575    81x      private function probe(Space $expired, int $probes): void
    576             {
+   577    81x          foreach ($this->spaces as $space) {
+   578    81x              if ($space->space === $expired) {
+   579    81x                  $space->probe($probes);
+   580    81x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   581    10x                  $space->probe(1);
    582                     }
    583                 }
    584             }
    585
+   586    80x      private function resend(SentPacket $packet): void
    587             {
+   588    80x          foreach ($packet->frames as $frame) {
+   589    75x              if ($frame instanceof Crypto) {
+   590    39x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    591                     } else {
+   592    53x                  $this->transfer->lost($frame);
    593                     }
    594                 }
    595             }
    596
+   597   555x      private function crypto(PacketSpace $space, Crypto $frame): void
    598             {
+   599   555x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   600     4x              $this->hasten();
    601                 }
    602
+   603   555x          $bytes = $space->receiveCrypto($frame);
    604
+   605   555x          if ($bytes === '') {
+   606    10x              return;
    607                 }
    608
+   609   555x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   610   552x              if ($event instanceof SecretsReady) {
+   611   552x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   612   528x              } elseif ($event instanceof Send) {
+   613   528x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    614                     } else {
+   615   528x                  $this->complete($event);
    616                     }
    617                 }
    618             }
    619
+   620   558x      private function remember(string $initial): bool
    621             {
+   622   558x          $hash = hash('xxh128', $initial);
    623
+   624   558x          if (isset($this->serverInitials[$hash])) {
+   625     6x              return true;
    626                 }
    627
+   628   558x          if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
+   629     4x              array_shift($this->serverInitials);
    630                 }
    631
+   632   558x          $this->serverInitials[$hash] = true;
    633
+   634   558x          return false;
    635             }
    636
+   637    12x      private function hasten(): bool
    638             {
+   639    12x          if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
+   640     5x              return false;
    641                 }
    642
+   643    11x          ++$this->earlyResends;
    644
+   645    11x          return $this->hastened = true;
    646             }
    647
+   648   555x      private static function epoch(Space $space): Epoch
    649             {
    650                 return match ($space) {
+   651   555x              Space::Initial => Epoch::Initial,
+   652   545x              Space::Handshake => Epoch::Handshake,
+   653   555x              Space::Application => Epoch::Application,
    654                 };
    655             }
    656
+   657   528x      private function complete(Completed $completed): void
    658             {
+   659   528x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   660   528x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   661   522x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    662
+   663   522x          if ($peer->statelessResetToken !== null) {
+   664   522x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    665                 }
    666
+   667   522x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   668   522x          $this->alpn = $completed->alpn;
+   669   522x          $this->peer = $peer;
+   670   522x          $this->transfer->establish($peer);
    671             }
    672
+   673   523x      private function discard(PacketSpace $space): void
    674             {
+   675   523x          $this->recovery->discard($space->space);
+   676   523x          $space->discard();
    677             }
    678
+   679    43x      private function fail(Failure $failure, ProtocolError $error): void
    680             {
+   681    43x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    682             }
    683
+   684    64x      private function closeSpace(): PacketSpace
    685             {
+   686    64x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    687             }
    688         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
