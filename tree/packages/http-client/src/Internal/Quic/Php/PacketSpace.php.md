[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PacketSpace.php`

# `packages/http-client/src/Internal/Quic/Php/PacketSpace.php`

**100.0%** of lines covered: 101 of 101.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/PacketSpace.php) at `999cced`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     15         use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
     16
     17         /**
     18          * @internal
     19          */
     20         final class PacketSpace
     21         {
     22             public const int MAX_CRYPTO_BUFFER = 65_536;
     23
     24             public const int MAX_PENDING = 8;
     25
     26             public const int AES_GCM_KEY_UPDATE_AFTER = (1 << 23) - (1 << 16);
     27
     28             public const int CHACHA20_KEY_UPDATE_AFTER = (1 << 62) - (1 << 16);
     29
     30             public readonly AckTracker $acks;
     31
     32             public int $probes = 0;
     33
     34             private readonly Reassembly $incoming;
     35
     36             private readonly SendStream $outgoing;
     37
     38             private ?Keys $read = null;
     39
     40             private ?Keys $write = null;
     41
     42             private bool $discarded = false;
     43
     44             private int $nextNumber = 0;
     45
     46             private int $largestReceived = -1;
     47
     48             private int $largestAcked = -1;
     49
     50             private int $cryptoSent = 0;
     51
     52             private int $ackOnly = 0;
     53
     54             private int $elicited = 0;
     55
     56             private bool $phase = false;
     57
     58             private ?Keys $next = null;
     59
     60             private ?Keys $previous = null;
     61
     62             private ?int $previousUntil = null;
     63
     64             private ?int $phaseSent = null;
     65
     66             private ?int $phaseReceived = null;
     67
     68             private bool $phaseAcknowledged = true;
     69
     70             private int $sealed = 0;
     71
     72             /** @var list<string> */
     73             private array $pending = [];
     74
     75             /** @var array<int|string, object> */
     76             private array $control = [];
     77
+    78   159x      public function __construct(public readonly Space $space)
     79             {
+    80   159x          $this->acks = new AckTracker();
+    81   159x          $this->incoming = new Reassembly(self::MAX_CRYPTO_BUFFER, TransportError::CryptoBufferExceeded);
+    82   159x          $this->outgoing = new SendStream(0, Wire::MAX_VARINT, new FlowCredit(Wire::MAX_VARINT));
     83             }
     84
+    85   157x      public function install(Keys $read, Keys $write): void
     86             {
+    87   157x          $this->read = $read;
+    88   157x          $this->write = $write;
+    89   157x          $this->next = $this->space === Space::Application ? $read->next() : null;
     90             }
     91
+    92   156x      public function write(): ?Keys
     93             {
+    94   156x          return $this->write;
     95             }
     96
+    97   148x      public function readable(): bool
     98             {
+    99   148x          return $this->read instanceof Keys;
    100             }
    101
+   102   132x      public function discard(): void
    103             {
+   104   132x          $this->read = null;
+   105   132x          $this->write = null;
+   106   132x          $this->discarded = true;
+   107   132x          $this->pending = [];
+   108   132x          $this->probes = 0;
    109             }
    110
+   111   154x      public function discarded(): bool
    112             {
+   113   154x          return $this->discarded;
    114             }
    115
+   116     8x      public function buffer(string $packet): bool
    117             {
+   118     8x          if (\count($this->pending) >= self::MAX_PENDING) {
+   119     2x              return false;
    120                 }
    121
+   122     8x          $this->pending[] = $packet;
    123
+   124     8x          return true;
    125             }
    126
    127             /** @return list<string> */
+   128   138x      public function ready(): array
    129             {
+   130   138x          if (!$this->read instanceof Keys) {
+   131   114x              return [];
    132                 }
    133
+   134   134x          $pending = $this->pending;
+   135   134x          $this->pending = [];
    136
+   137   134x          return $pending;
    138             }
    139
+   140   148x      public function open(string $packet, int $dcidLength, int $keepPreviousUntil): ?Packet
    141             {
+   142   148x          $opened = $this->read instanceof Keys ? Packets::open($packet, $this->read, $this->largestReceived, $dcidLength, $this->space === Space::Application ? $this->keys(...) : null) : null;
    143
+   144   148x          if ($opened instanceof Packet && $this->space === Space::Application) {
+   145   117x              $this->opened($opened, $keepPreviousUntil);
    146                 }
    147
+   148   148x          return $opened;
    149             }
    150
+   151   156x      public function phase(): bool
    152             {
+   153   156x          return $this->phase;
    154             }
    155
+   156   154x      public function updateDue(?int $after, bool $confirmed): bool
    157             {
+   158   154x          $limit = $after ?? ($this->write?->suite === CipherSuite::ChaCha20Poly1305Sha256 ? self::CHACHA20_KEY_UPDATE_AFTER : self::AES_GCM_KEY_UPDATE_AFTER);
    159
+   160   154x          return $confirmed && $this->sealed >= $limit && $this->phaseSent !== null && $this->largestAcked >= $this->phaseSent;
    161             }
    162
+   163     9x      public function update(): void
    164             {
+   165     9x          $this->previous = $this->read;
+   166     9x          $this->read = $this->next;
+   167     9x          $this->next = $this->read?->next();
+   168     9x          $this->write = $this->write?->next();
+   169     9x          $this->phase = !$this->phase;
+   170     9x          $this->previousUntil = null;
+   171     9x          $this->phaseSent = null;
+   172     9x          $this->phaseReceived = null;
+   173     9x          $this->phaseAcknowledged = false;
+   174     9x          $this->sealed = 0;
    175             }
    176
+   177   152x      public function keyDiscard(): ?int
    178             {
+   179   152x          return $this->previousUntil;
    180             }
    181
+   182   152x      public function discardPrevious(int $now): void
    183             {
+   184   152x          if ($this->previousUntil !== null && $now >= $this->previousUntil) {
+   185     3x              $this->previous = null;
+   186     3x              $this->previousUntil = null;
    187                 }
    188             }
    189
+   190   133x      public function ackSent(Ack $ack): void
    191             {
+   192   133x          $this->acks->sent();
+   193   133x          $this->phaseAcknowledged = $this->phaseAcknowledged || ($this->phaseReceived !== null && $ack->largest >= $this->phaseReceived);
    194             }
    195
+   196   146x      public function accept(Packet $packet, bool $ackEliciting, int $now): bool
    197             {
+   198   146x          if (!$this->acks->received($packet->packetNumber, $ackEliciting, $now)) {
+   199     7x              return false;
    200                 }
    201
+   202   146x          $this->largestReceived = max($this->largestReceived, $packet->packetNumber);
    203
+   204   146x          return true;
    205             }
    206
+   207   156x      public function nextNumber(): int
    208             {
+   209   156x          return $this->nextNumber++;
    210             }
    211
+   212   156x      public function recordSent(int $number, bool $ackEliciting): void
    213             {
+   214   156x          $this->ackOnly = $ackEliciting ? 0 : $this->ackOnly + 1;
+   215   156x          $this->elicited += $ackEliciting ? 1 : 0;
+   216   156x          $this->phaseSent ??= $number;
+   217   156x          ++$this->sealed;
    218             }
    219
+   220   154x      public function elicited(): int
    221             {
+   222   154x          return $this->elicited;
    223             }
    224
+   225   105x      public function ackOnly(): int
    226             {
+   227   105x          return $this->ackOnly;
    228             }
    229
+   230   154x      public function sentAny(): bool
    231             {
+   232   154x          return $this->nextNumber > 0;
    233             }
    234
+   235   145x      public function peerAcked(int $largest): void
    236             {
+   237   145x          $this->largestAcked = max($this->largestAcked, $largest);
    238             }
    239
+   240   156x      public function largestAcked(): int
    241             {
+   242   156x          return $this->largestAcked;
    243             }
    244
+   245   147x      public function receiveCrypto(Crypto $frame): string
    246             {
+   247   147x          $this->incoming->add($frame->offset, $frame->data);
    248
+   249   147x          return $this->incoming->read();
    250             }
    251
+   252   156x      public function sendCrypto(string $bytes): void
    253             {
+   254   156x          $this->outgoing->write($bytes, false);
    255             }
    256
+   257   155x      public function nextCrypto(int $maxBytes): ?Crypto
    258             {
+   259   155x          $frame = $maxBytes > 0 ? $this->outgoing->next($maxBytes) : null;
    260
+   261   155x          if (!$frame instanceof Stream) {
+   262   155x              return null;
    263                 }
    264
+   265   155x          $this->cryptoSent = max($this->cryptoSent, $frame->offset + \strlen($frame->data));
    266
+   267   155x          return new Crypto($frame->offset, $frame->data);
    268             }
    269
+   270   145x      public function cryptoAcked(Crypto $frame): void
    271             {
+   272   145x          $this->outgoing->acked($frame->offset, \strlen($frame->data), false);
    273             }
    274
+   275     9x      public function cryptoLost(Crypto $frame): void
    276             {
+   277     9x          $this->outgoing->lost($frame->offset, \strlen($frame->data), false);
    278             }
    279
+   280    36x      public function queue(object $frame): void
    281             {
+   282    36x          $key = match (true) {
+   283    36x              $frame instanceof MaxData => 'data',
+   284    34x              $frame instanceof MaxStreams => $frame->bidi ? 'bidi' : 'uni',
+   285    32x              $frame instanceof MaxStreamData => 'stream ' . $frame->streamId,
+   286    26x              $frame instanceof PathResponse => 'path',
+   287    23x              $frame instanceof RetireConnectionId => 'retire ' . $frame->sequence,
+   288    19x              default => null,
    289                 };
    290
+   291    36x          if ($key === null) {
+   292    19x              $this->control[] = $frame;
    293                 } else {
+   294    17x              $this->control[$key] = $frame;
    295                 }
    296             }
    297
+   298   156x      public function nextControl(int $room): ?object
    299             {
+   300   156x          foreach ($this->control as $key => $frame) {
+   301    36x              if (\strlen(FrameCodec::encode($frame)) <= $room) {
+   302    36x                  unset($this->control[$key]);
    303
+   304    36x                  return $frame;
    305                     }
    306                 }
    307
+   308   156x          return null;
    309             }
    310
+   311    29x      public function probe(int $count): void
    312             {
+   313    29x          $this->probes = $count;
+   314    29x          $this->resendCrypto();
    315             }
    316
+   317    34x      public function resendCrypto(): void
    318             {
+   319    34x          $this->outgoing->lost(0, $this->cryptoSent, false);
    320             }
    321
+   322   117x      private function keys(bool $phase, int $number): ?Keys
    323             {
+   324   117x          if ($phase === $this->phase) {
+   325   117x              return $this->read;
    326                 }
    327
+   328    12x          return $this->previousFor($number) ? $this->previous : $this->next;
    329             }
    330
+   331    12x      private function previousFor(int $number): bool
    332             {
+   333    12x          return $this->previous instanceof Keys && ($this->phaseReceived === null || $number < $this->phaseReceived);
    334             }
    335
+   336   117x      private function opened(Packet $packet, int $keepPreviousUntil): void
    337             {
+   338   117x          if ($packet->keyPhase !== $this->phase) {
+   339     9x              if ($this->previousFor($packet->packetNumber)) {
+   340     3x                  return;
    341                     }
    342
+   343     7x              if (!$this->phaseAcknowledged) {
+   344     1x                  throw new ProtocolError(TransportError::KeyUpdateError, 'The server updated its keys again before this client acknowledged a packet protected with the keys of its previous update (RFC 9001 section 6.2).');
    345                     }
    346
+   347     7x              $this->update();
    348                 }
    349
+   350   117x          if ($this->phaseReceived === null) {
+   351   117x              $this->phaseReceived = $packet->packetNumber;
+   352   117x              $this->previousUntil = $this->previous instanceof Keys ? $keepPreviousUntil : null;
    353                 }
    354             }
    355         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
