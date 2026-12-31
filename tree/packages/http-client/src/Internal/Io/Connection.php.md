[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Connection.php`

# `packages/http-client/src/Internal/Io/Connection.php`

**100.0%** of lines covered: 108 of 108.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Io/Connection.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
      7         use LogicException;
      8         use PsrComponents\Async\Condition;
      9         use PsrComponents\Async\Exceptions\ConnectionLost;
     10         use PsrComponents\Async\Exceptions\SocketClosed;
     11         use PsrComponents\Async\Net\Connection as NetConnection;
     12         use PsrComponents\Async\Net\TlsInfo;
     13         use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
     14         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     15         use PsrComponents\Http\Client\NetworkFailure;
     16
     17         /**
     18          * @internal
     19          */
     20         final class Connection
     21         {
     22             private const int OWED = 16_384;
     23
     24             public bool $reusable = true;
     25
     26             public bool $wrote = false;
     27
     28             public bool $received = false;
     29
     30             public ?Multiplexed $session = null;
     31
     32             public private(set) int $idleSince = 0;
     33
     34             public private(set) int $uncounted = 0;
     35
     36             public readonly Condition $kick;
     37
     38             public readonly Budget $budget;
     39
     40             public readonly ?QuicConnection $quic;
     41
     42             private readonly ?NetConnection $tcp;
     43
     44             private readonly bool $secure;
     45
     46             private bool $open = true;
     47
+    48   777x      public function __construct(public readonly string $origin, NetConnection|QuicConnection $transport, public readonly string $protocol = '1.1')
     49             {
+    50   777x          $this->kick = new Condition();
+    51   777x          $this->budget = new Budget();
     52
+    53   777x          if ($transport instanceof QuicConnection) {
+    54   149x              $this->quic = $transport;
+    55   149x              $this->tcp = null;
+    56   149x              $this->secure = false;
     57                 } else {
+    58   636x              $this->quic = null;
+    59   636x              $this->tcp = $transport;
+    60   636x              $this->secure = $transport->tls instanceof TlsInfo;
     61                 }
     62             }
     63
+    64   670x      public function shared(): bool
     65             {
+    66   670x          return $this->protocol === '2' || $this->protocol === '3';
     67             }
     68
+    69   276x      public function write(string $bytes, Deadline $deadline): void
     70             {
+    71   276x          $tcp = $this->tcp();
+    72   275x          $this->budget->pace();
+    73   275x          $length = strlen($bytes);
     74
     75                 try {
+    76   275x              $taken = $tcp->writeSome($bytes, $deadline->remaining());
     77
+    78   271x              while ($taken < $length) {
+    79     6x                  if ($taken === 0) {
+    80     1x                      $this->reusable = false;
+    81     1x                      $this->wrote = true;
     82
+    83     1x                      throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
     84                         }
     85
+    86     6x                  $this->took($bytes, $taken);
+    87     6x                  $length -= $taken;
+    88     6x                  $taken = $tcp->writeSome($bytes, $deadline->remaining());
     89                     }
+    90    11x          } catch (ConnectionLost|SocketClosed $error) {
+    91     9x              if ($this->secure) {
+    92     2x                  $this->wrote = true;
     93                     }
     94
+    95     9x              throw $this->unsent($error);
     96                 }
     97
+    98   266x          $this->wrote = true;
+    99   266x          $this->budget->moved += $length;
    100             }
    101
+   102   286x      public function drain(string &$bytes): void
    103             {
+   104   286x          $tcp = $this->tcp();
    105
    106                 try {
+   107   286x              while ($bytes !== '') {
+   108   283x                  $length = strlen($bytes);
+   109   283x                  $this->handing($length);
+   110   283x                  $taken = $tcp->writeSome($bytes, 0);
+   111   281x                  $this->counted($bytes, $length, $taken);
    112
+   113   281x                  if ($taken === 0) {
+   114     9x                      return;
    115                         }
    116                     }
+   117     3x          } catch (ConnectionLost|SocketClosed $error) {
+   118     3x              throw $this->unsent($error);
    119                 }
    120             }
    121
+   122   281x      public function writeSome(string &$bytes, Deadline $deadline): void
    123             {
+   124   281x          $tcp = $this->tcp();
+   125   281x          $this->budget->pace();
+   126   281x          $length = strlen($bytes);
+   127   281x          $this->handing($length);
    128
    129                 try {
+   130   281x              $taken = $tcp->writeSome($bytes, $deadline->remaining());
+   131    12x          } catch (ConnectionLost|SocketClosed $error) {
+   132    12x              throw $this->unsent($error);
    133                 }
    134
+   135   278x          $this->counted($bytes, $length, $taken);
    136
+   137   278x          if ($taken === 0) {
+   138     8x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    139                 }
    140             }
    141
+   142   542x      public function read(Deadline $deadline): string
    143             {
+   144   542x          $tcp = $this->tcp();
+   145   541x          $this->budget->pace();
    146
+   147   541x          if ($deadline->passed()) {
+   148     7x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    149                 }
    150
    151                 try {
+   152   540x              $data = $tcp->read(65_536, $deadline->remaining());
+   153    25x          } catch (ConnectionLost $e) {
+   154     7x              $this->reusable = false;
    155
+   156     7x              throw new Failure(NetworkFailure::Closed, 'the server reset the connection before the response was complete', previous: $e);
+   157    18x          } catch (SocketClosed $e) {
+   158     5x              $this->reusable = false;
    159
+   160     5x              throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it', previous: $e);
    161                 }
    162
+   163   536x          if ($data === null) {
+   164    16x              throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
    165                 }
    166
+   167   528x          if ($data === '') {
+   168    31x              $this->reusable = false;
    169
+   170    31x              return '';
    171                 }
    172
+   173   526x          $this->received = true;
+   174   526x          $this->budget->moved += strlen($data);
    175
+   176   526x          return $data;
    177             }
    178
+   179   252x      public function available(): ?string
    180             {
+   181   252x          $tcp = $this->tcp();
    182
    183                 try {
+   184   251x              $data = $tcp->read(65_536, 0);
+   185     4x          } catch (ConnectionLost) {
+   186     3x              $data = '';
+   187     1x          } catch (SocketClosed $e) {
+   188     1x              throw new Failure(NetworkFailure::Closed, 'the connection was closed while the request waited on it', previous: $e);
    189                 }
    190
    191                 return match ($data) {
+   192   247x              null => '',
+   193    20x              '' => $this->ended(),
+   194   250x              default => $data,
    195                 };
    196             }
    197
+   198   534x      public function idle(): void
    199             {
+   200   534x          $this->idleSince = hrtime(true);
+   201   534x          $this->budget->rest();
+   202   534x          $this->wrote = false;
+   203   534x          $this->received = false;
    204             }
    205
+   206   113x      public function alive(): bool
    207             {
+   208   113x          if ($this->session instanceof Multiplexed) {
+   209    65x              return $this->session->alive();
    210                 }
    211
    212                 try {
+   213    48x              return $this->tcp()->read(1, 0) === null;
+   214     2x          } catch (ConnectionLost|SocketClosed) {
+   215     2x              return false;
    216                 }
    217             }
    218
+   219   247x      public function close(): void
    220             {
+   221   247x          $this->kick->wakeAll();
+   222   247x          $this->reusable = false;
    223
+   224   247x          if (!$this->open) {
+   225    18x              return;
    226                 }
    227
+   228   247x          $this->open = false;
    229
+   230   247x          if ($this->quic instanceof QuicConnection) {
+   231    29x              $this->quic->close(ErrorCode::NoError->value);
    232
+   233    29x              return;
    234                 }
    235
+   236   219x          $this->tcp?->close();
    237             }
    238
+   239     8x      private function ended(): null
    240             {
+   241     8x          $this->reusable = false;
    242
+   243     8x          return null;
    244             }
    245
+   246   607x      private function tcp(): NetConnection
    247             {
+   248   607x          return $this->tcp ?? throw new LogicException('An HTTP/3 connection carries no TCP stream: its session reads and writes through QUIC.');
    249             }
    250
+   251   292x      private function took(string &$bytes, int $taken): void
    252             {
+   253   292x          $this->wrote = true;
+   254   292x          $this->budget->moved += $taken;
+   255   292x          $bytes = $taken === strlen($bytes) ? '' : substr($bytes, $taken);
    256             }
    257
+   258   289x      private function handing(int $length): void
    259             {
+   260   289x          $this->uncounted = $this->secure ? min(self::OWED, $length) : 0;
    261             }
    262
+   263   286x      private function counted(string &$bytes, int $length, int $taken): void
    264             {
+   265   286x          if ($taken > 0) {
+   266   286x              $this->took($bytes, $taken);
    267                 }
    268
+   269   286x          $this->uncounted = $this->secure ? min(self::OWED, $length - $taken) : 0;
    270             }
    271
+   272    22x      private function unsent(ConnectionLost|SocketClosed $error): Failure
    273             {
+   274    22x          $this->reusable = false;
    275
+   276    22x          if ($error instanceof SocketClosed) {
+   277    11x              return new Failure(NetworkFailure::Closed, 'the connection was closed while the request was being sent', previous: $error);
    278                 }
    279
+   280    20x          return new Failure(NetworkFailure::Closed, 'the server closed the connection while the request was being sent', previous: $error);
    281             }
    282         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
