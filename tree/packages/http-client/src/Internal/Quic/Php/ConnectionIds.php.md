[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `ConnectionIds.php`

# `packages/http-client/src/Internal/Quic/Php/ConnectionIds.php`

**100.0%** of lines covered: 53 of 53.

[View on GitHub](https://github.com/psr-components/psr-components/blob/89e7942d761191c24ced2690bb76fbbf9d5e0ab5/packages/http-client/src/Internal/Quic/Php/ConnectionIds.php) at `89e7942`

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
      7         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
      8         use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
      9
     10         /**
     11          * @internal
     12          */
     13         final class ConnectionIds
     14         {
     15             private const int RESET_TOKEN_LENGTH = 16;
     16
     17             private const int MIN_STATELESS_RESET = 21;
     18
     19             /** @var array<int, array{string, ?string}> */
     20             private array $active;
     21
     22             private int $current = 0;
     23
     24             private int $watermark = 0;
     25
     26             private bool $zeroLength;
     27
     28             /** @var array<int, true> */
     29             private array $outstanding = [];
     30
     31             /** @var array<int, true> */
     32             private array $acknowledged = [];
     33
     34             private int $retiredBelow = 0;
     35
+    36   574x      public function __construct(string $initialPeerCid, private readonly int $limit = 4)
     37             {
+    38   574x          $this->active = [0 => [$initialPeerCid, null]];
+    39   574x          $this->zeroLength = $initialPeerCid === '';
     40             }
     41
+    42   547x      public function current(): string
     43             {
+    44   547x          return $this->active[$this->current][0];
     45             }
     46
+    47   502x      public function replaceInitial(string $cid): void
     48             {
+    49   502x          $this->active[0] = [$cid, $this->active[0][1]];
+    50   502x          $this->zeroLength = $cid === '';
     51             }
     52
+    53   477x      public function setInitialResetToken(string $token): void
     54             {
+    55   477x          $this->active[0] = [$this->active[0][0], $token];
     56             }
     57
+    58     3x      public function resetToken(int $sequence): ?string
     59             {
+    60     3x          return $this->active[$sequence][1] ?? null;
     61             }
     62
     63             /**
     64              * @return list<RetireConnectionId>
     65              */
+    66    23x      public function add(NewConnectionId $frame): array
     67             {
+    68    23x          if ($this->zeroLength) {
+    69     2x              throw new ProtocolError(TransportError::ProtocolViolation, 'The server sent NEW_CONNECTION_ID although it uses zero-length connection IDs; close the connection.');
     70                 }
     71
+    72    21x          foreach ($this->active as $sequence => [$cid, $token]) {
+    73    21x              if ($sequence === $frame->sequence) {
+    74     3x                  if ($cid !== $frame->connectionId || $token !== null && $token !== $frame->resetToken) {
+    75     2x                      throw new ProtocolError(TransportError::ProtocolViolation, sprintf('NEW_CONNECTION_ID repeated sequence %d with a different connection ID or reset token; close the connection.', $sequence));
     76                         }
+    77    21x              } elseif ($cid === $frame->connectionId) {
+    78     1x                  throw new ProtocolError(TransportError::ProtocolViolation, sprintf('NEW_CONNECTION_ID repeated a connection ID under sequence %d; close the connection.', $frame->sequence));
     79                     }
     80                 }
     81
+    82    21x          if ($frame->sequence < $this->watermark) {
+    83     7x              return $this->retire($frame->sequence);
     84                 }
     85
+    86    21x          $retired = [];
+    87    21x          $this->watermark = max($this->watermark, $frame->retirePriorTo);
+    88    21x          $this->active[$frame->sequence] = [$frame->connectionId, $frame->resetToken];
+    89    21x          ksort($this->active);
     90
+    91    21x          foreach (array_keys($this->active) as $sequence) {
+    92    21x              if ($sequence < $this->watermark) {
+    93    13x                  unset($this->active[$sequence]);
+    94    13x                  $retired = [...$retired, ...$this->retire($sequence)];
+    95    21x              } elseif ($this->current < $this->watermark) {
+    96    13x                  $this->current = $sequence;
     97                     }
     98                 }
     99
+   100    21x          if (count($this->active) > $this->limit) {
+   101     2x              throw new ProtocolError(TransportError::ConnectionIdLimitError, sprintf('The server issued more than %d active connection IDs; close the connection.', $this->limit));
    102                 }
    103
+   104    21x          return $retired;
    105             }
    106
+   107     8x      public function retirementAcked(int $sequence): void
    108             {
+   109     8x          if (!isset($this->outstanding[$sequence])) {
+   110     2x              return;
    111                 }
    112
+   113     8x          unset($this->outstanding[$sequence]);
    114
+   115     8x          if ($sequence < $this->retiredBelow) {
+   116     1x              return;
    117                 }
    118
+   119     8x          $this->acknowledged[$sequence] = true;
    120
+   121     8x          if (count($this->acknowledged) > 2 * $this->limit) {
+   122     2x              $lowest = min(array_keys($this->acknowledged));
+   123     2x              unset($this->acknowledged[$lowest]);
+   124     2x              $this->retiredBelow = max($this->retiredBelow, $lowest + 1);
    125                 }
    126
+   127     8x          while (isset($this->acknowledged[$this->retiredBelow])) {
+   128     7x              unset($this->acknowledged[$this->retiredBelow]);
+   129     7x              ++$this->retiredBelow;
    130                 }
    131             }
    132
+   133    55x      public function isStatelessReset(string $datagram): bool
    134             {
+   135    55x          if (strlen($datagram) < self::MIN_STATELESS_RESET) {
+   136    13x              return false;
    137                 }
    138
+   139    49x          $token = $this->active[$this->current][1];
    140
+   141    49x          return $token !== null && hash_equals($token, substr($datagram, -self::RESET_TOKEN_LENGTH));
    142             }
    143
    144             /**
    145              * @return list<RetireConnectionId>
    146              */
+   147    13x      private function retire(int $sequence): array
    148             {
+   149    13x          if ($sequence < $this->retiredBelow || isset($this->outstanding[$sequence]) || isset($this->acknowledged[$sequence])) {
+   150     5x              return [];
    151                 }
    152
+   153    13x          if (count($this->outstanding) >= 2 * $this->limit) {
+   154     1x              throw new ProtocolError(TransportError::ConnectionIdLimitError, sprintf('The server had this client retire more than %d connection IDs without acknowledging the retirements; close the connection.', 2 * $this->limit));
    155                 }
    156
+   157    13x          $this->outstanding[$sequence] = true;
    158
+   159    13x          return [new RetireConnectionId($sequence)];
    160             }
    161         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
