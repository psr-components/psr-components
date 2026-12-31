[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `BodySink.php`

# `packages/http-client/src/Internal/BodySink.php`

**100.0%** of lines covered: 27 of 27.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/BodySink.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use Psr\Http\Message\StreamFactoryInterface;
      8         use Psr\Http\Message\StreamInterface;
      9         use PsrComponents\Async\Exceptions\Cancelled;
     10         use PsrComponents\Http\Client\Internal\Http1\Malformed;
     11         use PsrComponents\Http\Client\Internal\Io\Budget;
     12         use PsrComponents\Http\Client\Internal\Io\Failure;
     13         use PsrComponents\Http\Client\NetworkFailure;
     14         use Throwable;
     15
     16         /**
     17          * @internal
     18          */
     19         final class BodySink
     20         {
     21             private const int UNCHECKED = 16_777_216;
     22
     23             private int $received = 0;
     24
     25             private int $stored = 0;
     26
+    27   703x      private function __construct(private readonly StreamInterface $body, private readonly ?int $limit, private readonly ?int $ratio, private readonly ?Decoder $decoder, private readonly ?Budget $budget) {}
     28
+    29   709x      public static function open(StreamFactoryInterface $factory, ?int $limit, ?int $ratio, ?Decoder $decoder, ?Budget $budget = null): self
     30             {
     31                 try {
+    32   709x              return new self($factory->createStreamFromFile('php://temp/maxmemory:2097152', 'w+b'), $limit, $ratio, $decoder, $budget);
+    33     9x          } catch (Throwable $error) {
+    34     9x              throw self::unstored($error);
     35                 }
     36             }
     37
+    38     7x      public static function interrupted(): Failure
     39             {
+    40     7x          return new Failure(NetworkFailure::Closed, 'the response body could not be stored because the task storing it for the shared connection was cancelled', true);
     41             }
     42
+    43   540x      public function push(string $bytes): void
     44             {
+    45   540x          $this->received += strlen($bytes);
     46
+    47   540x          if ($this->decoder instanceof Decoder) {
+    48    27x              $this->decoder->push($bytes, $this->write(...));
     49                 } else {
+    50   513x              $this->write($bytes);
     51                 }
     52             }
     53
+    54   432x      public function decodes(): bool
     55             {
+    56   432x          return $this->decoder instanceof Decoder;
     57             }
     58
+    59   647x      public function finish(): StreamInterface
     60             {
+    61   647x          $this->decoder?->finish($this->write(...));
     62
     63                 try {
+    64   645x              $this->body->rewind();
+    65     3x          } catch (Throwable $error) {
+    66     3x              throw self::unstored($error);
     67                 }
     68
+    69   642x          return $this->body;
     70             }
     71
+    72   539x      private function write(string $bytes): void
     73             {
+    74   539x          $this->stored += strlen($bytes);
+    75   539x          $this->budget?->store(strlen($bytes));
     76
+    77   539x          if ($this->limit !== null && $this->stored > $this->limit) {
+    78    10x              throw new Malformed(sprintf('the response body is larger than the maxBodySize option of %d bytes', $this->limit));
     79                 }
     80
+    81   534x          if ($this->ratio !== null && $this->stored > self::UNCHECKED && $this->stored > $this->ratio * $this->received) {
+    82     6x              throw new Malformed(sprintf('the response body decompresses to more than the maxCompressionRatio option of %d times its compressed size', $this->ratio));
     83                 }
     84
     85                 try {
+    86   534x              $this->body->write($bytes);
+    87    10x          } catch (Throwable $error) {
+    88    10x              throw self::unstored($error);
     89                 }
     90             }
     91
+    92    22x      private static function unstored(Throwable $error): Malformed
     93             {
+    94    22x          if ($error instanceof Cancelled) {
+    95     8x              throw $error;
     96                 }
     97
+    98    14x          return new Malformed('the response body could not be stored: ' . rtrim($error->getMessage(), '.'), 0, $error);
     99             }
    100         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
