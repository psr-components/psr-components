[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connection.php`

# `packages/http-client/src/Internal/Io/Connection.php`

**100.0%** of lines covered: 70 of 70.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Io/Connection.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
      7         use PsrComponents\Async\Condition;
      8         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
      9         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     10         use PsrComponents\Http\Client\NetworkFailure;
     11
     12         /**
     13          * @internal
     14          */
     15         final class Connection
     16         {
     17             public bool $reusable = true;
     18
     19             public bool $wrote = false;
     20
     21             public bool $received = false;
     22
     23             public ?Multiplexed $session = null;
     24
     25             public private(set) int $idleSince = 0;
     26
     27             public readonly Condition $closing;
     28
     29             public readonly Budget $budget;
     30
     31             private bool $open = true;
     32
     33             /** @param resource $socket */
+    34   731x      public function __construct(public readonly string $origin, private $socket, public readonly string $protocol = '1.1', public readonly ?QuicConnection $quic = null)
     35             {
+    36   731x          $this->closing = new Condition();
+    37   731x          $this->budget = new Budget();
     38             }
     39
+    40   687x      public function shared(): bool
     41             {
+    42   687x          return $this->protocol === '2' || $this->protocol === '3';
     43             }
     44
+    45   261x      public function write(string $bytes, Deadline $deadline): void
     46             {
+    47   261x          while (true) {
+    48   261x              $this->drain($bytes, true);
     49
+    50   261x              if ($bytes === '') {
+    51   260x                  return;
     52                     }
     53
+    54     2x              $this->writable($deadline);
     55                 }
     56             }
     57
+    58   532x      public function drain(string &$bytes, bool $paced = false): void
     59             {
+    60   532x          $this->sending();
     61
+    62   532x          while ($bytes !== '') {
+    63   532x              if ($paced && $this->budget->pace()) {
+    64     7x                  $this->sending();
     65                     }
     66
+    67   532x              [$written] = Quietly::run(fn(): int|false => fwrite($this->socket, $bytes));
     68
+    69   532x              if ($written === false) {
+    70     3x                  $this->reusable = false;
     71
+    72     3x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent');
     73                     }
     74
+    75   530x              if ($written === 0) {
+    76     7x                  return;
     77                     }
     78
+    79   530x              $this->wrote = true;
+    80   530x              $this->budget->moved += $written;
+    81   530x              $bytes = substr($bytes, $written);
     82                 }
     83             }
     84
+    85     5x      public function writable(Deadline $deadline): void
     86             {
+    87     5x          $this->settled(Ready::writable($this->socket, $deadline->remaining(), $this->shared() ? $this->closing : null));
     88             }
     89
+    90   520x      public function read(Deadline $deadline): string
     91             {
+    92   520x          $this->budget->pace();
     93
+    94   520x          if (!$this->open) {
+    95     2x              throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it');
     96                 }
     97
+    98   519x          if ($deadline->passed()) {
+    99     6x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    100                 }
    101
+   102   518x          while (true) {
+   103   518x              [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
    104
+   105   518x              if ($data !== false && $data !== '') {
+   106   506x                  $this->received = true;
+   107   506x                  $this->budget->moved += strlen($data);
    108
+   109   506x                  return $data;
    110                     }
    111
+   112   503x              if ($data === false || feof($this->socket)) {
+   113    29x                  $this->reusable = false;
    114
+   115    29x                  return '';
    116                     }
    117
+   118   499x              $this->settled(Ready::readable($this->socket, $deadline->remaining(), $this->shared() ? $this->closing : null));
    119                 }
    120             }
    121
+   122   249x      public function available(): ?string
    123             {
+   124   249x          if (!$this->open) {
+   125     1x              throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it');
    126                 }
    127
+   128   248x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
    129
+   130   248x          if ($data === false || ($data === '' && feof($this->socket))) {
+   131     6x              $this->reusable = false;
    132
+   133     6x              return null;
    134                 }
    135
+   136   247x          return $data;
    137             }
    138
+   139   530x      public function idle(): void
    140             {
+   141   530x          $this->idleSince = hrtime(true);
+   142   530x          $this->budget->moved = 0;
+   143   530x          $this->budget->stored = 0;
+   144   530x          $this->wrote = false;
+   145   530x          $this->received = false;
    146             }
    147
+   148   131x      public function idleFor(): float
    149             {
+   150   131x          return (float) (hrtime(true) - $this->idleSince) / 1e9;
    151             }
    152
+   153   106x      public function alive(): bool
    154             {
+   155   106x          if ($this->session instanceof Multiplexed) {
+   156    65x              return $this->session->alive();
    157                 }
    158
+   159    41x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 1));
    160
+   161    41x          return $data === '' && !feof($this->socket);
    162             }
    163
+   164   224x      public function close(): void
    165             {
+   166   224x          $this->closing->wakeAll();
+   167   224x          $this->reusable = false;
    168
+   169   224x          if ($this->open) {
+   170   224x              $this->open = false;
    171
+   172   224x              if ($this->quic instanceof QuicConnection) {
+   173    27x                  $this->quic->close(ErrorCode::NoError->value);
    174
+   175    27x                  return;
    176                     }
    177
+   178   198x              $socket = $this->socket;
+   179   198x              fclose($socket);
    180                 }
    181             }
    182
+   183   532x      private function sending(): void
    184             {
+   185   532x          if (!$this->open) {
+   186     2x              throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request was being sent');
    187                 }
    188             }
    189
+   190   496x      private function settled(bool $ready): void
    191             {
+   192   496x          $this->budget->moved = 0;
+   193   496x          $this->budget->stored = 0;
    194
+   195   496x          if ($ready) {
+   196   483x              return;
    197                 }
    198
+   199    20x          throw $this->open ? new Failure(NetworkFailure::Timeout, 'the timeout passed') : new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it');
    200             }
    201         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
