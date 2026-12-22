[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PacketSpace.php`

# `packages/http-client/src/Internal/Quic/Php/PacketSpace.php`

**100.0%** of lines covered: 102 of 102.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/PacketSpace.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     13         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
     14         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
     15         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     16         use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
     17
     18         /**
     19          * @internal
     20          */
     21         final class PacketSpace
     22         {
     23             public const int MAX_CRYPTO_BUFFER = 65_536;
     24
     25             public const int MAX_PENDING = 8;
     26
     27             public const int AES_GCM_KEY_UPDATE_AFTER = (1 << 23) - (1 << 16);
     28
     29             public const int CHACHA20_KEY_UPDATE_AFTER = (1 << 62) - (1 << 16);
     30
     31             public readonly AckTracker $acks;
     32
     33             public int $probes = 0;
     34
     35             private readonly Reassembly $incoming;
     36
     37             private readonly SendStream $outgoing;
     38
     39             private ?Keys $read = null;
     40
     41             private ?Keys $write = null;
     42
     43             private bool $discarded = false;
     44
     45             private int $nextNumber = 0;
     46
     47             private int $largestReceived = -1;
     48
     49             private int $largestAcked = -1;
     50
     51             private int $cryptoSent = 0;
     52
     53             private int $ackOnly = 0;
     54
     55             private int $elicited = 0;
     56
     57             private bool $phase = false;
     58
     59             private ?Keys $next = null;
     60
     61             private ?Keys $previous = null;
     62
     63             private ?int $previousUntil = null;
     64
     65             private ?int $phaseSent = null;
     66
     67             private ?int $phaseReceived = null;
     68
     69             private bool $phaseAcknowledged = true;
     70
     71             private int $sealed = 0;
     72
     73             /** @var list<string> */
     74             private array $pending = [];
     75
     76             /** @var array<int|string, object> */
     77             private array $control = [];
     78
+    79   451x      public function __construct(public readonly Space $space)
     80             {
+    81   451x          $this->acks = new AckTracker();
+    82   451x          $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
+    83   451x          $this->outgoing = new SendStream(0, VarInt::MAX, new FlowCredit(VarInt::MAX));
     84             }
     85
+    86   449x      public function install(Keys $read, Keys $write): void
     87             {
+    88   449x          $this->read = $read;
+    89   449x          $this->write = $write;
+    90   449x          $this->next = $this->space === Space::Application ? $read->next() : null;
     91             }
     92
+    93   448x      public function write(): ?Keys
     94             {
+    95   448x          return $this->write;
     96             }
     97
+    98   418x      public function readable(): bool
     99             {
+   100   418x          return $this->read instanceof Keys;
    101             }
    102
+   103   393x      public function discard(): void
    104             {
+   105   393x          $this->read = null;
+   106   393x          $this->write = null;
+   107   393x          $this->discarded = true;
+   108   393x          $this->pending = [];
+   109   393x          $this->probes = 0;
    110             }
    111
+   112   446x      public function discarded(): bool
    113             {
+   114   446x          return $this->discarded;
    115             }
    116
+   117     8x      public function buffer(string $packet): bool
    118             {
+   119     8x          if (\count($this->pending) >= self::MAX_PENDING) {
+   120     2x              return false;
    121                 }
    122
+   123     8x          $this->pending[] = $packet;
    124
+   125     8x          return true;
    126             }
    127
    128             /** @return list<string> */
+   129   403x      public function ready(): array
    130             {
+   131   403x          if (!$this->read instanceof Keys) {
+   132   364x              return [];
    133                 }
    134
+   135   396x          $pending = $this->pending;
+   136   396x          $this->pending = [];
    137
+   138   396x          return $pending;
    139             }
    140
+   141   418x      public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    142             {
+   143   418x          $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;
    144
+   145   418x          if ($opened instanceof Packet && $this->space === Space::Application) {
+   146   363x              $this->opened($opened, $keepPreviousUntil);
    147                 }
    148
+   149   418x          return $opened;
    150             }
    151
+   152   448x      public function phase(): bool
    153             {
+   154   448x          return $this->phase;
    155             }
    156
+   157   446x      public function updateDue(?int $after, bool $confirmed): bool
    158             {
+   159   446x          $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);
    160
+   161   446x          return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
    162             }
    163
+   164     9x      public function update(): void
    165             {
+   166     9x          $this->previous = $this->read;
+   167     9x          $this->read = $this->next;
+   168     9x          $this->next = $this->read?->next();
+   169     9x          $this->write = $this->write?->next();
+   170     9x          $this->phase = !$this->phase;
+   171     9x          $this->previousUntil = null;
+   172     9x          $this->phaseSent = null;
+   173     9x          $this->phaseReceived = null;
+   174     9x          $this->phaseAcknowledged = false;
+   175     9x          $this->sealed = 0;
    176             }
    177
+   178   431x      public function keyDiscard(): ?int
    179             {
+   180   431x          return $this->previousUntil;
    181             }
    182
+   183   426x      public function discardPrevious(int $now): void
    184             {
+   185   426x          if ($this->previousUntil !== null && $now >= $this->previousUntil) {
+   186     3x              $this->previous = null;
+   187     3x              $this->previousUntil = null;
    188                 }
    189             }
    190
+   191   394x      public function ackSent(Ack $ack): void
    192             {
+   193   394x          $this->acks->sent();
+   194   394x          $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    195             }
    196
+   197   416x      public function accept(Packet $packet, bool $ackEliciting, int $now): bool
    198             {
+   199   416x          if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now)) {
+   200     7x              return false;
    201                 }
    202
+   203   416x          $this->largestReceived = max($this->largestReceived, $packet->packetNumber);
    204
+   205   416x          return true;
    206             }
    207
+   208   448x      public function nextNumber(): int
    209             {
+   210   448x          return $this->nextNumber++;
    211             }
    212
+   213   448x      public function recordSent(int $number, bool $ackEliciting): void
    214             {
+   215   448x          $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
+   216   448x          $this->elicited += $ackEliciting ? 1 : 0;
+   217   448x          $this->phaseSent ??= $number;
+   218   448x          ++$this->sealed;
    219             }
    220
+   221   446x      public function elicited(): int
    222             {
+   223   446x          return $this->elicited;
    224             }
    225
+   226   324x      public function ackOnly(): int
    227             {
+   228   324x          return $this->ackOnly;
    229             }
    230
+   231   446x      public function sentAny(): bool
    232             {
+   233   446x          return $this->nextNumber > 0;
    234             }
    235
+   236   415x      public function peerAcked(int $largest): void
    237             {
+   238   415x          $this->largestAcked = max($this->largestAcked, $largest);
    239             }
    240
+   241   448x      public function largestAcked(): int
    242             {
+   243   448x          return $this->largestAcked;
    244             }
    245
+   246   417x      public function receiveCrypto(Crypto $frame): string
    247             {
+   248   417x          $this->incoming->add($frame->offset, $frame->data);
    249
+   250   417x          return $this->incoming->read();
    251             }
    252
+   253   448x      public function sendCrypto(string $bytes): void
    254             {
+   255   448x          $this->outgoing->write($bytes, false);
    256             }
    257
+   258   447x      public function nextCrypto(int $maxBytes): ?Crypto
    259             {
+   260   447x          $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;
    261
+   262   447x          if (!$frame instanceof Stream) {
+   263   447x              return null;
    264                 }
    265
+   266   447x          $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));
    267
+   268   447x          return new Crypto($frame->offset, $frame->data);
    269             }
    270
+   271   415x      public function cryptoAcked(Crypto $frame): void
    272             {
+   273   415x          $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    274             }
    275
+   276    14x      public function cryptoLost(Crypto $frame): void
    277             {
+   278    14x          $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    279             }
    280
+   281    80x      public function queue(object $frame): void
    282             {
+   283    80x          $key = match (true) {
+   284    80x              $frame instanceof MaxData => 'data',
+   285    78x              $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
+   286    76x              $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
+   287    70x              $frame instanceof PathResponse => 'path',
+   288    67x              $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
+   289    63x              default => null,
    290                 };
    291
+   292    80x          if ($key === null) {
+   293    63x              $this->control[] = $frame;
    294                 } else {
+   295    18x              $this->control[$key] = $frame;
    296                 }
    297             }
    298
+   299   448x      public function nextControl(int $room): ?object
    300             {
+   301   448x          foreach ($this->control as $key => $frame) {
+   302    80x              if (\strlen(FrameCodec::encode($frame)) <= $room) {
+   303    80x                  unset($this->control[$key]);
    304
+   305    80x                  return $frame;
    306                     }
    307                 }
    308
+   309   448x          return null;
    310             }
    311
+   312    43x      public function probe(int $count): void
    313             {
+   314    43x          $this->probes = $count;
+   315    43x          $this->resendCrypto();
    316             }
    317
+   318     1x      public function ping(): void
    319             {
+   320     1x          $this->probes = max($this->probes, 1);
    321             }
    322
+   323    49x      public function resendCrypto(): void
    324             {
+   325    49x          $this->outgoing->lost(0, $this->cryptoSent, false);
    326             }
    327
+   328   363x      private function keys(bool $phase, int $number): ?Keys
    329             {
+   330   363x          if ($phase === $this->phase) {
+   331   363x              return $this->read;
    332                 }
    333
+   334    12x          return $this->previousFor($number) ? $this->previous : $this->next;
    335             }
    336
+   337    12x      private function previousFor(int $number): bool
    338             {
+   339    12x          return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    340             }
    341
+   342   363x      private function opened(Packet $packet, int $keepPreviousUntil): void
    343             {
+   344   363x          if ($packet->keyPhase !== $this->phase) {
+   345     9x              if ($this->previousFor($packet->packetNumber)) {
+   346     3x                  return;
    347                     }
    348
+   349     7x              if (!$this->phaseAcknowledged) {
+   350     1x                  throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
    351                     }
    352
+   353     7x              $this->update();
    354                 }
    355
+   356   363x          if ($this->phaseReceived === null) {
+   357   363x              $this->phaseReceived = $packet->packetNumber;
+   358   363x              $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
    359                 }
    360             }
    361         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
