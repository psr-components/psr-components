[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connection.php`

# `packages/http-client/src/Internal/Io/Connection.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Io/Connection.php) at `e0a16b1`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
      8         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
      9         use PsrComponents\Http\Client\NetworkFailure;
     10
     11         /**
     12          * @internal
     13          */
     14         final class Connection
     15         {
     16             public bool $reusable = true;
     17
     18             public bool $wrote = false;
     19
     20             public bool $received = false;
     21
     22             public ?Multiplexed $session = null;
     23
     24             public private(set) int $idleSince = 0;
     25
     26             private bool $open = true;
     27
     28             /** @param resource $socket */
+    29   619x      public function __construct(public readonly string $origin, private $socket, public readonly string $protocol = '1.1', public readonly ?QuicConnection $quic = null) {}
     30
+    31   579x      public function shared(): bool
     32             {
+    33   579x          return $this->protocol === '2' || $this->protocol === '3';
     34             }
     35
+    36   224x      public function write(string $bytes, Deadline $deadline): void
     37             {
+    38   224x          while (true) {
+    39   224x              $this->drain($bytes);
     40
+    41   224x              if ($bytes === '') {
+    42   223x                  return;
     43                     }
     44
+    45     3x              $this->writable($deadline);
     46                 }
     47             }
     48
+    49   456x      public function drain(string &$bytes): void
     50             {
+    51   456x          while ($bytes !== '') {
+    52   456x              [$written] = Quietly::run(fn(): int|false => fwrite($this->socket, $bytes));
     53
+    54   456x              if ($written === false) {
+    55     3x                  $this->reusable = false;
     56
+    57     3x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent');
     58                     }
     59
+    60   454x              if ($written === 0) {
+    61     6x                  return;
     62                     }
     63
+    64   454x              $this->wrote = true;
+    65   454x              $bytes = substr($bytes, $written);
     66                 }
     67             }
     68
+    69     6x      public function writable(Deadline $deadline): void
     70             {
+    71     6x          Loop::running()->writable($this->socket, $deadline);
     72             }
     73
+    74   446x      public function read(Deadline $deadline): string
     75             {
+    76   446x          if ($deadline->passed()) {
+    77     2x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
     78                 }
     79
+    80   445x          while (true) {
+    81   445x              [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
     82
+    83   445x              if ($data !== false && $data !== '') {
+    84   441x                  $this->received = true;
     85
+    86   441x                  return $data;
     87                     }
     88
+    89   441x              if ($data === false || feof($this->socket)) {
+    90    25x                  $this->reusable = false;
     91
+    92    25x                  return '';
     93                     }
     94
+    95   441x              Loop::running()->readable($this->socket, $deadline);
     96                 }
     97             }
     98
+    99   228x      public function available(): ?string
    100             {
+   101   228x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
    102
+   103   228x          if ($data === false || ($data === '' && feof($this->socket))) {
+   104     4x              $this->reusable = false;
    105
+   106     4x              return null;
    107                 }
    108
+   109   227x          return $data;
    110             }
    111
+   112   482x      public function idle(): void
    113             {
+   114   482x          $this->idleSince = hrtime(true);
+   115   482x          $this->wrote = false;
+   116   482x          $this->received = false;
    117             }
    118
+   119   119x      public function idleFor(): float
    120             {
+   121   119x          return (float) (hrtime(true) - $this->idleSince) / 1e9;
    122             }
    123
+   124    97x      public function alive(): bool
    125             {
+   126    97x          if ($this->session instanceof Multiplexed) {
+   127    57x              return $this->session->alive();
    128                 }
    129
+   130    40x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 1));
    131
+   132    40x          return $data === '' && !feof($this->socket);
    133             }
    134
+   135   189x      public function close(): void
    136             {
+   137   189x          $this->reusable = false;
    138
+   139   189x          if ($this->open) {
+   140   189x              $this->open = false;
    141
+   142   189x              if ($this->quic instanceof QuicConnection) {
+   143    26x                  $this->quic->close(ErrorCode::NoError->value);
    144
+   145    26x                  return;
    146                     }
    147
+   148   164x              $socket = $this->socket;
+   149   164x              fclose($socket);
    150                 }
    151             }
    152         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
