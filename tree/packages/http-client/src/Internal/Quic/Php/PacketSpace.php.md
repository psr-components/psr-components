[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PacketSpace.php`

# `packages/http-client/src/Internal/Quic/Php/PacketSpace.php`

**100.0%** of lines covered: 105 of 105.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/PacketSpace.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#89 fix\(http-client\): close four low-severity findings in the PHP QUIC transport](https://github.com/psr-components/psr-components/pull/89) |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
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
      7         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
      9         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
     10         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
     12         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     15         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
     16         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     17         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     18         use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
     19
     20         /**
     21          * @internal
     22          */
     23         final class PacketSpace
     24         {
     25             public const int MAX_CRYPTO_BUFFER = 65_536;
     26
     27             public const int MAX_PENDING = 8;
     28
     29             public const int AES_GCM_KEY_UPDATE_AFTER = (1 << 23) - (1 << 16);
     30
     31             public const int CHACHA20_KEY_UPDATE_AFTER = (1 << 62) - (1 << 16);
     32
     33             public readonly AckTracker $acks;
     34
     35             public int $probes = 0;
     36
     37             public bool $answered = false;
     38
     39             private readonly Reassembly $incoming;
     40
     41             private readonly SendStream $outgoing;
     42
     43             private ?Keys $read = null;
     44
     45             private ?Keys $write = null;
     46
     47             private bool $discarded = false;
     48
     49             private int $nextNumber = 0;
     50
     51             private int $largestReceived = -1;
     52
     53             private int $largestAcked = -1;
     54
     55             private int $cryptoSent = 0;
     56
     57             private int $ackOnly = 0;
     58
     59             private int $elicited = 0;
     60
     61             private bool $phase = false;
     62
     63             private ?Keys $next = null;
     64
     65             private ?Keys $previous = null;
     66
     67             private ?int $previousUntil = null;
     68
     69             private ?int $phaseSent = null;
     70
     71             private ?int $phaseReceived = null;
     72
     73             private bool $phaseAcknowledged = true;
     74
     75             private int $sealed = 0;
     76
     77             /** @var list<array{string, int}> */
     78             private array $pending = [];
     79
     80             /** @var array<int|string, object> */
     81             private array $control = [];
     82
+    83   680x      public function __construct(public readonly Space $space)
     84             {
+    85   680x          $this->acks = new AckTracker();
+    86   680x          $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
+    87   680x          $this->outgoing = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
     88             }
     89
+    90   663x      public function install(Keys $read, Keys $write): void
     91             {
+    92   663x          $this->read = $read;
+    93   663x          $this->write = $write;
+    94   663x          $this->next = $this->space === Space::Application ? $read->next() : null;
     95             }
     96
+    97   662x      public function write(): ?Keys
     98             {
+    99   662x          return $this->write;
    100             }
    101
+   102   597x      public function readable(): bool
    103             {
+   104   597x          return $this->read instanceof Keys;
    105             }
    106
+   107   554x      public function discard(): void
    108             {
+   109   554x          $this->read = null;
+   110   554x          $this->write = null;
+   111   554x          $this->discarded = true;
+   112   554x          $this->pending = [];
+   113   554x          $this->probes = 0;
    114             }
    115
+   116   656x      public function discarded(): bool
    117             {
+   118   656x          return $this->discarded;
    119             }
    120
+   121     9x      public function buffer(string $packet, int $now): bool
    122             {
+   123     9x          if (\count($this->pending) >= self::MAX_PENDING) {
+   124     2x              return false;
    125                 }
    126
+   127     9x          $this->pending[] = [$packet, $now];
    128
+   129     9x          return true;
    130             }
    131
    132             /** @return list<array{string, int}> */
+   133   577x      public function ready(): array
    134             {
+   135   577x          if (!$this->read instanceof Keys) {
+   136   517x              return [];
    137                 }
    138
+   139   559x          $pending = $this->pending;
+   140   559x          $this->pending = [];
    141
+   142   559x          return $pending;
    143             }
    144
+   145   597x      public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    146             {
+   147   597x          $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;
    148
+   149   597x          if ($opened instanceof Packet && $this->space === Space::Application) {
+   150   501x              $this->opened($opened, $keepPreviousUntil);
    151                 }
    152
+   153   597x          return $opened;
    154             }
    155
+   156    11x      public function integrityLimit(): int
    157             {
+   158    11x          return ($this->read->suite ?? CipherSuite::Aes128GcmSha256)->integrityLimit();
    159             }
    160
+   161   662x      public function phase(): bool
    162             {
+   163   662x          return $this->phase;
    164             }
    165
+   166   656x      public function updateDue(?int $after, bool $confirmed): bool
    167             {
+   168   656x          $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);
    169
+   170   656x          return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
    171             }
    172
+   173    11x      public function update(): void
    174             {
+   175    11x          $this->previous = $this->read;
+   176    11x          $this->read = $this->next;
+   177    11x          $this->next = $this->read?->next();
+   178    11x          $this->write = $this->write?->next();
+   179    11x          $this->phase = !$this->phase;
+   180    11x          $this->previousUntil = null;
+   181    11x          $this->phaseSent = null;
+   182    11x          $this->phaseReceived = null;
+   183    11x          $this->phaseAcknowledged = false;
+   184    11x          $this->sealed = 0;
    185             }
    186
+   187   623x      public function keyDiscard(): ?int
    188             {
+   189   623x          return $this->previousUntil;
    190             }
    191
+   192   618x      public function discardPrevious(int $now): void
    193             {
+   194   618x          if ($this->previousUntil !== null && $now >= $this->previousUntil) {
+   195     3x              $this->previous = null;
+   196     3x              $this->previousUntil = null;
    197                 }
    198             }
    199
+   200   566x      public function ackSent(Ack $ack): void
    201             {
+   202   566x          $this->acks->sent();
+   203   566x          $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    204             }
    205
+   206   595x      public function accept(Packet $packet, bool $ackEliciting, int $now, int $held): bool
    207             {
+   208   595x          if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now, $held)) {
+   209    12x              return false;
    210                 }
    211
+   212   595x          $this->largestReceived = max($this->largestReceived, $packet->packetNumber);
    213
+   214   595x          return true;
    215             }
    216
+   217   662x      public function nextNumber(): int
    218             {
+   219   662x          return $this->nextNumber++;
    220             }
    221
+   222   662x      public function recordSent(int $number, bool $ackEliciting): void
    223             {
+   224   662x          $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
+   225   662x          $this->elicited += $ackEliciting ? 1 : 0;
+   226   662x          $this->phaseSent ??= $number;
+   227   662x          ++$this->sealed;
    228             }
    229
+   230   656x      public function elicited(): int
    231             {
+   232   656x          return $this->elicited;
    233             }
    234
+   235   454x      public function ackOnly(): int
    236             {
+   237   454x          return $this->ackOnly;
    238             }
    239
+   240   656x      public function sentAny(): bool
    241             {
+   242   656x          return $this->nextNumber > 0;
    243             }
    244
+   245   594x      public function peerAcked(int $largest): void
    246             {
+   247   594x          $this->largestAcked = max($this->largestAcked, $largest);
    248             }
    249
+   250   662x      public function largestAcked(): int
    251             {
+   252   662x          return $this->largestAcked;
    253             }
    254
+   255   576x      public function repeated(Crypto $frame): bool
    256             {
+   257   576x          return $frame->offset + \strlen($frame->data) <= $this->incoming->readOffset();
    258             }
    259
+   260   592x      public function receiveCrypto(Crypto $frame): string
    261             {
+   262   592x          $this->incoming->add($frame->offset, $frame->data);
    263
+   264   592x          return $this->incoming->read();
    265             }
    266
+   267   659x      public function sendCrypto(string $bytes): void
    268             {
+   269   659x          $this->outgoing->write($bytes, false);
    270             }
    271
+   272   661x      public function nextCrypto(int $maxBytes): ?Crypto
    273             {
+   274   661x          $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;
    275
+   276   661x          if (!$frame instanceof Stream) {
+   277   661x              return null;
    278                 }
    279
+   280   658x          $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));
    281
+   282   658x          return new Crypto($frame->offset, $frame->data);
    283             }
    284
+   285   594x      public function cryptoAcked(Crypto $frame): void
    286             {
+   287   594x          $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    288             }
    289
+   290    42x      public function cryptoLost(Crypto $frame): void
    291             {
+   292    42x          $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    293             }
    294
+   295   137x      public function queue(object $frame): void
    296             {
+   297   137x          $key = match (true) {
+   298   137x              $frame instanceof MaxData => 'data',
+   299   133x              $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
+   300   127x              $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
+   301   113x              $frame instanceof PathResponse => 'path',
+   302   110x              $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
+   303   106x              $frame instanceof ResetStream => 'reset ' . $frame->streamId,
+   304    91x              $frame instanceof StopSending => 'stop ' . $frame->streamId,
+   305    33x              default => null,
    306                 };
    307
+   308   137x          if ($key === null) {
+   309    33x              $this->control[] = $frame;
    310                 } else {
+   311   117x              $this->control[$key] = $frame;
    312                 }
    313             }
    314
+   315   675x      public function nextControl(int $room): ?object
    316             {
+   317   675x          foreach ($this->control as $key => $frame) {
+   318   135x              if (\strlen(FrameCodec::encode($frame)) <= $room) {
+   319   135x                  unset($this->control[$key]);
    320
+   321   135x                  return $frame;
    322                     }
    323                 }
    324
+   325   675x          return null;
    326             }
    327
+   328    98x      public function probe(int $count): void
    329             {
+   330    98x          $this->probes = $count;
    331             }
    332
+   333     3x      public function ping(): void
    334             {
+   335     3x          $this->probes = max($this->probes, 1);
    336             }
    337
+   338   111x      public function resendCrypto(): bool
    339             {
+   340   111x          return !$this->discarded && $this->outgoing->lost(0, $this->cryptoSent, false);
    341             }
    342
+   343   501x      private function keys(bool $phase, int $number): ?Keys
    344             {
+   345   501x          if ($phase === $this->phase) {
+   346   501x              return $this->read;
    347                 }
    348
+   349    16x          return $this->previousFor($number) ? $this->previous : $this->next;
    350             }
    351
+   352    16x      private function previousFor(int $number): bool
    353             {
+   354    16x          return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    355             }
    356
+   357   501x      private function opened(Packet $packet, int $keepPreviousUntil): void
    358             {
+   359   501x          if ($packet->keyPhase !== $this->phase) {
+   360    11x              if ($this->previousFor($packet->packetNumber)) {
+   361     5x                  return;
    362                     }
    363
+   364     7x              if (!$this->phaseAcknowledged) {
+   365     1x                  throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
    366                     }
    367
+   368     7x              $this->update();
    369                 }
    370
+   371   501x          if ($this->phaseReceived === null) {
+   372   501x              $this->phaseReceived = $packet->packetNumber;
+   373   501x              $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
    374                 }
    375             }
    376         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
