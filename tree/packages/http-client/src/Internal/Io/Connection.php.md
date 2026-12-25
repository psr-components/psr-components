[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connection.php`

# `packages/http-client/src/Internal/Io/Connection.php`

**100.0%** of lines covered: 49 of 49.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Io/Connection.php) at `2eb68e9`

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
+    29   628x      public function __construct(public readonly string $origin, private $socket, public readonly string $protocol = '1.1', public readonly ?QuicConnection $quic = null) {}
     30
+    31   588x      public function shared(): bool
     32             {
+    33   588x          return $this->protocol === '2' || $this->protocol === '3';
     34             }
     35
+    36   226x      public function write(string $bytes, Deadline $deadline): void
     37             {
+    38   226x          while (true) {
+    39   226x              $this->drain($bytes);
     40
+    41   226x              if ($bytes === '') {
+    42   225x                  return;
     43                     }
     44
+    45     4x              $this->writable($deadline);
     46                 }
     47             }
     48
+    49   459x      public function drain(string &$bytes): void
     50             {
+    51   459x          while ($bytes !== '') {
+    52   459x              [$written] = Quietly::run(fn(): int|false => fwrite($this->socket, $bytes));
     53
+    54   459x              if ($written === false) {
+    55     3x                  $this->reusable = false;
     56
+    57     3x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent');
     58                     }
     59
+    60   457x              if ($written === 0) {
+    61     7x                  return;
     62                     }
     63
+    64   457x              $this->wrote = true;
+    65   457x              $bytes = substr($bytes, $written);
     66                 }
     67             }
     68
+    69     7x      public function writable(Deadline $deadline): void
     70             {
+    71     7x          Loop::running()->writable($this->socket, $deadline);
     72             }
     73
+    74   449x      public function read(Deadline $deadline): string
     75             {
+    76   449x          if ($deadline->passed()) {
+    77     2x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
     78                 }
     79
+    80   448x          while (true) {
+    81   448x              [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
     82
+    83   448x              if ($data !== false && $data !== '') {
+    84   444x                  $this->received = true;
     85
+    86   444x                  return $data;
     87                     }
     88
+    89   444x              if ($data === false || feof($this->socket)) {
+    90    25x                  $this->reusable = false;
     91
+    92    25x                  return '';
     93                     }
     94
+    95   444x              Loop::running()->readable($this->socket, $deadline);
     96                 }
     97             }
     98
+    99   229x      public function available(): ?string
    100             {
+   101   229x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
    102
+   103   229x          if ($data === false || ($data === '' && feof($this->socket))) {
+   104     4x              $this->reusable = false;
    105
+   106     4x              return null;
    107                 }
    108
+   109   228x          return $data;
    110             }
    111
+   112   490x      public function idle(): void
    113             {
+   114   490x          $this->idleSince = hrtime(true);
+   115   490x          $this->wrote = false;
+   116   490x          $this->received = false;
    117             }
    118
+   119   122x      public function idleFor(): float
    120             {
+   121   122x          return (float) (hrtime(true) - $this->idleSince) / 1e9;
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
+   135   190x      public function close(): void
    136             {
+   137   190x          $this->reusable = false;
    138
+   139   190x          if ($this->open) {
+   140   190x              $this->open = false;
    141
+   142   190x              if ($this->quic instanceof QuicConnection) {
+   143    26x                  $this->quic->close(ErrorCode::NoError->value);
    144
+   145    26x                  return;
    146                     }
    147
+   148   165x              $socket = $this->socket;
+   149   165x              fclose($socket);
    150                 }
    151             }
    152         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
