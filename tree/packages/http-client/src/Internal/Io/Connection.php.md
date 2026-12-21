[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connection.php`

# `packages/http-client/src/Internal/Io/Connection.php`

**100.0%** of lines covered: 45 of 45.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Internal/Io/Connection.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use PsrComponents\Http\Client\Internal\Http2\Session;
      8         use PsrComponents\Http\Client\NetworkFailure;
      9
     10         /**
     11          * @internal
     12          */
     13         final class Connection
     14         {
     15             public bool $reusable = true;
     16
     17             public bool $wrote = false;
     18
     19             public bool $received = false;
     20
     21             public ?Session $session = null;
     22
     23             private int $idleSince = 0;
     24
     25             private bool $open = true;
     26
     27             /** @param resource $socket */
+    28   476x      public function __construct(public readonly string $origin, private $socket, public readonly string $protocol = '1.1') {}
     29
+    30   221x      public function write(string $bytes, Deadline $deadline): void
     31             {
+    32   221x          while (true) {
+    33   221x              $this->drain($bytes);
     34
+    35   221x              if ($bytes === '') {
+    36   220x                  return;
     37                     }
     38
+    39     3x              $this->writable($deadline);
     40                 }
     41             }
     42
+    43   438x      public function drain(string &$bytes): void
     44             {
+    45   438x          while ($bytes !== '') {
+    46   438x              [$written] = Quietly::run(fn(): int|false => fwrite($this->socket, $bytes));
     47
+    48   438x              if ($written === false) {
+    49     4x                  $this->reusable = false;
     50
+    51     4x                  throw new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent');
     52                     }
     53
+    54   435x              if ($written === 0) {
+    55     6x                  return;
     56                     }
     57
+    58   435x              $this->wrote = true;
+    59   435x              $bytes = substr($bytes, $written);
     60                 }
     61             }
     62
+    63     6x      public function writable(Deadline $deadline): void
     64             {
+    65     6x          Loop::running()->writable($this->socket, $deadline);
     66             }
     67
+    68   428x      public function read(Deadline $deadline): string
     69             {
+    70   428x          if ($deadline->passed()) {
+    71     2x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
     72                 }
     73
+    74   427x          while (true) {
+    75   427x              [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
     76
+    77   427x              if ($data !== false && $data !== '') {
+    78   423x                  $this->received = true;
     79
+    80   423x                  return $data;
     81                     }
     82
+    83   425x              if ($data === false || feof($this->socket)) {
+    84    24x                  $this->reusable = false;
     85
+    86    24x                  return '';
     87                     }
     88
+    89   425x              Loop::running()->readable($this->socket, $deadline);
     90                 }
     91             }
     92
+    93   212x      public function available(): ?string
     94             {
+    95   212x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 65_536));
     96
+    97   212x          if ($data === false || ($data === '' && feof($this->socket))) {
+    98     4x              $this->reusable = false;
     99
+   100     4x              return null;
    101                 }
    102
+   103   211x          return $data;
    104             }
    105
+   106   357x      public function idle(): void
    107             {
+   108   357x          $this->idleSince = hrtime(true);
+   109   357x          $this->wrote = false;
+   110   357x          $this->received = false;
    111             }
    112
+   113   105x      public function idleFor(): float
    114             {
+   115   105x          return (float) (hrtime(true) - $this->idleSince) / 1e9;
    116             }
    117
+   118    84x      public function alive(): bool
    119             {
+   120    84x          if ($this->session instanceof Session) {
+   121    46x              return $this->session->alive();
    122                 }
    123
+   124    38x          [$data] = Quietly::run(fn(): string|false => fread($this->socket, 1));
    125
+   126    38x          return $data === '' && !feof($this->socket);
    127             }
    128
+   129   155x      public function close(): void
    130             {
+   131   155x          $this->reusable = false;
    132
+   133   155x          if ($this->open) {
+   134   155x              $this->open = false;
+   135   155x              $socket = $this->socket;
+   136   155x              fclose($socket);
    137                 }
    138             }
    139         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
