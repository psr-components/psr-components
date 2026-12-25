[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PacketSpace.php`

# `packages/http-client/src/Internal/Quic/Php/PacketSpace.php`

**100.0%** of lines covered: 104 of 104.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2e4609a58424950c989b516974082310dd1314fc/packages/http-client/src/Internal/Quic/Php/PacketSpace.php) at `2e4609a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    81   581x      public function __construct(public readonly Space $space)
     82             {
+    83   581x          $this->acks = new AckTracker();
+    84   581x          $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
+    85   581x          $this->outgoing = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
     86             }
     87
+    88   567x      public function install(Keys $read, Keys $write): void
     89             {
+    90   567x          $this->read = $read;
+    91   567x          $this->write = $write;
+    92   567x          $this->next = $this->space === Space::Application ? $read->next() : null;
     93             }
     94
+    95   566x      public function write(): ?Keys
     96             {
+    97   566x          return $this->write;
     98             }
     99
+   100   524x      public function readable(): bool
    101             {
+   102   524x          return $this->read instanceof Keys;
    103             }
    104
+   105   492x      public function discard(): void
    106             {
+   107   492x          $this->read = null;
+   108   492x          $this->write = null;
+   109   492x          $this->discarded = true;
+   110   492x          $this->pending = [];
+   111   492x          $this->probes = 0;
    112             }
    113
+   114   564x      public function discarded(): bool
    115             {
+   116   564x          return $this->discarded;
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
+   131   510x      public function ready(): array
    132             {
+   133   510x          if (!$this->read instanceof Keys) {
+   134   459x              return [];
    135                 }
    136
+   137   495x          $pending = $this->pending;
+   138   495x          $this->pending = [];
    139
+   140   495x          return $pending;
    141             }
    142
+   143   524x      public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    144             {
+   145   524x          $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;
    146
+   147   524x          if ($opened instanceof Packet && $this->space === Space::Application) {
+   148   453x              $this->opened($opened, $keepPreviousUntil);
    149                 }
    150
+   151   524x          return $opened;
    152             }
    153
+   154   566x      public function phase(): bool
    155             {
+   156   566x          return $this->phase;
    157             }
    158
+   159   564x      public function updateDue(?int $after, bool $confirmed): bool
    160             {
+   161   564x          $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);
    162
+   163   564x          return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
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
+   180   540x      public function keyDiscard(): ?int
    181             {
+   182   540x          return $this->previousUntil;
    183             }
    184
+   185   544x      public function discardPrevious(int $now): void
    186             {
+   187   544x          if ($this->previousUntil !== null && $now >= $this->previousUntil) {
+   188     3x              $this->previous = null;
+   189     3x              $this->previousUntil = null;
    190                 }
    191             }
    192
+   193   496x      public function ackSent(Ack $ack): void
    194             {
+   195   496x          $this->acks->sent();
+   196   496x          $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    197             }
    198
+   199   522x      public function accept(Packet $packet, bool $ackEliciting, int $now): bool
    200             {
+   201   522x          if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now)) {
+   202     7x              return false;
    203                 }
    204
+   205   522x          $this->largestReceived = max($this->largestReceived, $packet->packetNumber);
    206
+   207   522x          return true;
    208             }
    209
+   210   566x      public function nextNumber(): int
    211             {
+   212   566x          return $this->nextNumber++;
    213             }
    214
+   215   566x      public function recordSent(int $number, bool $ackEliciting): void
    216             {
+   217   566x          $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
+   218   566x          $this->elicited += $ackEliciting ? 1 : 0;
+   219   566x          $this->phaseSent ??= $number;
+   220   566x          ++$this->sealed;
    221             }
    222
+   223   564x      public function elicited(): int
    224             {
+   225   564x          return $this->elicited;
    226             }
    227
+   228   408x      public function ackOnly(): int
    229             {
+   230   408x          return $this->ackOnly;
    231             }
    232
+   233   564x      public function sentAny(): bool
    234             {
+   235   564x          return $this->nextNumber > 0;
    236             }
    237
+   238   521x      public function peerAcked(int $largest): void
    239             {
+   240   521x          $this->largestAcked = max($this->largestAcked, $largest);
    241             }
    242
+   243   566x      public function largestAcked(): int
    244             {
+   245   566x          return $this->largestAcked;
    246             }
    247
+   248   514x      public function repeated(Crypto $frame): bool
    249             {
+   250   514x          return $frame->offset + \strlen($frame->data) <= $this->incoming->readOffset();
    251             }
    252
+   253   522x      public function receiveCrypto(Crypto $frame): string
    254             {
+   255   522x          $this->incoming->add($frame->offset, $frame->data);
    256
+   257   522x          return $this->incoming->read();
    258             }
    259
+   260   566x      public function sendCrypto(string $bytes): void
    261             {
+   262   566x          $this->outgoing->write($bytes, false);
    263             }
    264
+   265   565x      public function nextCrypto(int $maxBytes): ?Crypto
    266             {
+   267   565x          $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;
    268
+   269   565x          if (!$frame instanceof Stream) {
+   270   565x              return null;
    271                 }
    272
+   273   565x          $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));
    274
+   275   565x          return new Crypto($frame->offset, $frame->data);
    276             }
    277
+   278   521x      public function cryptoAcked(Crypto $frame): void
    279             {
+   280   521x          $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    281             }
    282
+   283    35x      public function cryptoLost(Crypto $frame): void
    284             {
+   285    35x          $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    286             }
    287
+   288   124x      public function queue(object $frame): void
    289             {
+   290   124x          $key = match (true) {
+   291   124x              $frame instanceof MaxData => 'data',
+   292   120x              $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
+   293   115x              $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
+   294   101x              $frame instanceof PathResponse => 'path',
+   295    98x              $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
+   296    94x              $frame instanceof ResetStream => 'reset ' . $frame->streamId,
+   297    82x              $frame instanceof StopSending => 'stop ' . $frame->streamId,
+   298    33x              default => null,
    299                 };
    300
+   301   124x          if ($key === null) {
+   302    33x              $this->control[] = $frame;
    303                 } else {
+   304   104x              $this->control[$key] = $frame;
    305                 }
    306             }
    307
+   308   576x      public function nextControl(int $room): ?object
    309             {
+   310   576x          foreach ($this->control as $key => $frame) {
+   311   122x              if (\strlen(FrameCodec::encode($frame)) <= $room) {
+   312   122x                  unset($this->control[$key]);
    313
+   314   122x                  return $frame;
    315                     }
    316                 }
    317
+   318   576x          return null;
    319             }
    320
+   321    72x      public function probe(int $count): void
    322             {
+   323    72x          $this->probes = $count;
    324             }
    325
+   326     2x      public function ping(): void
    327             {
+   328     2x          $this->probes = max($this->probes, 1);
    329             }
    330
+   331    88x      public function resendCrypto(): bool
    332             {
+   333    88x          return !$this->discarded && $this->outgoing->lost(0, $this->cryptoSent, false);
    334             }
    335
+   336   453x      private function keys(bool $phase, int $number): ?Keys
    337             {
+   338   453x          if ($phase === $this->phase) {
+   339   453x              return $this->read;
    340                 }
    341
+   342    14x          return $this->previousFor($number) ? $this->previous : $this->next;
    343             }
    344
+   345    14x      private function previousFor(int $number): bool
    346             {
+   347    14x          return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    348             }
    349
+   350   453x      private function opened(Packet $packet, int $keepPreviousUntil): void
    351             {
+   352   453x          if ($packet->keyPhase !== $this->phase) {
+   353    11x              if ($this->previousFor($packet->packetNumber)) {
+   354     5x                  return;
    355                     }
    356
+   357     7x              if (!$this->phaseAcknowledged) {
+   358     1x                  throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
    359                     }
    360
+   361     7x              $this->update();
    362                 }
    363
+   364   453x          if ($this->phaseReceived === null) {
+   365   453x              $this->phaseReceived = $packet->packetNumber;
+   366   453x              $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
    367                 }
    368             }
    369         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
