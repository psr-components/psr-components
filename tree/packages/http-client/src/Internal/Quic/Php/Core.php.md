[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `Core.php`

# `packages/http-client/src/Internal/Quic/Php/Core.php`

**100.0%** of lines covered: 247 of 247.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c382d730027afbdace70f115dc3eaf8d9b6b3a78/packages/http-client/src/Internal/Quic/Php/Core.php) at `c382d73`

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
     33             private const int REMEMBERED_INITIALS = 16;
     34
     35             private const int MAX_REASON_LENGTH = 256;
     36
     37             private const int CRYPTO_FRAME_TYPE = 0x06;
     38
     39             private const int APPLICATION_CLOSE_FRAME_TYPE = 0x00;
     40
     41             private const int RETIRE_CONNECTION_ID_FRAME_TYPE = 0x19;
     42
     43             private readonly Rtt $rtt;
     44
     45             private readonly Recovery $recovery;
     46
     47             private readonly Assembler $assembler;
     48
     49             private readonly ConnectionIds $cids;
     50
     51             /** @var array{Initial: PacketSpace, Handshake: PacketSpace, Application: PacketSpace} */
     52             private readonly array $spaces;
     53
     54             private string $token = '';
     55
     56             private ?string $serverScid = null;
     57
     58             private ?string $retryScid = null;
     59
     60             private bool $confirmed = false;
     61
     62             private string $alpn = '';
     63
     64             private ?TransportParameters $peer = null;
     65
     66             private readonly Transfer $transfer;
     67
     68             private readonly Lifecycle $lifecycle;
     69
     70             private int $losses = 0;
     71
     72             private bool $draining = false;
     73
     74             private bool $answered = false;
     75
     76             private bool $unreachable = false;
     77
     78             private int $silentProbes = 0;
     79
     80             private int $earlyResends = 0;
     81
     82             private bool $hastened = false;
     83
     84             private ?int $initialHastenedAt = null;
     85
     86             /** @var array<string, true> */
     87             private array $serverInitials = [];
     88
     89             private bool $keyUpdated = false;
     90
     91             /** @param (Closure(int): string)|null $applicationError */
+    92   503x      public function __construct(
     93                 private readonly ClientHandshake $tls,
     94                 TransportParameters $local,
     95                 private readonly string $originalDcid,
     96                 private readonly string $scid,
     97                 private readonly ?int $keyUpdateAfter = null,
     98                 private readonly ?Closure $applicationError = null,
     99                 private readonly bool $keyUpdateOnce = false,
    100             ) {
+   101   503x          $cc = new NewReno();
+   102   503x          $this->rtt = new Rtt();
+   103   503x          $this->recovery = new Recovery($this->rtt, $cc, self::DEFAULT_MAX_ACK_DELAY_NS);
+   104   503x          $this->assembler = new Assembler($this->recovery, $cc, $local->ackDelayExponent, $local->maxAckDelay * 1_000_000);
+   105   503x          $this->cids = new ConnectionIds($originalDcid, $local->activeConnectionIdLimit);
+   106   503x          $this->spaces = ['Initial' => new PacketSpace(Space::Initial), 'Handshake' => new PacketSpace(Space::Handshake), 'Application' => new PacketSpace(Space::Application)];
+   107   503x          $this->transfer = new Transfer($local, $this->spaces['Application'], $this->cids);
+   108   503x          $this->lifecycle = new Lifecycle($this->recovery, $local->maxIdleTimeout);
+   109   503x          [$client, $server] = InitialSecrets::for($originalDcid);
+   110   503x          $this->spaces['Initial']->install($server, $client);
+   111   503x          $this->spaces['Initial']->sendCrypto($this->tls->start());
    112             }
    113
+   114   479x      public function receive(string $datagram, int $now): void
    115             {
+   116   479x          if ($this->lifecycle->ended($now)) {
+   117    17x              if ((Packets::peek($datagram, \strlen($this->scid))[1] ?? null) === $this->scid) {
+   118    15x                  $this->lifecycle->answer($now);
    119                     }
    120
+   121    17x              return;
    122                 }
    123
+   124   479x          $this->spaces['Application']->discardPrevious($now);
    125
    126                 try {
+   127   479x              $first = null;
+   128   479x              $opened = false;
    129
+   130   479x              foreach (Packets::split($datagram, \strlen($this->scid)) as $packet) {
+   131   479x                  [$type, $dcid] = Packets::peek($packet, \strlen($this->scid)) ?? [PacketType::VersionNegotiation, ''];
+   132   479x                  $first ??= $dcid;
    133
+   134   479x                  if ($dcid !== $this->scid || $dcid !== $first) {
+   135    19x                      continue;
    136                         }
    137
+   138   477x                  if ($type === PacketType::VersionNegotiation) {
+   139     5x                      $this->versionNegotiation($packet);
+   140   474x                  } elseif ($type === PacketType::Retry) {
+   141    10x                      $this->retry($packet);
    142                         } else {
+   143   472x                      $opened = $this->packet($type, $packet, $now) || $opened;
    144                         }
    145
+   146   475x                  if ($this->lifecycle->failure() instanceof Failure) {
+   147    41x                      return;
    148                         }
    149                     }
    150
+   151   456x              foreach ([PacketType::Handshake, PacketType::OneRtt] as $type) {
+   152   456x                  foreach ($this->space($type)->ready() as $packet) {
+   153     7x                      $opened = $this->packet($type, $packet, $now) || $opened;
    154
+   155     7x                      if ($this->lifecycle->failure() instanceof Failure) {
+   156     1x                          return;
    157                             }
    158                         }
    159                     }
    160
+   161   456x              if (!$opened && $this->cids->isStatelessReset($datagram)) {
+   162     6x                  $this->draining = true;
+   163     6x                  $this->lifecycle->fail(Failures::statelessReset());
    164
+   165     6x                  return;
    166                     }
    167
+   168   456x              $this->transfer->flow();
+   169    27x          } catch (ProtocolError $error) {
+   170    15x              $this->fail(Failures::local($error), $error);
+   171    12x          } catch (HandshakeFailure $failure) {
+   172    12x              $this->fail(Failures::handshake($failure), new ProtocolError(0x0100 + $failure->alert->value, $failure->getMessage(), self::CRYPTO_FRAME_TYPE));
    173                 }
    174             }
    175
+   176   503x      public function transmit(int $now): ?string
    177             {
+   178   503x          if ($this->lifecycle->ended($now)) {
+   179   179x              $close = $this->lifecycle->closing($now);
    180
+   181   179x              return $close === null ? null : $this->assembler->close($close[0], $close[1], $this->cids->current(), $this->scid, $this->token, $now);
    182                 }
    183
+   184   502x          if ((!$this->keyUpdateOnce || !$this->keyUpdated) && $this->spaces['Application']->updateDue($this->keyUpdateAfter, $this->confirmed)) {
+   185     4x              $this->spaces['Application']->update();
+   186     4x              $this->keyUpdated = true;
    187                 }
    188
+   189   502x          foreach ($this->spaces as $space) {
+   190   502x              if ($space->probes > 0) {
+   191    60x                  $space->resendCrypto();
+   192    60x                  $oldest = $this->recovery->oldest($space->space);
    193
+   194    60x                  if ($oldest instanceof SentPacket) {
+   195    58x                      $this->resend($oldest);
    196                         }
    197                     }
    198                 }
    199
+   200   502x          $elicited = $this->elicited();
+   201   502x          $datagram = $this->assembler->datagram(array_values($this->spaces), $this->cids->current(), $this->scid, $this->token, $now, $this->transfer->nextStream(...));
+   202   502x          $this->hastened = false;
    203
+   204   502x          if ($this->elicited() > $elicited) {
+   205   502x              $this->lifecycle->sent($now);
    206                 }
    207
+   208   502x          if (!$this->spaces['Initial']->discarded() && $this->spaces['Handshake']->sentAny()) {
+   209   446x              $this->discard($this->spaces['Initial']);
    210                 }
    211
+   212   502x          return $datagram;
    213             }
    214
+   215   483x      public function timer(): ?int
    216             {
+   217   483x          if ($this->lifecycle->failure() instanceof Failure) {
+   218    83x              return $this->lifecycle->timer();
    219                 }
    220
+   221   482x          $times = [$this->recovery->timer($this->confirmed), $this->spaces['Application']->keyDiscard(), $this->lifecycle->timer()];
    222
+   223   482x          foreach ($this->spaces as $space) {
+   224   482x              if ($space->write() instanceof Keys) {
+   225   482x                  $times[] = $this->assembler->due($space);
    226                     }
    227                 }
    228
+   229   482x          $times = array_filter($times, static fn(?int $time): bool => $time !== null);
    230
+   231   482x          return $times === [] ? null : min($times);
    232             }
    233
+   234   446x      public function expire(int $now): void
    235             {
+   236   446x          if ($this->lifecycle->ended($now)) {
+   237    16x              return;
    238                 }
    239
+   240   445x          [$lost, $probes, $space] = $this->recovery->timeout($now, $this->confirmed, $this->spaces['Handshake']->write() instanceof Keys);
+   241   445x          $this->lost($lost);
    242
+   243   445x          if ($this->unreachable && $probes > 0 && ++$this->silentProbes >= self::UNREACHABLE_PROBES) {
+   244     4x              $this->draining = true;
+   245     4x              $this->lifecycle->fail(Failures::unreachable());
    246
+   247     4x              return;
    248                 }
    249
+   250   445x          if ($space instanceof Space) {
+   251    59x              $this->probe($space, $probes);
    252                 }
    253
+   254   445x          if ($this->lifecycle->pingDue($now)) {
+   255     1x              $this->spaces['Application']->ping();
    256                 }
    257
+   258   445x          $this->spaces['Application']->discardPrevious($now);
    259             }
    260
+   261   238x      public function keepAlive(bool $on): void
    262             {
+   263   238x          $this->lifecycle->keepAlive($on);
    264             }
    265
+   266    90x      public function close(int $applicationCode, string $reason): void
    267             {
+   268    90x          if ($this->lifecycle->failure() instanceof Failure) {
+   269     2x              return;
    270                 }
    271
+   272    90x          $established = $this->peer instanceof TransportParameters;
+   273    90x          $this->lifecycle->close(
+   274    90x              Failures::closed($applicationCode, $reason, $this->applicationError),
+   275    90x              $established ? $this->spaces['Application'] : $this->closeSpace(),
+   276    90x              $established
+   277    76x                  ? new ConnectionClose(true, $applicationCode, self::APPLICATION_CLOSE_FRAME_TYPE, substr($reason, 0, self::MAX_REASON_LENGTH))
+   278    90x                  : new ConnectionClose(false, TransportError::ApplicationError->value, self::APPLICATION_CLOSE_FRAME_TYPE, ''),
+   279    90x          );
    280             }
    281
+   282   422x      public function established(): bool
    283             {
+   284   422x          return $this->connected()->peer instanceof TransportParameters;
    285             }
    286
+   287     5x      public function alpn(): string
    288             {
+   289     5x          return $this->connected()->alpn;
    290             }
    291
+   292     9x      public function peer(): ?TransportParameters
    293             {
+   294     9x          return $this->connected()->peer;
    295             }
    296
+   297   435x      public function failure(): ?Failure
    298             {
+   299   435x          return $this->lifecycle->failure();
    300             }
    301
+   302    10x      public function unreachable(): void
    303             {
+   304    10x          $this->unreachable = true;
    305             }
    306
+   307    24x      public function answered(): bool
    308             {
+   309    24x          return $this->answered;
    310             }
    311
+   312    14x      public function losses(): int
    313             {
+   314    14x          return $this->losses;
    315             }
    316
+   317     1x      public function tracked(): int
    318             {
+   319     1x          return $this->recovery->tracked();
    320             }
    321
+   322   327x      public function openBidirectional(): ?int
    323             {
+   324   327x          return $this->established() ? $this->transfer->openBidirectional() : null;
    325             }
    326
+   327   244x      public function availableBidirectional(): int
    328             {
+   329   244x          return $this->established() ? $this->transfer->availableBidirectional() : 0;
    330             }
    331
+   332   246x      public function openUnidirectional(): ?int
    333             {
+   334   246x          return $this->established() ? $this->transfer->openUnidirectional() : null;
    335             }
    336
+   337   329x      public function write(int $id, string $bytes, bool $fin): int
    338             {
+   339   329x          return $this->connected()->transfer->write($id, $bytes, $fin);
    340             }
    341
+   342    14x      public function writable(int $id): int
    343             {
+   344    14x          return $this->connected()->transfer->writable($id);
    345             }
    346
+   347   320x      public function read(int $id): string
    348             {
+   349   320x          $bytes = $this->buffered()->transfer->read($id);
    350
+   351   316x          if ($bytes === '' && !$this->transfer->finished($id)) {
+   352   310x              $this->connected();
    353                 }
    354
+   355   308x          return $bytes;
    356             }
    357
+   358   302x      public function finished(int $id): bool
    359             {
+   360   302x          return $this->buffered()->transfer->finished($id);
    361             }
    362
    363             /**
    364              * @return list<int>
    365              */
+   366   254x      public function incoming(): array
    367             {
+   368   254x          return $this->buffered()->transfer->incoming();
    369             }
    370
+   371   266x      public function resetReceived(int $id): ?int
    372             {
+   373   266x          return $this->buffered()->transfer->resetReceived($id);
    374             }
    375
+   376   247x      public function stopReceived(int $id): ?int
    377             {
+   378   247x          return $this->connected()->transfer->stopReceived($id);
    379             }
    380
+   381    43x      public function reset(int $id, int $code): void
    382             {
+   383    43x          $this->connected()->transfer->reset($id, $code);
    384             }
    385
+   386    49x      public function stop(int $id, int $code): void
    387             {
+   388    49x          $this->connected()->transfer->stop($id, $code);
    389             }
    390
+   391   441x      private function connected(): self
    392             {
+   393   441x          $failure = $this->lifecycle->failure();
    394
+   395   441x          if ($failure instanceof Failure) {
+   396    28x              throw $failure;
    397                 }
    398
+   399   432x          return $this;
    400             }
    401
+   402   323x      private function buffered(): self
    403             {
+   404   323x          return $this->draining ? $this : $this->connected();
    405             }
    406
+   407   502x      private function elicited(): int
    408             {
+   409   502x          return array_sum(array_map(static fn(PacketSpace $space): int => $space->elicited(), $this->spaces));
    410             }
    411
+   412   477x      private function space(PacketType $type): PacketSpace
    413             {
    414                 return match ($type) {
+   415   477x              PacketType::Initial => $this->spaces['Initial'],
+   416   475x              PacketType::Handshake => $this->spaces['Handshake'],
+   417   477x              default => $this->spaces['Application'],
    418                 };
    419             }
    420
+   421     5x      private function versionNegotiation(string $packet): void
    422             {
+   423     5x          $versions = $this->contacted() ? null : Packets::versions($packet);
+   424     5x          $this->answered = $this->answered || $versions !== null;
    425
+   426     5x          if ($versions !== null && !\in_array(1, $versions, true)) {
+   427     2x              $this->lifecycle->fail(Failures::versionNegotiation());
    428                 }
    429             }
    430
+   431    10x      private function retry(string $packet): void
    432             {
+   433    10x          $retry = $this->contacted() ? null : Packets::retry($packet);
    434
+   435    10x          if ($retry === null || $retry['token'] === '' || $retry['scid'] === $this->originalDcid || !RetryIntegrity::verify($this->originalDcid, $packet)) {
+   436     5x              return;
    437                 }
    438
+   439     6x          $this->answered = true;
+   440     6x          $this->retryScid = $retry['scid'];
+   441     6x          $this->token = $retry['token'];
+   442     6x          $this->cids->replaceInitial($retry['scid']);
+   443     6x          [$client, $server] = InitialSecrets::for($retry['scid']);
+   444     6x          $this->spaces['Initial']->install($server, $client);
+   445     6x          $this->recovery->discard(Space::Initial);
+   446     6x          $this->spaces['Initial']->resendCrypto();
    447             }
    448
+   449    15x      private function contacted(): bool
    450             {
+   451    15x          return $this->serverScid !== null || $this->retryScid !== null;
    452             }
    453
+   454   472x      private function packet(PacketType $type, string $bytes, int $now): bool
    455             {
+   456   472x          $space = $this->space($type);
+   457   472x          $repeated = $type === PacketType::Initial && $this->remember($bytes);
    458
+   459   472x          if (!$space->readable()) {
+   460    24x              if (!$space->discarded()) {
+   461     7x                  $space->buffer($bytes);
+   462    18x              } elseif ($type === PacketType::Initial && !$repeated && ($this->initialHastenedAt === null || $now - $this->initialHastenedAt >= ($this->rtt->sampled() ? $this->rtt->min() : Rtt::INITIAL)) && $this->hasten()) {
+   463     9x                  $this->initialHastenedAt = $now;
    464                     }
    465
+   466    24x              return false;
    467                 }
    468
+   469   472x          $packet = $space->open($bytes, \strlen($this->scid), $this->lifecycle->keepPreviousKeysUntil($now));
    470
+   471   472x          if (!$packet instanceof Packet) {
+   472     8x              return false;
    473                 }
    474
+   475   472x          $this->answered = true;
+   476   472x          $this->lifecycle->received($now);
+   477   472x          $this->unreachable = false;
+   478   472x          $this->silentProbes = 0;
    479
+   480   472x          if ($type === PacketType::Initial) {
+   481   472x              if ($packet->token !== '') {
+   482     2x                  throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent an Initial packet with a token, which only clients may send (RFC 9000 section 17.2.2).');
    483                     }
    484
+   485   470x              if ($this->serverScid === null) {
+   486   470x                  $this->serverScid = $packet->scid;
+   487   470x                  $this->cids->replaceInitial($packet->scid);
    488                     }
    489                 }
    490
+   491   470x          if ($type !== PacketType::OneRtt && $packet->scid !== $this->serverScid) {
+   492     1x              return true;
    493                 }
    494
+   495   470x          $frames = FrameCodec::parse($packet->payload, $type);
+   496   470x          $eliciting = array_any($frames, static fn(object $frame): bool => !$frame instanceof Ack && !$frame instanceof Padding && !$frame instanceof ConnectionClose);
    497
+   498   470x          if (!$space->accept($packet, $eliciting, $now)) {
+   499     7x              return true;
    500                 }
    501
+   502   470x          foreach ($frames as $frame) {
+   503   470x              if ($frame instanceof Ack) {
+   504   469x                  $this->ack($space, $frame, $now);
+   505   469x              } elseif ($frame instanceof Crypto) {
+   506   469x                  $this->crypto($space, $frame);
+   507   407x              } elseif ($frame instanceof HandshakeDone) {
+   508   392x                  $this->confirmed = true;
+   509   392x                  $this->discard($this->spaces['Handshake']);
+   510   355x              } elseif ($frame instanceof RetireConnectionId) {
+   511     2x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('The server sent RETIRE_CONNECTION_ID for sequence %d, but this client issues no connection IDs beyond its first.', $frame->sequence), self::RETIRE_CONNECTION_ID_FRAME_TYPE);
+   512   353x              } elseif ($frame instanceof ConnectionClose) {
+   513    40x                  $this->draining = true;
+   514    40x                  $this->lifecycle->fail(Failures::peerClosed($frame, $this->applicationError));
    515
+   516    40x                  return true;
    517                     } else {
+   518   343x                  $this->transfer->frame($frame);
    519                     }
    520                 }
    521
+   522   470x          return true;
    523             }
    524
+   525   469x      private function ack(PacketSpace $space, Ack $ack, int $now): void
    526             {
+   527   469x          [$acked, $lost] = $this->recovery->acked($space->space, $ack, $now, $this->confirmed);
+   528   469x          $space->peerAcked($ack->largest);
    529
+   530   469x          foreach ($acked as $packet) {
+   531   469x              foreach ($packet->frames as $frame) {
+   532   469x                  if ($frame instanceof Crypto) {
+   533   469x                      $space->cryptoAcked($frame);
+   534   392x                  } elseif ($frame instanceof Ack) {
+   535   392x                      $space->acks->acknowledged($frame->largest);
    536                         } else {
+   537   320x                      $this->transfer->acked($frame);
    538                         }
    539                     }
    540                 }
    541
+   542   469x          $this->lost($lost);
    543             }
    544
    545             /**
    546              * @param list<SentPacket> $packets
    547              */
+   548   473x      private function lost(array $packets): void
    549             {
+   550   473x          $this->losses += \count($packets);
    551
+   552   473x          foreach ($packets as $packet) {
+   553    31x              $this->resend($packet);
    554                 }
    555             }
    556
+   557    59x      private function probe(Space $expired, int $probes): void
    558             {
+   559    59x          foreach ($this->spaces as $space) {
+   560    59x              if ($space->space === $expired) {
+   561    59x                  $space->probe($probes);
+   562    59x              } elseif ($this->recovery->oldest($space->space) instanceof SentPacket) {
+   563     9x                  $space->probe(1);
    564                     }
    565                 }
    566             }
    567
+   568    60x      private function resend(SentPacket $packet): void
    569             {
+   570    60x          foreach ($packet->frames as $frame) {
+   571    57x              if ($frame instanceof Crypto) {
+   572    30x                  $this->spaces[$packet->space->name]->cryptoLost($frame);
    573                     } else {
+   574    39x                  $this->transfer->lost($frame);
    575                     }
    576                 }
    577             }
    578
+   579   469x      private function crypto(PacketSpace $space, Crypto $frame): void
    580             {
+   581   469x          if ($space->space === Space::Handshake && $space->repeated($frame)) {
+   582    10x              $this->hasten();
    583                 }
    584
+   585   469x          $bytes = $space->receiveCrypto($frame);
    586
+   587   469x          if ($bytes === '') {
+   588    12x              return;
    589                 }
    590
+   591   469x          foreach ($this->tls->receive(self::epoch($space->space), $bytes) as $event) {
+   592   469x              if ($event instanceof SecretsReady) {
+   593   469x                  $this->spaces[$event->epoch->name]->install(Keys::derive($event->suite, $event->server), Keys::derive($event->suite, $event->client));
+   594   453x              } elseif ($event instanceof Send) {
+   595   453x                  $this->spaces[$event->epoch->name]->sendCrypto($event->bytes);
    596                     } else {
+   597   453x                  $this->complete($event);
    598                     }
    599                 }
    600             }
    601
+   602   472x      private function remember(string $initial): bool
    603             {
+   604   472x          $hash = hash('xxh128', $initial);
    605
+   606   472x          if (isset($this->serverInitials[$hash])) {
+   607     5x              return true;
    608                 }
    609
+   610   472x          if (\count($this->serverInitials) >= self::REMEMBERED_INITIALS) {
+   611     1x              array_shift($this->serverInitials);
    612                 }
    613
+   614   472x          $this->serverInitials[$hash] = true;
    615
+   616   472x          return false;
    617             }
    618
+   619    15x      private function hasten(): bool
    620             {
+   621    15x          if ($this->hastened || $this->earlyResends >= self::EARLY_CRYPTO_RESENDS || !$this->spaces['Handshake']->resendCrypto()) {
+   622    11x              return false;
    623                 }
    624
+   625     9x          ++$this->earlyResends;
    626
+   627     9x          return $this->hastened = true;
    628             }
    629
+   630   469x      private static function epoch(Space $space): Epoch
    631             {
    632                 return match ($space) {
+   633   469x              Space::Initial => Epoch::Initial,
+   634   465x              Space::Handshake => Epoch::Handshake,
+   635   469x              Space::Application => Epoch::Application,
    636                 };
    637             }
    638
+   639   453x      private function complete(Completed $completed): void
    640             {
+   641   453x          $peer = TransportParameters::parseFromServer($completed->transportParameters);
+   642   453x          $peer->validateServer($this->originalDcid, (string) $this->serverScid, $this->retryScid);
+   643   447x          $this->recovery->peerParameters($peer->ackDelayExponent, $peer->maxAckDelay * 1_000_000);
    644
+   645   447x          if ($peer->statelessResetToken !== null) {
+   646   447x              $this->cids->setInitialResetToken($peer->statelessResetToken);
    647                 }
    648
+   649   447x          $this->lifecycle->negotiate($peer->maxIdleTimeout);
+   650   447x          $this->alpn = $completed->alpn;
+   651   447x          $this->peer = $peer;
+   652   447x          $this->transfer->establish($peer);
    653             }
    654
+   655   446x      private function discard(PacketSpace $space): void
    656             {
+   657   446x          $this->recovery->discard($space->space);
+   658   446x          $space->discard();
    659             }
    660
+   661    27x      private function fail(Failure $failure, ProtocolError $error): void
    662             {
+   663    27x          $this->lifecycle->close($failure, $this->closeSpace(), new ConnectionClose(false, $error->getCode(), $error->frameType, substr($error->getMessage(), 0, self::MAX_REASON_LENGTH)));
    664             }
    665
+   666    42x      private function closeSpace(): PacketSpace
    667             {
+   668    42x          return $this->spaces['Handshake']->write() instanceof Keys ? $this->spaces['Handshake'] : ($this->spaces['Application']->write() instanceof Keys ? $this->spaces['Application'] : $this->spaces['Initial']);
    669             }
    670         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
