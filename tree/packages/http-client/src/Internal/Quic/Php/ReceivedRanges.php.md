[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ReceivedRanges.php`

# `packages/http-client/src/Internal/Quic/Php/ReceivedRanges.php`

**100.0%** of lines covered: 43 of 43.

[View on GitHub](https://github.com/psr-components/psr-components/blob/760e7bb24d45d7bf8ddb15d7369e5ddd50f02f02/packages/http-client/src/Internal/Quic/Php/ReceivedRanges.php) at `760e7bb`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | added | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic\Php;
      6
      7         /**
      8          * @internal
      9          */
     10         final class ReceivedRanges
     11         {
     12             /** @var list<int> */
     13             private array $starts = [];
     14
     15             /** @var list<int> */
     16             private array $ends = [];
     17
     18             /**
     19              * @param list<array{int, int}> $sorted
     20              */
+    21    60x      public function __construct(array $sorted)
     22             {
+    23    60x          $from = null;
+    24    60x          $to = 0;
     25
+    26    60x          foreach ($sorted as [$start, $end]) {
+    27    58x              if ($start >= $end) {
+    28    32x                  continue;
     29                     }
     30
+    31    34x              if (null !== $from && $start <= $to) {
+    32     2x                  $to = max($to, $end);
     33
+    34     2x                  continue;
     35                     }
     36
+    37    34x              if (null !== $from) {
+    38     3x                  $this->starts[] = $from;
+    39     3x                  $this->ends[] = $to;
     40                     }
     41
+    42    34x              $from = $start;
+    43    34x              $to = $end;
     44                 }
     45
+    46    60x          if (null !== $from) {
+    47    34x              $this->starts[] = $from;
+    48    34x              $this->ends[] = $to;
     49                 }
     50             }
     51
+    52    17x      public function add(int $start, int $end): void
     53             {
+    54    17x          if ($start >= $end) {
+    55     1x              return;
     56                 }
     57
+    58    17x          $first = $this->firstEndingAtOrAfter($start);
+    59    17x          $last = $first;
+    60    17x          $count = \count($this->starts);
     61
+    62    17x          while ($last < $count && $this->starts[$last] <= $end) {
+    63    10x              ++$last;
     64                 }
     65
+    66    17x          if ($last === $first + 1 && isset($this->starts[$first], $this->ends[$first])) {
+    67     8x              $this->starts[$first] = min($start, $this->starts[$first]);
+    68     8x              $this->ends[$first] = max($end, $this->ends[$first]);
     69
+    70     8x              return;
     71                 }
     72
+    73    14x          if ($last > $first) {
+    74     5x              $start = min($start, $this->starts[$first]);
+    75     5x              $end = max($end, $this->ends[$last - 1]);
+    76    14x          } elseif ($count >= Reassembly::MAX_SEGMENTS) {
+    77     4x              throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent more than %d separate out-of-order fragments of a stream we stopped. Send data in order or fill gaps before sending further ahead.', Reassembly::MAX_SEGMENTS));
     78                 }
     79
+    80    14x          array_splice($this->starts, $first, $last - $first, [$start]);
+    81    14x          array_splice($this->ends, $first, $last - $first, [$end]);
     82             }
     83
+    84    11x      public function covers(int $end): bool
     85             {
+    86    11x          return ($this->starts[0] ?? 0) === 0 && ($this->ends[0] ?? 0) >= $end;
     87             }
     88
+    89    17x      private function firstEndingAtOrAfter(int $offset): int
     90             {
+    91    17x          $low = 0;
+    92    17x          $high = \count($this->ends);
     93
+    94    17x          while ($low < $high) {
+    95    10x              $mid = ($low + $high) >> 1;
     96
+    97    10x              if ($this->ends[$mid] >= $offset) {
+    98    10x                  $high = $mid;
     99                     } else {
+   100     6x                  $low = $mid + 1;
    101                     }
    102                 }
    103
+   104    17x          return $low;
    105             }
    106         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
