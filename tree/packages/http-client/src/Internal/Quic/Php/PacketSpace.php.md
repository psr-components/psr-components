[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PacketSpace.php`

# `packages/http-client/src/Internal/Quic/Php/PacketSpace.php`

**100.0%** of lines covered: 105 of 105.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4a5ccf33526c5fcd42569773039d4b91c673ebe/packages/http-client/src/Internal/Quic/Php/PacketSpace.php) at `b4a5ccf`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     37             private readonly Reassembly $incoming;
     38
     39             private readonly SendStream $outgoing;
     40
     41             private ?Keys $read = null;
     42
     43             private ?Keys $write = null;
     44
     45             private bool $discarded = false;
     46
     47             private int $nextNumber = 0;
     48
     49             private int $largestReceived = -1;
     50
     51             private int $largestAcked = -1;
     52
     53             private int $cryptoSent = 0;
     54
     55             private int $ackOnly = 0;
     56
     57             private int $elicited = 0;
     58
     59             private bool $phase = false;
     60
     61             private ?Keys $next = null;
     62
     63             private ?Keys $previous = null;
     64
     65             private ?int $previousUntil = null;
     66
     67             private ?int $phaseSent = null;
     68
     69             private ?int $phaseReceived = null;
     70
     71             private bool $phaseAcknowledged = true;
     72
     73             private int $sealed = 0;
     74
     75             /** @var list<string> */
     76             private array $pending = [];
     77
     78             /** @var array<int|string, object> */
     79             private array $control = [];
     80
+    81   487x      public function __construct(public readonly Space $space)
     82             {
+    83   487x          $this->acks = new AckTracker();
+    84   487x          $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
+    85   487x          $this->outgoing = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
     86             }
     87
+    88   485x      public function install(Keys $read, Keys $write): void
     89             {
+    90   485x          $this->read = $read;
+    91   485x          $this->write = $write;
+    92   485x          $this->next = $this->space === Space::Application ? $read->next() : null;
     93             }
     94
+    95   484x      public function write(): ?Keys
     96             {
+    97   484x          return $this->write;
     98             }
     99
+   100   452x      public function readable(): bool
    101             {
+   102   452x          return $this->read instanceof Keys;
    103             }
    104
+   105   426x      public function discard(): void
    106             {
+   107   426x          $this->read = null;
+   108   426x          $this->write = null;
+   109   426x          $this->discarded = true;
+   110   426x          $this->pending = [];
+   111   426x          $this->probes = 0;
    112             }
    113
+   114   482x      public function discarded(): bool
    115             {
+   116   482x          return $this->discarded;
    117             }
    118
+   119     8x      public function buffer(string $packet): bool
    120             {
+   121     8x          if (\count($this->pending) >= self::MAX_PENDING) {
+   122     2x              return false;
    123                 }
    124
+   125     8x          $this->pending[] = $packet;
    126
+   127     8x          return true;
    128             }
    129
    130             /** @return list<string> */
+   131   437x      public function ready(): array
    132             {
+   133   437x          if (!$this->read instanceof Keys) {
+   134   391x              return [];
    135                 }
    136
+   137   429x          $pending = $this->pending;
+   138   429x          $this->pending = [];
    139
+   140   429x          return $pending;
    141             }
    142
+   143   452x      public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    144             {
+   145   452x          $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;
    146
+   147   452x          if ($opened instanceof Packet && $this->space === Space::Application) {
+   148   391x              $this->opened($opened, $keepPreviousUntil);
    149                 }
    150
+   151   452x          return $opened;
    152             }
    153
+   154   484x      public function phase(): bool
    155             {
+   156   484x          return $this->phase;
    157             }
    158
+   159   482x      public function updateDue(?int $after, bool $confirmed): bool
    160             {
+   161   482x          $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);
    162
+   163   482x          return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
    164             }
    165
+   166    11x      public function update(): void
    167             {
+   168    11x          $this->previous = $this->read;
+   169    11x          $this->read = $this->next;
+   170    11x          $this->next = $this->read?->next();
+   171    11x          $this->write = $this->write?->next();
+   172    11x          $this->phase = !$this->phase;
+   173    11x          $this->previousUntil = null;
+   174    11x          $this->phaseSent = null;
+   175    11x          $this->phaseReceived = null;
+   176    11x          $this->phaseAcknowledged = false;
+   177    11x          $this->sealed = 0;
    178             }
    179
+   180   465x      public function keyDiscard(): ?int
    181             {
+   182   465x          return $this->previousUntil;
    183             }
    184
+   185   462x      public function discardPrevious(int $now): void
    186             {
+   187   462x          if ($this->previousUntil !== null && $now >= $this->previousUntil) {
+   188     3x              $this->previous = null;
+   189     3x              $this->previousUntil = null;
    190                 }
    191             }
    192
+   193   428x      public function ackSent(Ack $ack): void
    194             {
+   195   428x          $this->acks->sent();
+   196   428x          $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    197             }
    198
+   199   450x      public function accept(Packet $packet, bool $ackEliciting, int $now): bool
    200             {
+   201   450x          if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now)) {
+   202     7x              return false;
    203                 }
    204
+   205   450x          $this->largestReceived = max($this->largestReceived, $packet->packetNumber);
    206
+   207   450x          return true;
    208             }
    209
+   210   484x      public function nextNumber(): int
    211             {
+   212   484x          return $this->nextNumber++;
    213             }
    214
+   215   484x      public function recordSent(int $number, bool $ackEliciting): void
    216             {
+   217   484x          $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
+   218   484x          $this->elicited += $ackEliciting ? 1 : 0;
+   219   484x          $this->phaseSent ??= $number;
+   220   484x          ++$this->sealed;
    221             }
    222
+   223   482x      public function elicited(): int
    224             {
+   225   482x          return $this->elicited;
    226             }
    227
+   228   349x      public function ackOnly(): int
    229             {
+   230   349x          return $this->ackOnly;
    231             }
    232
+   233   482x      public function sentAny(): bool
    234             {
+   235   482x          return $this->nextNumber > 0;
    236             }
    237
+   238   449x      public function peerAcked(int $largest): void
    239             {
+   240   449x          $this->largestAcked = max($this->largestAcked, $largest);
    241             }
    242
+   243   484x      public function largestAcked(): int
    244             {
+   245   484x          return $this->largestAcked;
    246             }
    247
+   248   445x      public function repeated(Crypto $frame): bool
    249             {
+   250   445x          return $frame->offset + \strlen($frame->data) <= $this->incoming->readOffset();
    251             }
    252
+   253   450x      public function receiveCrypto(Crypto $frame): string
    254             {
+   255   450x          $this->incoming->add($frame->offset, $frame->data);
    256
+   257   450x          return $this->incoming->read();
    258             }
    259
+   260   484x      public function sendCrypto(string $bytes): void
    261             {
+   262   484x          $this->outgoing->write($bytes, false);
    263             }
    264
+   265   483x      public function nextCrypto(int $maxBytes): ?Crypto
    266             {
+   267   483x          $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;
    268
+   269   483x          if (!$frame instanceof Stream) {
+   270   483x              return null;
    271                 }
    272
+   273   483x          $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));
    274
+   275   483x          return new Crypto($frame->offset, $frame->data);
    276             }
    277
+   278   449x      public function cryptoAcked(Crypto $frame): void
    279             {
+   280   449x          $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    281             }
    282
+   283    26x      public function cryptoLost(Crypto $frame): void
    284             {
+   285    26x          $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    286             }
    287
+   288    88x      public function queue(object $frame): void
    289             {
+   290    88x          $key = match (true) {
+   291    88x              $frame instanceof MaxData => 'data',
+   292    86x              $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
+   293    83x              $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
+   294    75x              $frame instanceof PathResponse => 'path',
+   295    72x              $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
+   296    68x              $frame instanceof ResetStream => 'reset ' . $frame->streamId,
+   297    61x              $frame instanceof StopSending => 'stop ' . $frame->streamId,
+   298    27x              default => null,
    299                 };
    300
+   301    88x          if ($key === null) {
+   302    27x              $this->control[] = $frame;
    303                 } else {
+   304    69x              $this->control[$key] = $frame;
    305                 }
    306             }
    307
+   308   484x      public function nextControl(int $room): ?object
    309             {
+   310   484x          foreach ($this->control as $key => $frame) {
+   311    88x              if (\strlen(FrameCodec::encode($frame)) <= $room) {
+   312    88x                  unset($this->control[$key]);
    313
+   314    88x                  return $frame;
    315                     }
    316                 }
    317
+   318   484x          return null;
    319             }
    320
+   321    53x      public function probe(int $count): void
    322             {
+   323    53x          $this->probes = $count;
+   324    53x          $this->resendCrypto();
    325             }
    326
+   327     1x      public function ping(): void
    328             {
+   329     1x          $this->probes = max($this->probes, 1);
    330             }
    331
+   332    66x      public function resendCrypto(): bool
    333             {
+   334    66x          return !$this->discarded && $this->outgoing->lost(0, $this->cryptoSent, false);
    335             }
    336
+   337   391x      private function keys(bool $phase, int $number): ?Keys
    338             {
+   339   391x          if ($phase === $this->phase) {
+   340   391x              return $this->read;
    341                 }
    342
+   343    14x          return $this->previousFor($number) ? $this->previous : $this->next;
    344             }
    345
+   346    14x      private function previousFor(int $number): bool
    347             {
+   348    14x          return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    349             }
    350
+   351   391x      private function opened(Packet $packet, int $keepPreviousUntil): void
    352             {
+   353   391x          if ($packet->keyPhase !== $this->phase) {
+   354    11x              if ($this->previousFor($packet->packetNumber)) {
+   355     5x                  return;
    356                     }
    357
+   358     7x              if (!$this->phaseAcknowledged) {
+   359     1x                  throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
    360                     }
    361
+   362     7x              $this->update();
    363                 }
    364
+   365   391x          if ($this->phaseReceived === null) {
+   366   391x              $this->phaseReceived = $packet->packetNumber;
+   367   391x              $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
    368                 }
    369             }
    370         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
