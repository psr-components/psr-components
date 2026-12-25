[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `PeerStreams.php`

# `packages/http-client/src/Internal/Http3/PeerStreams.php`

**100.0%** of lines covered: 56 of 56.

[View on GitHub](https://github.com/psr-components/psr-components/blob/6c618952a4ea398a32f6e4a07089384ab1caec5e/packages/http-client/src/Internal/Http3/PeerStreams.php) at `6c61895`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | added | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http3;
      6
      7         use PsrComponents\Http\Client\Internal\Http3\Qpack\DecoderInstructions;
      8         use PsrComponents\Http\Client\Internal\Http3\Qpack\EncoderInstructions;
      9         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     10         use PsrComponents\Http\Client\Internal\Quic\VarInt;
     11
     12         /**
     13          * @internal
     14          */
     15         final class PeerStreams
     16         {
     17             public const int CONTROL = 0x00;
     18
     19             public const int PUSH = 0x01;
     20
     21             public const int ENCODER = 0x02;
     22
     23             public const int DECODER = 0x03;
     24
     25             public const int MAX_CONTROL_FRAME = 4_096;
     26
     27             private const array NAMES = [self::CONTROL => 'control', self::ENCODER => 'QPACK encoder', self::DECODER => 'QPACK decoder'];
     28
     29             /** @var array<int, string> */
     30             private array $untyped = [];
     31
     32             /** @var array<int, int> */
     33             private array $critical = [];
     34
     35             private ?string $head = '';
     36
     37             private bool $settled = false;
     38
     39             private ?int $goaway = null;
     40
     41             public private(set) ?int $maxFieldSection = null;
     42
     43             private readonly FrameReader $frames;
     44
     45             private readonly EncoderInstructions $encoder;
     46
     47             private readonly DecoderInstructions $decoder;
     48
+    49   245x      public function __construct(private readonly QuicConnection $quic)
     50             {
+    51   245x          $this->frames = new FrameReader(self::MAX_CONTROL_FRAME);
+    52   245x          $this->encoder = new EncoderInstructions();
+    53   245x          $this->decoder = new DecoderInstructions();
     54             }
     55
+    56   244x      public function goaway(): ?int
     57             {
+    58   244x          return $this->goaway;
     59             }
     60
+    61   244x      public function read(): void
     62             {
+    63   244x          foreach ($this->quic->incoming() as $id) {
+    64   229x              $this->untyped[$id] = '';
     65                 }
     66
+    67   244x          foreach ($this->untyped as $id => $buffer) {
+    68   229x              $this->untyped[$id] = $buffer .= $this->quic->read($id);
+    69   229x              $offset = 0;
+    70   229x              $type = VarInt::read($buffer, $offset);
     71
+    72   229x              if ($type !== null || $this->quic->finished($id)) {
+    73   229x                  unset($this->untyped[$id]);
     74                     }
     75
+    76   229x              if ($type !== null) {
+    77   229x                  $this->typed($id, $type, substr($buffer, $offset));
     78                     }
     79                 }
     80
+    81   244x          foreach ($this->critical as $id => $type) {
+    82   211x              $closed = $this->quic->resetReceived($id) !== null;
+    83   211x              $this->deliver($type, $this->quic->read($id));
     84
+    85   211x              if ($closed || $this->quic->finished($id)) {
+    86     2x                  throw new ProtocolError(ErrorCode::ClosedCriticalStream, sprintf('the server closed its %s stream, which must stay open as long as the connection', self::NAMES[$type]));
     87                     }
     88                 }
     89             }
     90
+    91   229x      private function typed(int $id, int $type, string $bytes): void
     92             {
+    93   229x          if ($type === self::PUSH) {
+    94     1x              throw new ProtocolError(ErrorCode::IdError, 'the server opened a push stream, though this client allowed no pushes');
     95                 }
     96
+    97   229x          if (!isset(self::NAMES[$type])) {
+    98     2x              $this->quic->stop($id, ErrorCode::StreamCreationError->value);
     99
+   100     2x              return;
    101                 }
    102
+   103   229x          if (in_array($type, $this->critical, true)) {
+   104     2x              throw new ProtocolError(ErrorCode::StreamCreationError, sprintf('the server opened a second %s stream; HTTP/3 allows one', self::NAMES[$type]));
    105                 }
    106
+   107   229x          $this->critical[$id] = $type;
+   108   229x          $this->deliver($type, $bytes);
    109             }
    110
+   111   229x      private function deliver(int $type, string $bytes): void
    112             {
    113                 match ($type) {
+   114   229x              self::CONTROL => $this->control($bytes),
+   115     3x              self::ENCODER => $this->encoder->feed($bytes),
+   116     3x              default => $this->decoder->feed($bytes),
    117                 };
    118             }
    119
+   120   229x      private function control(string $bytes): void
    121             {
+   122   229x          if ($this->head !== null) {
+   123   229x              $bytes = $this->head .= $bytes;
+   124   229x              $offset = 0;
+   125   229x              $type = VarInt::read($bytes, $offset);
    126
+   127   229x              if ($type === null) {
+   128     2x                  return;
    129                     }
    130
+   131   229x              if ($type !== FrameType::SETTINGS) {
+   132     6x                  throw new ProtocolError(ErrorCode::MissingSettings, sprintf('the server began its control stream with frame type 0x%x instead of SETTINGS', $type));
    133                     }
    134
+   135   223x              $this->head = null;
    136                 }
    137
+   138   223x          $this->frames->push($bytes);
    139
+   140   223x          while (($frame = $this->frames->next()) instanceof Frame) {
+   141   222x              $this->frame($frame);
    142                 }
    143             }
    144
+   145   222x      private function frame(Frame $frame): void
    146             {
+   147   222x          if (!$this->settled) {
+   148   222x              $this->maxFieldSection = Frames::parseSettings($frame->payload)[Setting::MAX_FIELD_SECTION_SIZE] ?? null;
+   149   221x              $this->settled = true;
    150
+   151   221x              return;
    152                 }
    153
+   154    11x          match ($frame->type) {
+   155     7x              FrameType::GOAWAY => $this->goingAway(Frames::parseGoaway($frame->payload)),
+   156     1x              FrameType::CANCEL_PUSH => throw new ProtocolError(ErrorCode::IdError, 'the server sent CANCEL_PUSH, though this client allowed no pushes'),
+   157     3x              default => throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on its control stream, where HTTP/3 forbids it', $frame->type)),
    158                 };
    159             }
    160
+   161     7x      private function goingAway(int $id): void
    162             {
+   163     7x          if ($id % 4 !== 0) {
+   164     1x              throw new ProtocolError(ErrorCode::IdError, sprintf('the server sent GOAWAY with stream ID %d, which is not a client-initiated bidirectional stream', $id));
    165                 }
    166
+   167     6x          if ($this->goaway !== null && $id > $this->goaway) {
+   168     1x              throw new ProtocolError(ErrorCode::IdError, sprintf('the server raised its GOAWAY stream ID from %d to %d; it may only lower it', $this->goaway, $id));
    169                 }
    170
+   171     6x          $this->goaway = $id;
    172             }
    173         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
