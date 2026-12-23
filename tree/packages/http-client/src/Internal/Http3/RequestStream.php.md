[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `RequestStream.php`

# `packages/http-client/src/Internal/Http3/RequestStream.php`

**100.0%** of lines covered: 61 of 61.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Http3/RequestStream.php) at `76e303a`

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
      7         use Closure;
      8         use LogicException;
      9         use PsrComponents\Http\Client\Internal\BodySink;
     10         use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
     11         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     12         use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
     13         use Throwable;
     14
     15         /**
     16          * @internal
     17          */
     18         final class RequestStream
     19         {
     20             public const int MAX_HEADERS = 65_536;
     21
     22             public private(set) int $id = -1;
     23
     24             public private(set) int $written = 0;
     25
     26             public private(set) bool $stopped = false;
     27
     28             public private(set) bool $sendClosed = false;
     29
     30             public private(set) bool $ended = false;
     31
     32             public private(set) ?Throwable $error = null;
     33
     34             private int $status = 0;
     35
     36             /** @var list<array{string, string}> */
     37             private array $fields = [];
     38
     39             private ?BodySink $sink = null;
     40
     41             private ?int $expected = null;
     42
     43             private int $received = 0;
     44
     45             private bool $trailed = false;
     46
     47             private readonly FrameReader $frames;
     48
     49             /** @param Closure(int, list<array{string, string}>): BodySink $sinkFor */
+    50   237x      public function __construct(private readonly bool $head, private readonly Closure $sinkFor, private readonly Decoder $decoder)
     51             {
+    52   237x          $this->frames = new FrameReader(self::MAX_HEADERS);
     53             }
     54
+    55   237x      public function opened(int $id): void
     56             {
+    57   237x          $this->id = $id;
     58             }
     59
+    60   237x      public function wrote(int $bytes): void
     61             {
+    62   237x          $this->written += $bytes;
     63             }
     64
+    65   236x      public function closeSending(): void
     66             {
+    67   236x          $this->sendClosed = true;
     68             }
     69
+    70     6x      public function stoppedByServer(): void
     71             {
+    72     6x          $this->stopped = true;
     73             }
     74
+    75    74x      public function fail(Throwable $error): void
     76             {
+    77    74x          $this->error = $error;
     78             }
     79
+    80    16x      public function answered(): bool
     81             {
+    82    16x          return $this->status !== 0;
     83             }
     84
+    85   237x      public function open(): bool
     86             {
+    87   237x          return !$this->ended && !$this->error instanceof Throwable;
     88             }
     89
+    90   237x      public function uploading(): bool
     91             {
+    92   237x          return $this->open() && !$this->stopped;
     93             }
     94
+    95   237x      public function receive(string $bytes, bool $fin): ?ErrorCode
     96             {
+    97   237x          $this->frames->push($bytes);
     98
     99                 try {
+   100   237x              while ($this->open() && ($frame = $this->frames->next()) instanceof Frame) {
+   101   202x                  $this->frame($frame);
    102                     }
    103
+   104   237x              if ($fin && $this->open()) {
+   105   237x                  $this->finish();
    106                     }
+   107    28x          } catch (Malformed $error) {
+   108    19x              $this->fail($error);
    109
+   110    19x              return ErrorCode::MessageError;
    111                 }
    112
+   113   237x          return $this->error instanceof Throwable ? ErrorCode::RequestCancelled : null;
    114             }
    115
    116             /** @return array{int, list<array{string, string}>, BodySink} */
+   117   230x      public function result(): array
    118             {
+   119   230x          if ($this->error instanceof Throwable) {
+   120    80x              throw $this->error;
    121                 }
    122
+   123   183x          return [$this->status, $this->fields, $this->sink ?? throw new LogicException('The response has no body yet.')];
    124             }
    125
+   126   202x      private function frame(Frame $frame): void
    127             {
+   128   202x          if ($this->trailed) {
+   129     1x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d after the trailers, which end the response', $frame->type, $this->id));
    130                 }
    131
+   132   202x          match ($frame->type) {
+   133   200x              FrameType::HEADERS => $this->headers($frame->payload),
+   134   152x              FrameType::DATA => $this->data($frame->payload),
+   135     1x              FrameType::PUSH_PROMISE => throw new ProtocolError(ErrorCode::IdError, sprintf('the server sent PUSH_PROMISE on request stream %d, though this client allowed no pushes', $this->id)),
+   136     2x              default => throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d, where HTTP/3 forbids it', $frame->type, $this->id)),
    137                 };
    138             }
    139
+   140   200x      private function headers(string $section): void
    141             {
+   142   200x          $fields = $this->decoder->decode($section) ?? throw new Malformed(sprintf('the response field section is larger than %d bytes or %d lines', $this->decoder->maxSize, $this->decoder->maxLines));
    143
+   144   198x          if ($this->status !== 0) {
+   145     3x              ResponseFields::trailers($fields);
+   146     2x              $this->trailed = true;
    147
+   148     2x              return;
    149                 }
    150
+   151   198x          [$status, $headers] = ResponseFields::check($fields);
    152
+   153   196x          if ($status < 200) {
+   154     4x              return;
    155                 }
    156
+   157   194x          $this->status = $status;
+   158   194x          $this->fields = $headers;
+   159   194x          $this->expected = ResponseFields::contentLength($headers);
    160
    161                 try {
+   162   194x              $this->sink = ($this->sinkFor)($status, $headers);
+   163     3x          } catch (Malformed $error) {
+   164     3x              $this->error = $error;
    165                 }
    166             }
    167
+   168   152x      private function data(string $bytes): void
    169             {
+   170   152x          if (!$this->sink instanceof BodySink) {
+   171     1x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent DATA on request stream %d before the response headers', $this->id));
    172                 }
    173
+   174   151x          $this->received += strlen($bytes);
    175
+   176   151x          if ($this->bodiless()) {
+   177     3x              throw new Malformed(sprintf('the server sent DATA with %s, which has no body', $this->head ? 'the response to HEAD' : sprintf('a %d response', $this->status)));
    178                 }
    179
+   180   151x          if ($this->expected !== null && $this->received > $this->expected) {
+   181     1x              throw $this->mismatch();
    182                 }
    183
    184                 try {
+   185   151x              $this->sink->push($bytes);
+   186     3x          } catch (Malformed $error) {
+   187     3x              $this->error = $error;
    188                 }
    189             }
    190
+   191   186x      private function finish(): void
    192             {
+   193   186x          if ($this->frames->midFrame()) {
+   194     1x              throw new Malformed('the response stream ended in the middle of a frame');
    195                 }
    196
+   197   186x          if ($this->status === 0) {
+   198     1x              throw new Malformed('the response stream ended before the final response headers');
    199                 }
    200
+   201   186x          if (!$this->bodiless() && $this->expected !== null && $this->expected !== $this->received) {
+   202     4x              throw $this->mismatch();
    203                 }
    204
+   205   183x          $this->ended = true;
    206             }
    207
+   208   190x      private function bodiless(): bool
    209             {
+   210   190x          return $this->head || $this->status === 204 || $this->status === 304;
    211             }
    212
+   213     5x      private function mismatch(): Malformed
    214             {
+   215     5x          return new Malformed(sprintf('the response body has %s%d bytes, not the %d its Content-Length declares', $this->received > (int) $this->expected ? 'at least ' : '', $this->received, (int) $this->expected));
    216             }
    217         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
