[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `RequestStream.php`

# `packages/http-client/src/Internal/Http3/RequestStream.php`

**100.0%** of lines covered: 65 of 65.

[View on GitHub](https://github.com/psr-components/psr-components/blob/393411d837da80d38563b9da83da764e48798f13/packages/http-client/src/Internal/Http3/RequestStream.php) at `393411d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#86 fix\(http-client\): keep numeric field names, and refuse four malformed inputs it accepted](https://github.com/psr-components/psr-components/pull/86) |
| 2026-12-25 | no change | 100.0% | [#84 fix\(http-client\): do not resend a request over HTTP/3 once its response has begun](https://github.com/psr-components/psr-components/pull/84) |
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
     47             private bool $begun = false;
     48
     49             private readonly FrameReader $frames;
     50
     51             /** @param Closure(int, list<array{string, string}>): BodySink $sinkFor */
+    52   278x      public function __construct(private readonly bool $head, private readonly Closure $sinkFor, private readonly Decoder $decoder)
     53             {
+    54   278x          $this->frames = new FrameReader(self::MAX_HEADERS);
     55             }
     56
+    57   278x      public function opened(int $id): void
     58             {
+    59   278x          $this->id = $id;
     60             }
     61
+    62   278x      public function wrote(int $bytes): void
     63             {
+    64   278x          $this->written += $bytes;
     65             }
     66
+    67   277x      public function closeSending(): void
     68             {
+    69   277x          $this->sendClosed = true;
     70             }
     71
+    72    11x      public function stoppedByServer(): void
     73             {
+    74    11x          $this->stopped = true;
     75             }
     76
+    77    89x      public function fail(Throwable $error): void
     78             {
+    79    89x          $this->error = $error;
     80             }
     81
+    82    14x      public function answered(): bool
     83             {
+    84    14x          return $this->status !== 0;
     85             }
     86
+    87    21x      public function begun(): bool
     88             {
+    89    21x          return $this->begun;
     90             }
     91
+    92   278x      public function open(): bool
     93             {
+    94   278x          return !$this->ended && !$this->error instanceof Throwable;
     95             }
     96
+    97   278x      public function uploading(): bool
     98             {
+    99   278x          return $this->open() && !$this->stopped;
    100             }
    101
+   102   278x      public function receive(string $bytes, bool $fin): ?ErrorCode
    103             {
+   104   278x          $this->frames->push($bytes);
+   105   278x          $this->begun = $this->begun || $bytes !== '';
    106
    107                 try {
+   108   278x              while ($this->open() && ($frame = $this->frames->next()) instanceof Frame) {
+   109   237x                  $this->frame($frame);
    110                     }
    111
+   112   278x              if ($fin && $this->open()) {
+   113   278x                  $this->finish();
    114                     }
+   115    31x          } catch (Malformed $error) {
+   116    20x              $this->fail($error);
    117
+   118    20x              return ErrorCode::MessageError;
    119                 }
    120
+   121   278x          return $this->error instanceof Throwable ? ErrorCode::RequestCancelled : null;
    122             }
    123
    124             /** @return array{int, list<array{string, string}>, BodySink} */
+   125   271x      public function result(): array
    126             {
+   127   271x          if ($this->error instanceof Throwable) {
+   128    96x              throw $this->error;
    129                 }
    130
+   131   210x          return [$this->status, $this->fields, $this->sink ?? throw new LogicException('The response has no body yet.')];
    132             }
    133
+   134   237x      private function frame(Frame $frame): void
    135             {
+   136   237x          if ($this->trailed) {
+   137     2x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d after the trailers, which end the response', $frame->type, $this->id));
    138                 }
    139
+   140   237x          match ($frame->type) {
+   141   234x              FrameType::HEADERS => $this->headers($frame->payload),
+   142   183x              FrameType::DATA => $this->data($frame->payload),
+   143     1x              FrameType::PUSH_PROMISE => throw new ProtocolError(ErrorCode::IdError, sprintf('the server sent PUSH_PROMISE on request stream %d, though this client allowed no pushes', $this->id)),
+   144     2x              default => throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d, where HTTP/3 forbids it', $frame->type, $this->id)),
    145                 };
    146             }
    147
+   148   234x      private function headers(string $section): void
    149             {
+   150   234x          $fields = $this->decoder->decode($section) ?? throw new Malformed(sprintf('the response field section is larger than %d bytes or %d lines', $this->decoder->maxSize, $this->decoder->maxLines));
    151
+   152   232x          if ($this->status !== 0) {
+   153     5x              ResponseFields::trailers($fields);
+   154     4x              $this->trailed = true;
    155
+   156     4x              return;
    157                 }
    158
+   159   232x          [$status, $headers] = ResponseFields::check($fields);
    160
+   161   230x          if ($status < 200) {
+   162     5x              return;
    163                 }
    164
+   165   228x          $this->status = $status;
+   166   228x          $this->fields = $headers;
+   167   228x          $this->expected = ResponseFields::contentLength($headers);
    168
    169                 try {
+   170   228x              $this->sink = ($this->sinkFor)($status, $headers);
+   171     4x          } catch (Malformed $error) {
+   172     4x              $this->error = $error;
    173                 }
    174             }
    175
+   176   183x      private function data(string $bytes): void
    177             {
+   178   183x          if (!$this->sink instanceof BodySink) {
+   179     2x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent DATA on request stream %d before the response headers', $this->id));
    180                 }
    181
+   182   181x          if ($bytes === '') {
+   183     3x              return;
    184                 }
    185
+   186   179x          $this->received += strlen($bytes);
    187
+   188   179x          if ($this->bodiless()) {
+   189     4x              throw new Malformed(sprintf('the server sent DATA with %s, which has no body', $this->head ? 'the response to HEAD' : sprintf('a %d response', $this->status)));
    190                 }
    191
+   192   179x          if ($this->expected !== null && $this->received > $this->expected) {
+   193     1x              throw $this->mismatch();
    194                 }
    195
    196                 try {
+   197   179x              $this->sink->push($bytes);
+   198     3x          } catch (Malformed $error) {
+   199     3x              $this->error = $error;
    200                 }
    201             }
    202
+   203   213x      private function finish(): void
    204             {
+   205   213x          if ($this->frames->midFrame()) {
+   206     1x              throw new Malformed('the response stream ended in the middle of a frame');
    207                 }
    208
+   209   213x          if ($this->status === 0) {
+   210     1x              throw new Malformed('the response stream ended before the final response headers');
    211                 }
    212
+   213   213x          if (!$this->bodiless() && $this->expected !== null && $this->expected !== $this->received) {
+   214     4x              throw $this->mismatch();
    215                 }
    216
+   217   210x          $this->ended = true;
    218             }
    219
+   220   223x      private function bodiless(): bool
    221             {
+   222   223x          return $this->head || $this->status === 204 || $this->status === 304;
    223             }
    224
+   225     5x      private function mismatch(): Malformed
    226             {
+   227     5x          return new Malformed(sprintf('the response body has %s%d bytes, not the %d its Content-Length declares', $this->received > (int) $this->expected ? 'at least ' : '', $this->received, (int) $this->expected));
    228             }
    229         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
