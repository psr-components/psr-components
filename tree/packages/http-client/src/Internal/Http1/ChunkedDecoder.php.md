[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Http1](README.md) / `ChunkedDecoder.php`

# `packages/http-client/src/Internal/Http1/ChunkedDecoder.php`

**100.0%** of lines covered: 61 of 61.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2e57b8f47287ff331e2ac1d698e872b280f976ef/packages/http-client/src/Internal/Http1/ChunkedDecoder.php) at `2e57b8f`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Http1;
      6
      7         /**
      8          * @internal
      9          */
     10         final class ChunkedDecoder
     11         {
     12             public const int MAX_SIZE_LINE = 1_024;
     13
     14             public const int MAX_TRAILERS = 65_536;
     15
     16             private const int SIZE = 0;
     17
     18             private const int DATA = 1;
     19
     20             private const int DATA_END = 2;
     21
     22             private const int TRAILER = 3;
     23
     24             private const int DONE = 4;
     25
     26             private const string HEX = '0123456789ABCDEFabcdef';
     27
     28             private const string EXTENSIONS = '/^(?:[ \t]*+;[ \t]*+[!#$%&\'*+\-.^_`|~0-9A-Za-z]++(?:[ \t]*+=[ \t]*+(?:[!#$%&\'*+\-.^_`|~0-9A-Za-z]++|"(?:[\t \x21\x23-\x5B\x5D-\x7E\x80-\xFF]|\\\\[\t \x21-\x7E\x80-\xFF])*+"))?+)*+$/D';
     29
     30             private int $state = self::SIZE;
     31
     32             private string $buffer = '';
     33
     34             private int $at = 0;
     35
     36             private int $remaining = 0;
     37
     38             private int $trailers = 0;
     39
+    40    55x      public function feed(string $bytes): string
     41             {
+    42    55x          $this->buffer .= $bytes;
     43
+    44    55x          if ($this->state === self::DONE) {
+    45     2x              return '';
     46                 }
     47
+    48    55x          $out = '';
     49
+    50    55x          while (true) {
+    51    55x              switch ($this->state) {
     52                         case self::SIZE:
+    53    55x                      $line = $this->line(self::MAX_SIZE_LINE, 'a chunk-size line is longer than 1024 bytes', 'a chunk-size line ends with a bare LF');
     54
+    55    52x                      if ($line === null) {
+    56     4x                          return $this->consumed($out);
     57                             }
     58
+    59    52x                      $digits = strspn($line, self::HEX);
     60
+    61    52x                      if ($digits === 0 || $digits > 15) {
+    62     5x                          throw new Malformed(sprintf('the chunk size "%s" is not hexadecimal', addcslashes(explode(';', $line, 2)[0], "\0..\37\177")));
     63                             }
     64
+    65    48x                      if (preg_match(self::EXTENSIONS, substr($line, $digits)) !== 1) {
+    66    10x                          throw new Malformed(sprintf('the chunk-size line "%s" has a malformed chunk extension', addcslashes($line, "\0..\37\177")));
     67                             }
     68
+    69    39x                      $this->remaining = (int) hexdec(substr($line, 0, $digits));
+    70    39x                      $this->state = $this->remaining === 0 ? self::TRAILER : self::DATA;
     71
+    72    39x                      break;
     73
     74                         case self::DATA:
+    75    36x                      $take = min($this->remaining, strlen($this->buffer) - $this->at);
     76
+    77    36x                      if ($take === 0) {
+    78     5x                          return $this->consumed($out);
     79                             }
     80
+    81    36x                      $out .= substr($this->buffer, $this->at, $take);
+    82    36x                      $this->at += $take;
+    83    36x                      $this->remaining -= $take;
     84
+    85    36x                      if ($this->remaining === 0) {
+    86    35x                          $this->state = self::DATA_END;
     87                             }
     88
+    89    36x                      break;
     90
     91                         case self::DATA_END:
+    92    35x                      $left = strlen($this->buffer) - $this->at;
     93
+    94    35x                      if ($left < 2) {
+    95     4x                          if ($left === 1 && $this->buffer[$this->at] !== "\r") {
+    96     1x                              throw new Malformed('a chunk is not followed by CRLF');
     97                                 }
     98
+    99     3x                          return $this->consumed($out);
    100                             }
    101
+   102    34x                      if ($this->buffer[$this->at] !== "\r" || $this->buffer[$this->at + 1] !== "\n") {
+   103     2x                          throw new Malformed('a chunk is not followed by CRLF');
    104                             }
    105
+   106    33x                      $this->at += 2;
+   107    33x                      $this->state = self::SIZE;
    108
+   109    33x                      break;
    110
    111                         default:
+   112    36x                      $line = $this->line(self::MAX_TRAILERS - $this->trailers, 'the trailer section is larger than 65536 bytes', 'a trailer line ends with a bare LF');
    113
+   114    34x                      if ($line === null) {
+   115     3x                          return $this->consumed($out);
    116                             }
    117
+   118    34x                      $this->trailers += strlen($line) + 2;
    119
+   120    34x                      if ($line === '') {
+   121    25x                          $this->state = self::DONE;
    122
+   123    25x                          return $this->consumed($out);
    124                             }
    125
+   126    14x                      ResponseParser::field($line, 'trailer');
    127                     }
    128                 }
    129             }
    130
+   131    20x      public function done(): bool
    132             {
+   133    20x          return $this->state === self::DONE;
    134             }
    135
+   136    11x      public function rest(): string
    137             {
+   138    11x          return $this->state === self::DONE ? $this->buffer : '';
    139             }
    140
+   141    26x      private function consumed(string $out): string
    142             {
+   143    26x          $this->buffer = substr($this->buffer, $this->at);
+   144    26x          $this->at = 0;
    145
+   146    26x          return $out;
    147             }
    148
+   149    55x      private function line(int $limit, string $tooLong, string $bareLf): ?string
    150             {
+   151    55x          $end = strpos($this->buffer, "\n", $this->at);
    152
+   153    55x          if ($end === false) {
+   154     6x              if (strlen($this->buffer) - $this->at > $limit) {
+   155     2x                  throw new Malformed($tooLong);
    156                     }
    157
+   158     4x              return null;
    159                 }
    160
+   161    54x          if ($end - $this->at > $limit) {
+   162     1x              throw new Malformed($tooLong);
    163                 }
    164
+   165    53x          if ($end === $this->at || $this->buffer[$end - 1] !== "\r") {
+   166     3x              throw new Malformed($bareLf);
    167                 }
    168
+   169    52x          $line = substr($this->buffer, $this->at, $end - 1 - $this->at);
+   170    52x          $this->at = $end + 1;
    171
+   172    52x          return $line;
    173             }
    174         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
