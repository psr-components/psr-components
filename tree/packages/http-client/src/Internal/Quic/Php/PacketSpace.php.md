[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PacketSpace.php`

# `packages/http-client/src/Internal/Quic/Php/PacketSpace.php`

**100.0%** of lines covered: 105 of 105.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Quic/Php/PacketSpace.php) at `393411d`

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
+    81   626x      public function __construct(public readonly Space $space)
     82             {
+    83   626x          $this->acks = new AckTracker();
+    84   626x          $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
+    85   626x          $this->outgoing = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
     86             }
     87
+    88   609x      public function install(Keys $read, Keys $write): void
     89             {
+    90   609x          $this->read = $read;
+    91   609x          $this->write = $write;
+    92   609x          $this->next = $this->space === Space::Application ? $read->next() : null;
     93             }
     94
+    95   608x      public function write(): ?Keys
     96             {
+    97   608x          return $this->write;
     98             }
     99
+   100   566x      public function readable(): bool
    101             {
+   102   566x          return $this->read instanceof Keys;
    103             }
    104
+   105   530x      public function discard(): void
    106             {
+   107   530x          $this->read = null;
+   108   530x          $this->write = null;
+   109   530x          $this->discarded = true;
+   110   530x          $this->pending = [];
+   111   530x          $this->probes = 0;
    112             }
    113
+   114   606x      public function discarded(): bool
    115             {
+   116   606x          return $this->discarded;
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
+   131   550x      public function ready(): array
    132             {
+   133   550x          if (!$this->read instanceof Keys) {
+   134   496x              return [];
    135                 }
    136
+   137   535x          $pending = $this->pending;
+   138   535x          $this->pending = [];
    139
+   140   535x          return $pending;
    141             }
    142
+   143   566x      public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    144             {
+   145   566x          $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;
    146
+   147   566x          if ($opened instanceof Packet && $this->space === Space::Application) {
+   148   485x              $this->opened($opened, $keepPreviousUntil);
    149                 }
    150
+   151   566x          return $opened;
    152             }
    153
+   154    11x      public function integrityLimit(): int
    155             {
+   156    11x          return ($this->read->suite ?? CipherSuite::Aes128GcmSha256)->integrityLimit();
    157             }
    158
+   159   608x      public function phase(): bool
    160             {
+   161   608x          return $this->phase;
    162             }
    163
+   164   606x      public function updateDue(?int $after, bool $confirmed): bool
    165             {
+   166   606x          $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);
    167
+   168   606x          return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
    169             }
    170
+   171    11x      public function update(): void
    172             {
+   173    11x          $this->previous = $this->read;
+   174    11x          $this->read = $this->next;
+   175    11x          $this->next = $this->read?->next();
+   176    11x          $this->write = $this->write?->next();
+   177    11x          $this->phase = !$this->phase;
+   178    11x          $this->previousUntil = null;
+   179    11x          $this->phaseSent = null;
+   180    11x          $this->phaseReceived = null;
+   181    11x          $this->phaseAcknowledged = false;
+   182    11x          $this->sealed = 0;
    183             }
    184
+   185   581x      public function keyDiscard(): ?int
    186             {
+   187   581x          return $this->previousUntil;
    188             }
    189
+   190   586x      public function discardPrevious(int $now): void
    191             {
+   192   586x          if ($this->previousUntil !== null && $now >= $this->previousUntil) {
+   193     3x              $this->previous = null;
+   194     3x              $this->previousUntil = null;
    195                 }
    196             }
    197
+   198   535x      public function ackSent(Ack $ack): void
    199             {
+   200   535x          $this->acks->sent();
+   201   535x          $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    202             }
    203
+   204   564x      public function accept(Packet $packet, bool $ackEliciting, int $now): bool
    205             {
+   206   564x          if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now)) {
+   207    10x              return false;
    208                 }
    209
+   210   564x          $this->largestReceived = max($this->largestReceived, $packet->packetNumber);
    211
+   212   564x          return true;
    213             }
    214
+   215   608x      public function nextNumber(): int
    216             {
+   217   608x          return $this->nextNumber++;
    218             }
    219
+   220   608x      public function recordSent(int $number, bool $ackEliciting): void
    221             {
+   222   608x          $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
+   223   608x          $this->elicited += $ackEliciting ? 1 : 0;
+   224   608x          $this->phaseSent ??= $number;
+   225   608x          ++$this->sealed;
    226             }
    227
+   228   606x      public function elicited(): int
    229             {
+   230   606x          return $this->elicited;
    231             }
    232
+   233   440x      public function ackOnly(): int
    234             {
+   235   440x          return $this->ackOnly;
    236             }
    237
+   238   606x      public function sentAny(): bool
    239             {
+   240   606x          return $this->nextNumber > 0;
    241             }
    242
+   243   563x      public function peerAcked(int $largest): void
    244             {
+   245   563x          $this->largestAcked = max($this->largestAcked, $largest);
    246             }
    247
+   248   608x      public function largestAcked(): int
    249             {
+   250   608x          return $this->largestAcked;
    251             }
    252
+   253   552x      public function repeated(Crypto $frame): bool
    254             {
+   255   552x          return $frame->offset + \strlen($frame->data) <= $this->incoming->readOffset();
    256             }
    257
+   258   564x      public function receiveCrypto(Crypto $frame): string
    259             {
+   260   564x          $this->incoming->add($frame->offset, $frame->data);
    261
+   262   564x          return $this->incoming->read();
    263             }
    264
+   265   608x      public function sendCrypto(string $bytes): void
    266             {
+   267   608x          $this->outgoing->write($bytes, false);
    268             }
    269
+   270   607x      public function nextCrypto(int $maxBytes): ?Crypto
    271             {
+   272   607x          $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;
    273
+   274   607x          if (!$frame instanceof Stream) {
+   275   607x              return null;
    276                 }
    277
+   278   607x          $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));
    279
+   280   607x          return new Crypto($frame->offset, $frame->data);
    281             }
    282
+   283   563x      public function cryptoAcked(Crypto $frame): void
    284             {
+   285   563x          $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    286             }
    287
+   288    38x      public function cryptoLost(Crypto $frame): void
    289             {
+   290    38x          $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    291             }
    292
+   293   130x      public function queue(object $frame): void
    294             {
+   295   130x          $key = match (true) {
+   296   130x              $frame instanceof MaxData => 'data',
+   297   126x              $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
+   298   121x              $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
+   299   108x              $frame instanceof PathResponse => 'path',
+   300   105x              $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
+   301   101x              $frame instanceof ResetStream => 'reset ' . $frame->streamId,
+   302    86x              $frame instanceof StopSending => 'stop ' . $frame->streamId,
+   303    33x              default => null,
    304                 };
    305
+   306   130x          if ($key === null) {
+   307    33x              $this->control[] = $frame;
    308                 } else {
+   309   110x              $this->control[$key] = $frame;
    310                 }
    311             }
    312
+   313   621x      public function nextControl(int $room): ?object
    314             {
+   315   621x          foreach ($this->control as $key => $frame) {
+   316   128x              if (\strlen(FrameCodec::encode($frame)) <= $room) {
+   317   128x                  unset($this->control[$key]);
    318
+   319   128x                  return $frame;
    320                     }
    321                 }
    322
+   323   621x          return null;
    324             }
    325
+   326    82x      public function probe(int $count): void
    327             {
+   328    82x          $this->probes = $count;
    329             }
    330
+   331     3x      public function ping(): void
    332             {
+   333     3x          $this->probes = max($this->probes, 1);
    334             }
    335
+   336    98x      public function resendCrypto(): bool
    337             {
+   338    98x          return !$this->discarded && $this->outgoing->lost(0, $this->cryptoSent, false);
    339             }
    340
+   341   485x      private function keys(bool $phase, int $number): ?Keys
    342             {
+   343   485x          if ($phase === $this->phase) {
+   344   485x              return $this->read;
    345                 }
    346
+   347    16x          return $this->previousFor($number) ? $this->previous : $this->next;
    348             }
    349
+   350    16x      private function previousFor(int $number): bool
    351             {
+   352    16x          return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    353             }
    354
+   355   485x      private function opened(Packet $packet, int $keepPreviousUntil): void
    356             {
+   357   485x          if ($packet->keyPhase !== $this->phase) {
+   358    11x              if ($this->previousFor($packet->packetNumber)) {
+   359     5x                  return;
    360                     }
    361
+   362     7x              if (!$this->phaseAcknowledged) {
+   363     1x                  throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
    364                     }
    365
+   366     7x              $this->update();
    367                 }
    368
+   369   485x          if ($this->phaseReceived === null) {
+   370   485x              $this->phaseReceived = $packet->packetNumber;
+   371   485x              $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
    372                 }
    373             }
    374         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
