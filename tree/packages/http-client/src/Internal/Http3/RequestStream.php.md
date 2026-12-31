[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http3](README.md) / `RequestStream.php`

# `packages/http-client/src/Internal/Http3/RequestStream.php`

**100.0%** of lines covered: 82 of 82.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Http3/RequestStream.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
     10         use PsrComponents\Http\Client\Internal\Decoder as BodyDecoder;
     11         use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
     12         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     13         use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
     14         use PsrComponents\Http\Client\Internal\Io\Budget;
     15         use Throwable;
     16
     17         /**
     18          * @internal
     19          */
     20         final class RequestStream
     21         {
     22             public const int MAX_HEADERS = 65_536;
     23
     24
     25             public private(set) int $id = -1;
     26
     27             public private(set) int $written = 0;
     28
     29             public private(set) bool $stopped = false;
     30
     31             public private(set) bool $sendClosed = false;
     32
     33             public private(set) bool $ended = false;
     34
     35             public private(set) ?Throwable $error = null;
     36
     37             private int $status = 0;
     38
     39             /** @var list<array{string, string}> */
     40             private array $fields = [];
     41
     42             private ?BodySink $sink = null;
     43
     44             private ?int $expected = null;
     45
     46             private int $received = 0;
     47
     48             private bool $trailed = false;
     49
     50             private bool $begun = false;
     51
     52             private readonly FrameReader $frames;
     53
     54             /** @param Closure(int, list<array{string, string}>): BodySink $sinkFor */
+    55   291x      public function __construct(private readonly bool $head, private readonly Closure $sinkFor, private readonly Decoder $decoder)
     56             {
+    57   291x          $this->frames = new FrameReader(self::MAX_HEADERS);
     58             }
     59
+    60   291x      public function opened(int $id): void
     61             {
+    62   291x          $this->id = $id;
     63             }
     64
+    65   291x      public function wrote(int $bytes): void
     66             {
+    67   291x          $this->written += $bytes;
     68             }
     69
+    70   290x      public function closeSending(): void
     71             {
+    72   290x          $this->sendClosed = true;
     73             }
     74
+    75    11x      public function stoppedByServer(): void
     76             {
+    77    11x          $this->stopped = true;
     78             }
     79
+    80    91x      public function fail(Throwable $error): void
     81             {
+    82    91x          $this->error = $error;
     83             }
     84
+    85    16x      public function answered(): bool
     86             {
+    87    16x          return $this->status !== 0;
     88             }
     89
+    90    21x      public function begun(): bool
     91             {
+    92    21x          return $this->begun;
     93             }
     94
+    95   291x      public function open(): bool
     96             {
+    97   291x          return !$this->ended && !$this->error instanceof Throwable;
     98             }
     99
+   100   291x      public function uploading(): bool
    101             {
+   102   291x          return $this->open() && !$this->stopped;
    103             }
    104
    105             /** @param ?Closure(): mixed $pace */
+   106   291x      public function receive(string $bytes, bool $fin, ?Closure $pace = null): ?ErrorCode
    107             {
+   108   291x          $this->frames->push($bytes);
+   109   291x          $this->begun = $this->begun || $bytes !== '';
    110
    111                 try {
+   112   291x              while ($this->open()) {
+   113   291x                  if ($pace instanceof Closure) {
+   114   291x                      $pace();
    115                         }
    116
+   117   291x                  $frame = $this->open() ? $this->frames->next($this->sink?->decodes() === true ? BodyDecoder::SLICE : Budget::BYTES) : null;
    118
+   119   291x                  if (!$frame instanceof Frame) {
+   120   291x                      break;
    121                         }
    122
+   123   248x                  $this->frame($frame);
    124                     }
    125
+   126   291x              if ($fin && $this->open()) {
+   127   291x                  $this->finish();
    128                     }
+   129    35x          } catch (Malformed $error) {
+   130    20x              $this->fail($error);
    131
+   132    20x              return ErrorCode::MessageError;
    133                 }
    134
+   135   291x          return $this->error instanceof Throwable ? ErrorCode::RequestCancelled : null;
    136             }
    137
    138             /** @return array{int, list<array{string, string}>, BodySink} */
+   139   282x      public function result(): array
    140             {
+   141   282x          if ($this->error instanceof Throwable) {
+   142   100x              throw $this->error;
    143                 }
    144
+   145   218x          return [$this->status, $this->fields, $this->sink ?? throw new LogicException('The response has no body yet.')];
    146             }
    147
+   148   248x      private function frame(Frame $frame): void
    149             {
+   150   248x          if ($this->trailed) {
+   151     2x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d after the trailers, which end the response', $frame->type, $this->id));
    152                 }
    153
+   154   248x          match ($frame->type) {
+   155   245x              FrameType::HEADERS => $this->headers($frame->payload),
+   156   193x              FrameType::DATA => $this->data($frame->payload),
+   157     1x              FrameType::PUSH_PROMISE => throw new ProtocolError(ErrorCode::IdError, sprintf('the server sent PUSH_PROMISE on request stream %d, though this client allowed no pushes', $this->id)),
+   158     2x              default => throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d, where HTTP/3 forbids it', $frame->type, $this->id)),
    159                 };
    160             }
    161
+   162   245x      private function headers(string $section): void
    163             {
+   164   245x          $fields = $this->decoder->decode($section) ?? throw new Malformed(sprintf('the response field section is larger than %d bytes or %d lines', $this->decoder->maxSize, $this->decoder->maxLines));
    165
+   166   243x          if ($this->status !== 0) {
+   167     5x              ResponseFields::trailers($fields);
+   168     4x              $this->trailed = true;
    169
+   170     4x              return;
    171                 }
    172
+   173   243x          [$status, $headers] = ResponseFields::check($fields);
    174
+   175   241x          if ($status < 200) {
+   176     5x              return;
    177                 }
    178
+   179   239x          $this->status = $status;
+   180   239x          $this->fields = $headers;
+   181   239x          $this->expected = ResponseFields::contentLength($headers);
    182
+   183   239x          $opened = false;
    184
    185                 try {
+   186   239x              $this->sink = ($this->sinkFor)($status, $headers);
+   187   237x              $opened = true;
+   188     5x          } catch (Malformed $error) {
+   189     4x              $opened = true;
+   190     4x              $this->error = $error;
    191                 } finally {
+   192   239x              if (!$opened) {
+   193     1x                  $this->unstored();
    194                     }
    195                 }
    196             }
    197
+   198   193x      private function data(string $bytes): void
    199             {
+   200   193x          if (!$this->sink instanceof BodySink) {
+   201     2x              throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent DATA on request stream %d before the response headers', $this->id));
    202                 }
    203
+   204   191x          if ($bytes === '') {
+   205     3x              return;
    206                 }
    207
+   208   189x          $this->received += strlen($bytes);
    209
+   210   189x          if ($this->bodiless()) {
+   211     4x              throw new Malformed(sprintf('the server sent DATA with %s, which has no body', $this->head ? 'the response to HEAD' : sprintf('a %d response', $this->status)));
    212                 }
    213
+   214   189x          if ($this->expected !== null && $this->received > $this->expected) {
+   215     1x              throw $this->mismatch();
    216                 }
    217
+   218   189x          $stored = false;
    219
    220                 try {
+   221   189x              $this->sink->push($bytes);
+   222   187x              $stored = true;
+   223     5x          } catch (Malformed $error) {
+   224     3x              $stored = true;
+   225     3x              $this->error = $error;
    226                 } finally {
+   227   189x              if (!$stored) {
+   228     2x                  $this->unstored();
    229                     }
    230                 }
    231             }
    232
+   233     3x      private function unstored(): void
    234             {
+   235     3x          if ($this->open()) {
+   236     3x              $this->error = BodySink::interrupted();
    237                 }
    238             }
    239
+   240   221x      private function finish(): void
    241             {
+   242   221x          if ($this->frames->midFrame()) {
+   243     1x              throw new Malformed('the response stream ended in the middle of a frame');
    244                 }
    245
+   246   221x          if ($this->status === 0) {
+   247     1x              throw new Malformed('the response stream ended before the final response headers');
    248                 }
    249
+   250   221x          if (!$this->bodiless() && $this->expected !== null && $this->expected !== $this->received) {
+   251     4x              throw $this->mismatch();
    252                 }
    253
+   254   218x          $this->ended = true;
    255             }
    256
+   257   233x      private function bodiless(): bool
    258             {
+   259   233x          return $this->head || $this->status === 204 || $this->status === 304;
    260             }
    261
+   262     5x      private function mismatch(): Malformed
    263             {
+   264     5x          return new Malformed(sprintf('the response body has %s%d bytes, not the %d its Content-Length declares', $this->received > (int) $this->expected ? 'at least ' : '', $this->received, (int) $this->expected));
    265             }
    266         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
