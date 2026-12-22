[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 67 of 67.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `ec97527`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#56 feat\(http-client\): HTTP/3 with Http3::Only](https://github.com/psr-components/psr-components/pull/56) |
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
      7         use Closure;
      8         use Override;
      9         use PsrComponents\Http\Client\Internal\Io\Failure;
     10         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     11         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     12         use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
     13         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     14         use PsrComponents\Http\Client\Tls;
     15         use Throwable;
     16
     17         /**
     18          * @internal
     19          */
     20         final class PhpQuicConnection implements QuicConnection
     21         {
     22             private const int CONNECTION_ID_LENGTH = 8;
     23
     24             private const int DATAGRAMS_PER_PROCESS = 64;
     25
     26             private ?Failure $failure = null;
     27
+    28   274x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     29
     30             /**
     31              * @param list<string> $alpn
     32              * @param (Closure(string, int): Datagrams)|null $datagrams
     33              * @param (Closure(int): string)|null $applicationError
     34              */
+    35   275x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null): self
     36             {
+    37   275x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
     38
     39                 try {
+    40   274x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    41   274x              $local = TransportParameters::client($scid);
+    42   274x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect());
+    43   274x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, null, $applicationError), $transport);
+    44   274x              $connection->flush();
+    45     1x          } catch (Throwable $error) {
+    46     1x              $transport->close();
     47
+    48     1x              throw $error;
     49                 }
     50
+    51   273x          return $connection;
     52             }
     53
     54             #[Override]
+    55   268x      public function socket()
     56             {
+    57   268x          return $this->datagrams->socket();
     58             }
     59
     60             #[Override]
+    61   268x      public function nextTimer(): ?float
     62             {
+    63   268x          $timer = $this->live()->timer();
     64
+    65   267x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     66             }
     67
     68             #[Override]
+    69   273x      public function process(): void
     70             {
+    71   273x          $core = $this->live();
+    72   273x          $now = hrtime(true);
     73
     74                 try {
+    75   273x              for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS && ($datagram = $this->datagrams->receive()) !== null; ++$handled) {
+    76   265x                  $core->receive($datagram, $now);
     77                     }
+    78     7x          } catch (Failure $unreachable) {
+    79     7x              $this->unreachable($unreachable);
+    80     7x              $this->live();
     81                 }
     82
+    83   268x          $timer = $core->timer();
     84
+    85   268x          if ($timer !== null && $timer <= $now) {
+    86   260x              $core->expire($now);
     87                 }
     88
+    89   268x          $this->flush();
+    90   268x          $this->live();
     91             }
     92
     93             #[Override]
+    94   273x      public function established(): bool
     95             {
+    96   273x          return $this->live()->established();
     97             }
     98
     99             #[Override]
+   100     7x      public function alpn(): string
    101             {
+   102     7x          return $this->live()->alpn();
    103             }
    104
    105             #[Override]
+   106   242x      public function openBidirectional(): ?int
    107             {
+   108   242x          return $this->flushed($this->live()->openBidirectional());
    109             }
    110
    111             #[Override]
+   112   218x      public function availableBidirectional(): int
    113             {
+   114   218x          return $this->live()->availableBidirectional();
    115             }
    116
    117             #[Override]
+   118   222x      public function openUnidirectional(): ?int
    119             {
+   120   222x          return $this->flushed($this->live()->openUnidirectional());
    121             }
    122
    123             #[Override]
+   124   242x      public function write(int $stream, string $bytes, bool $fin = false): int
    125             {
+   126   242x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    127             }
    128
    129             #[Override]
+   130    17x      public function writable(int $stream): int
    131             {
+   132    17x          return $this->live()->writable($stream);
    133             }
    134
    135             #[Override]
+   136   239x      public function read(int $stream): string
    137             {
+   138   239x          $bytes = $this->receiving()->read($stream);
+   139   233x          $this->flush();
    140
+   141   233x          return $bytes;
    142             }
    143
    144             #[Override]
+   145   235x      public function finished(int $stream): bool
    146             {
+   147   235x          return $this->receiving()->finished($stream);
    148             }
    149
    150             #[Override]
+   151   226x      public function incoming(): array
    152             {
+   153   226x          return $this->receiving()->incoming();
    154             }
    155
    156             #[Override]
+   157   223x      public function resetReceived(int $stream): ?int
    158             {
+   159   223x          return $this->receiving()->resetReceived($stream);
    160             }
    161
    162             #[Override]
+   163   223x      public function stopReceived(int $stream): ?int
    164             {
+   165   223x          return $this->live()->stopReceived($stream);
    166             }
    167
    168             #[Override]
+   169    39x      public function reset(int $stream, int $code): void
    170             {
+   171    39x          $this->live()->reset($stream, $code);
+   172    33x          $this->flushed(null);
    173             }
    174
    175             #[Override]
+   176    42x      public function stop(int $stream, int $code): void
    177             {
+   178    42x          $this->live()->stop($stream, $code);
+   179    36x          $this->flushed(null);
    180             }
    181
    182             #[Override]
+   183   213x      public function keepAlive(bool $on): void
    184             {
+   185   213x          $this->core->keepAlive($on);
    186             }
    187
    188             #[Override]
+   189    61x      public function close(int $code, string $reason = ''): void
    190             {
+   191    61x          if (!$this->closed()) {
+   192    41x              $this->core->close($code, $reason);
+   193    41x              $this->flush();
    194                 }
    195
+   196    61x          $this->datagrams->close();
    197             }
    198
    199             #[Override]
+   200   239x      public function closed(): bool
    201             {
+   202   239x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    203             }
    204
+   205   242x      private function receiving(): Core
    206             {
+   207   242x          if ($this->failure instanceof Failure) {
+   208     1x              throw $this->failure;
    209                 }
    210
+   211   241x          return $this->core;
    212             }
    213
+   214   273x      private function live(): Core
    215             {
+   216   273x          $failure = $this->failure ?? $this->core->failure();
    217
+   218   273x          if ($failure instanceof Failure) {
+   219    53x              throw $failure;
    220                 }
    221
+   222   273x          return $this->core;
    223             }
    224
    225             /**
    226              * @template T
    227              *
    228              * @param T $result
    229              *
    230              * @return T
    231              */
+   232   244x      private function flushed(mixed $result): mixed
    233             {
+   234   244x          $this->flush();
+   235   244x          $this->live();
    236
+   237   244x          return $result;
    238             }
    239
+   240   274x      private function flush(): void
    241             {
+   242   274x          $now = hrtime(true);
    243
    244                 try {
+   245   274x              while (($datagram = $this->core->transmit($now)) !== null) {
+   246   274x                  $this->datagrams->send($datagram);
    247                     }
+   248     7x          } catch (Failure $unreachable) {
+   249     6x              $this->unreachable($unreachable);
    250                 }
    251             }
    252
+   253    12x      private function unreachable(Failure $unreachable): void
    254             {
+   255    12x          if (!$this->core->failure() instanceof Failure && !$this->core->established()) {
+   256     5x              $this->failure = $unreachable;
    257                 }
    258             }
    259         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
