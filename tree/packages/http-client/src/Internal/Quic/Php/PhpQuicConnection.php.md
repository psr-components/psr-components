[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 61 of 61.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `999cced`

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
      7         use Closure;
      8         use Override;
      9         use PsrComponents\Http\Client\Internal\Io\Failure;
     10         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     11         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     12         use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
     13         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     14         use PsrComponents\Http\Client\Tls;
     15
     16         /**
     17          * @internal
     18          */
     19         final class PhpQuicConnection implements QuicConnection
     20         {
     21             private const int CONNECTION_ID_LENGTH = 8;
     22
     23             private const int DATAGRAMS_PER_PROCESS = 64;
     24
     25             private ?Failure $failure = null;
     26
+    27    26x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     28
     29             /**
     30              * @param list<string> $alpn
     31              * @param (Closure(string, int): Datagrams)|null $datagrams
     32              */
+    33    27x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null): self
     34             {
+    35    27x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
+    36    26x          $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    37    26x          $local = TransportParameters::client($scid);
+    38    26x          $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect());
+    39    26x          $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid), $transport);
+    40    26x          $connection->flush();
     41
+    42    26x          return $connection;
     43             }
     44
     45             #[Override]
+    46    25x      public function socket()
     47             {
+    48    25x          return $this->datagrams->socket();
     49             }
     50
     51             #[Override]
+    52    25x      public function nextTimer(): ?float
     53             {
+    54    25x          $timer = $this->live()->timer();
     55
+    56    24x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     57             }
     58
     59             #[Override]
+    60    26x      public function process(): void
     61             {
+    62    26x          $core = $this->live();
+    63    26x          $now = hrtime(true);
     64
     65                 try {
+    66    26x              for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS && ($datagram = $this->datagrams->receive()) !== null; ++$handled) {
+    67    24x                  $core->receive($datagram, $now);
     68                     }
+    69     3x          } catch (Failure $unreachable) {
+    70     3x              $this->unreachable($unreachable);
+    71     3x              $this->live();
     72                 }
     73
+    74    25x          $timer = $core->timer();
     75
+    76    25x          if ($timer !== null && $timer <= $now) {
+    77    21x              $core->expire($now);
     78                 }
     79
+    80    25x          $this->flush();
+    81    25x          $this->live();
     82             }
     83
     84             #[Override]
+    85    26x      public function established(): bool
     86             {
+    87    26x          return $this->live()->established();
     88             }
     89
     90             #[Override]
+    91     7x      public function alpn(): string
     92             {
+    93     7x          return $this->live()->alpn();
     94             }
     95
     96             #[Override]
+    97    14x      public function openBidirectional(): ?int
     98             {
+    99    14x          return $this->flushed($this->live()->openBidirectional());
    100             }
    101
    102             #[Override]
+   103     7x      public function openUnidirectional(): ?int
    104             {
+   105     7x          return $this->flushed($this->live()->openUnidirectional());
    106             }
    107
    108             #[Override]
+   109    13x      public function write(int $stream, string $bytes, bool $fin = false): int
    110             {
+   111    13x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    112             }
    113
    114             #[Override]
+   115     7x      public function writable(int $stream): int
    116             {
+   117     7x          return $this->live()->writable($stream);
    118             }
    119
    120             #[Override]
+   121    14x      public function read(int $stream): string
    122             {
+   123    14x          $bytes = $this->receiving()->read($stream);
+   124     8x          $this->flush();
    125
+   126     8x          return $bytes;
    127             }
    128
    129             #[Override]
+   130    13x      public function finished(int $stream): bool
    131             {
+   132    13x          return $this->receiving()->finished($stream);
    133             }
    134
    135             #[Override]
+   136    10x      public function incoming(): array
    137             {
+   138    10x          return $this->receiving()->incoming();
    139             }
    140
    141             #[Override]
+   142     9x      public function resetReceived(int $stream): ?int
    143             {
+   144     9x          return $this->receiving()->resetReceived($stream);
    145             }
    146
    147             #[Override]
+   148     7x      public function stopReceived(int $stream): ?int
    149             {
+   150     7x          return $this->live()->stopReceived($stream);
    151             }
    152
    153             #[Override]
+   154     7x      public function reset(int $stream, int $code): void
    155             {
+   156     7x          $this->live()->reset($stream, $code);
+   157     1x          $this->flushed(null);
    158             }
    159
    160             #[Override]
+   161     7x      public function stop(int $stream, int $code): void
    162             {
+   163     7x          $this->live()->stop($stream, $code);
+   164     1x          $this->flushed(null);
    165             }
    166
    167             #[Override]
+   168     4x      public function close(int $code, string $reason = ''): void
    169             {
+   170     4x          if (!$this->closed()) {
+   171     3x              $this->core->close($code, $reason);
+   172     3x              $this->flush();
    173                 }
    174             }
    175
    176             #[Override]
+   177    11x      public function closed(): bool
    178             {
+   179    11x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    180             }
    181
+   182    15x      private function receiving(): Core
    183             {
+   184    15x          if ($this->failure instanceof Failure) {
+   185     1x              throw $this->failure;
    186                 }
    187
+   188    14x          return $this->core;
    189             }
    190
+   191    26x      private function live(): Core
    192             {
+   193    26x          $failure = $this->failure ?? $this->core->failure();
    194
+   195    26x          if ($failure instanceof Failure) {
+   196    12x              throw $failure;
    197                 }
    198
+   199    26x          return $this->core;
    200             }
    201
    202             /**
    203              * @template T
    204              *
    205              * @param T $result
    206              *
    207              * @return T
    208              */
+   209    14x      private function flushed(mixed $result): mixed
    210             {
+   211    14x          $this->flush();
+   212    14x          $this->live();
    213
+   214    14x          return $result;
    215             }
    216
+   217    26x      private function flush(): void
    218             {
+   219    26x          $now = hrtime(true);
    220
    221                 try {
+   222    26x              while (($datagram = $this->core->transmit($now)) !== null) {
+   223    26x                  $this->datagrams->send($datagram);
    224                     }
+   225     6x          } catch (Failure $unreachable) {
+   226     6x              $this->unreachable($unreachable);
    227                 }
    228             }
    229
+   230     8x      private function unreachable(Failure $unreachable): void
    231             {
+   232     8x          if (!$this->core->failure() instanceof Failure && !$this->core->established()) {
+   233     1x              $this->failure = $unreachable;
    234                 }
    235             }
    236         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
