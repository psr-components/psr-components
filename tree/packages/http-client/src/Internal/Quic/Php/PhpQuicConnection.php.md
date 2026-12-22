[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 68 of 68.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#57 feat\(http-client\): Http3::Negotiate with Alt-Svc](https://github.com/psr-components/psr-components/pull/57) |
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
+    28   312x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     29
     30             /**
     31              * @param list<string> $alpn
     32              * @param (Closure(string, int): Datagrams)|null $datagrams
     33              * @param (Closure(int): string)|null $applicationError
     34              */
+    35   313x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null): self
     36             {
+    37   313x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
     38
     39                 try {
+    40   312x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    41   312x              $local = TransportParameters::client($scid);
+    42   312x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect());
+    43   312x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, null, $applicationError), $transport);
+    44   312x              $connection->flush();
+    45     1x          } catch (Throwable $error) {
+    46     1x              $transport->close();
     47
+    48     1x              throw $error;
     49                 }
     50
+    51   311x          return $connection;
     52             }
     53
     54             #[Override]
+    55   303x      public function socket()
     56             {
+    57   303x          return $this->datagrams->socket();
     58             }
     59
     60             #[Override]
+    61   303x      public function nextTimer(): ?float
     62             {
+    63   303x          $timer = $this->live()->timer();
     64
+    65   302x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     66             }
     67
     68             #[Override]
+    69   311x      public function process(): void
     70             {
+    71   311x          $core = $this->live();
+    72   311x          $now = hrtime(true);
     73
     74                 try {
+    75   311x              for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS && ($datagram = $this->datagrams->receive()) !== null; ++$handled) {
+    76   292x                  $core->receive($datagram, $now);
     77                     }
+    78    10x          } catch (Failure $unreachable) {
+    79    10x              $this->unreachable($unreachable);
+    80    10x              $this->live();
     81                 }
     82
+    83   303x          $timer = $core->timer();
     84
+    85   303x          if ($timer !== null && $timer <= $now) {
+    86   284x              $core->expire($now);
     87                 }
     88
+    89   303x          $this->flush();
+    90   303x          $this->live();
     91             }
     92
     93             #[Override]
+    94   311x      public function established(): bool
     95             {
+    96   311x          return $this->live()->established();
     97             }
     98
     99             #[Override]
+   100    19x      public function answered(): bool
    101             {
+   102    19x          return $this->core->answered();
    103             }
    104
    105             #[Override]
+   106     7x      public function alpn(): string
    107             {
+   108     7x          return $this->live()->alpn();
    109             }
    110
    111             #[Override]
+   112   255x      public function openBidirectional(): ?int
    113             {
+   114   255x          return $this->flushed($this->live()->openBidirectional());
    115             }
    116
    117             #[Override]
+   118   231x      public function availableBidirectional(): int
    119             {
+   120   231x          return $this->live()->availableBidirectional();
    121             }
    122
    123             #[Override]
+   124   235x      public function openUnidirectional(): ?int
    125             {
+   126   235x          return $this->flushed($this->live()->openUnidirectional());
    127             }
    128
    129             #[Override]
+   130   255x      public function write(int $stream, string $bytes, bool $fin = false): int
    131             {
+   132   255x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    133             }
    134
    135             #[Override]
+   136    17x      public function writable(int $stream): int
    137             {
+   138    17x          return $this->live()->writable($stream);
    139             }
    140
    141             #[Override]
+   142   252x      public function read(int $stream): string
    143             {
+   144   252x          $bytes = $this->receiving()->read($stream);
+   145   246x          $this->flush();
    146
+   147   246x          return $bytes;
    148             }
    149
    150             #[Override]
+   151   248x      public function finished(int $stream): bool
    152             {
+   153   248x          return $this->receiving()->finished($stream);
    154             }
    155
    156             #[Override]
+   157   239x      public function incoming(): array
    158             {
+   159   239x          return $this->receiving()->incoming();
    160             }
    161
    162             #[Override]
+   163   236x      public function resetReceived(int $stream): ?int
    164             {
+   165   236x          return $this->receiving()->resetReceived($stream);
    166             }
    167
    168             #[Override]
+   169   236x      public function stopReceived(int $stream): ?int
    170             {
+   171   236x          return $this->live()->stopReceived($stream);
    172             }
    173
    174             #[Override]
+   175    42x      public function reset(int $stream, int $code): void
    176             {
+   177    42x          $this->live()->reset($stream, $code);
+   178    36x          $this->flushed(null);
    179             }
    180
    181             #[Override]
+   182    45x      public function stop(int $stream, int $code): void
    183             {
+   184    45x          $this->live()->stop($stream, $code);
+   185    39x          $this->flushed(null);
    186             }
    187
    188             #[Override]
+   189   226x      public function keepAlive(bool $on): void
    190             {
+   191   226x          $this->core->keepAlive($on);
    192             }
    193
    194             #[Override]
+   195    90x      public function close(int $code, string $reason = ''): void
    196             {
+   197    90x          if (!$this->closed()) {
+   198    59x              $this->core->close($code, $reason);
+   199    59x              $this->flush();
    200                 }
    201
+   202    90x          $this->datagrams->close();
    203             }
    204
    205             #[Override]
+   206   277x      public function closed(): bool
    207             {
+   208   277x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    209             }
    210
+   211   255x      private function receiving(): Core
    212             {
+   213   255x          if ($this->failure instanceof Failure) {
+   214     1x              throw $this->failure;
    215                 }
    216
+   217   254x          return $this->core;
    218             }
    219
+   220   311x      private function live(): Core
    221             {
+   222   311x          $failure = $this->failure ?? $this->core->failure();
    223
+   224   311x          if ($failure instanceof Failure) {
+   225    70x              throw $failure;
    226                 }
    227
+   228   311x          return $this->core;
    229             }
    230
    231             /**
    232              * @template T
    233              *
    234              * @param T $result
    235              *
    236              * @return T
    237              */
+   238   257x      private function flushed(mixed $result): mixed
    239             {
+   240   257x          $this->flush();
+   241   257x          $this->live();
    242
+   243   257x          return $result;
    244             }
    245
+   246   312x      private function flush(): void
    247             {
+   248   312x          $now = hrtime(true);
    249
    250                 try {
+   251   312x              while (($datagram = $this->core->transmit($now)) !== null) {
+   252   312x                  $this->datagrams->send($datagram);
    253                     }
+   254     7x          } catch (Failure $unreachable) {
+   255     6x              $this->unreachable($unreachable);
    256                 }
    257             }
    258
+   259    15x      private function unreachable(Failure $unreachable): void
    260             {
+   261    15x          if (!$this->core->failure() instanceof Failure && !$this->core->established()) {
+   262     8x              $this->failure = $unreachable;
    263                 }
    264             }
    265         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
