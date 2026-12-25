[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 75 of 75.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `2eb68e9`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-22 | no change | 100.0% | [#58 fix\(http-client\): keep responses through a QUIC stateless reset and notice an unreachable server](https://github.com/psr-components/psr-components/pull/58) |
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
     14         use PsrComponents\Http\Client\NetworkFailure;
     15         use PsrComponents\Http\Client\Tls;
     16         use Throwable;
     17
     18         /**
     19          * @internal
     20          */
     21         final class PhpQuicConnection implements QuicConnection
     22         {
     23             private const int CONNECTION_ID_LENGTH = 8;
     24
     25             private const int DATAGRAMS_PER_PROCESS = 64;
     26
     27             private ?Failure $failure = null;
     28
+    29   421x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     30
     31             /**
     32              * @param list<string> $alpn
     33              * @param (Closure(string, int): Datagrams)|null $datagrams
     34              * @param (Closure(int): string)|null $applicationError
     35              */
+    36   428x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
     37             {
+    38   428x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
     39
     40                 try {
+    41   421x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    42   421x              $local = TransportParameters::client($scid);
+    43   421x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
+    44   421x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null, $interop?->integrityLimit), $transport);
+    45   421x              $connection->flush();
+    46     1x          } catch (Throwable $error) {
+    47     1x              $transport->close();
     48
+    49     1x              throw $error;
     50                 }
     51
+    52   420x          return $connection;
     53             }
     54
     55             #[Override]
+    56   404x      public function socket()
     57             {
+    58   404x          return $this->datagrams->socket();
     59             }
     60
     61             #[Override]
+    62   404x      public function nextTimer(): ?float
     63             {
+    64   404x          $timer = $this->live()->timer();
     65
+    66   403x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     67             }
     68
     69             #[Override]
+    70   416x      public function process(): void
     71             {
+    72   416x          $core = $this->live();
+    73   416x          $now = hrtime(true);
     74
+    75   416x          for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
     76                     try {
+    77   416x                  $datagram = $this->datagrams->receive();
+    78    20x              } catch (Failure $unreachable) {
+    79    20x                  $this->unreachable($unreachable);
+    80    20x                  $this->live();
     81
+    82    11x                  continue;
     83                     }
     84
+    85   408x              if ($datagram === null) {
+    86   407x                  break;
     87                     }
     88
+    89   397x              $core->receive($datagram, $now);
     90                 }
     91
+    92   408x          $timer = $core->timer();
     93
+    94   408x          if ($timer !== null && $timer <= $now) {
+    95   383x              $core->expire($now);
     96                 }
     97
+    98   408x          $this->flush();
+    99   408x          $this->live();
    100             }
    101
    102             #[Override]
+   103   416x      public function established(): bool
    104             {
+   105   416x          return $this->live()->established();
    106             }
    107
    108             #[Override]
+   109    33x      public function answered(): bool
    110             {
+   111    33x          return $this->core->answered();
    112             }
    113
    114             #[Override]
+   115    13x      public function alpn(): string
    116             {
+   117    13x          return $this->live()->alpn();
    118             }
    119
    120             #[Override]
+   121   340x      public function openBidirectional(): ?int
    122             {
+   123   340x          return $this->flushed($this->live()->openBidirectional());
    124             }
    125
    126             #[Override]
+   127   273x      public function availableBidirectional(): int
    128             {
+   129   273x          return $this->live()->availableBidirectional();
    130             }
    131
    132             #[Override]
+   133   283x      public function openUnidirectional(): ?int
    134             {
+   135   283x          return $this->flushed($this->live()->openUnidirectional());
    136             }
    137
    138             #[Override]
+   139   340x      public function write(int $stream, string $bytes, bool $fin = false): int
    140             {
+   141   340x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    142             }
    143
    144             #[Override]
+   145    31x      public function writable(int $stream): int
    146             {
+   147    31x          return $this->live()->writable($stream);
    148             }
    149
    150             #[Override]
+   151   336x      public function read(int $stream): string
    152             {
+   153   336x          $bytes = $this->receiving()->read($stream);
+   154   324x          $this->flush();
    155
+   156   324x          return $bytes;
    157             }
    158
    159             #[Override]
+   160   327x      public function finished(int $stream): bool
    161             {
+   162   327x          return $this->receiving()->finished($stream);
    163             }
    164
    165             #[Override]
+   166   289x      public function incoming(): array
    167             {
+   168   289x          return $this->receiving()->incoming();
    169             }
    170
    171             #[Override]
+   172   302x      public function resetReceived(int $stream): ?int
    173             {
+   174   302x          return $this->receiving()->resetReceived($stream);
    175             }
    176
    177             #[Override]
+   178   283x      public function stopReceived(int $stream): ?int
    179             {
+   180   283x          return $this->live()->stopReceived($stream);
    181             }
    182
    183             #[Override]
+   184    61x      public function reset(int $stream, int $code): void
    185             {
+   186    61x          $this->live()->reset($stream, $code);
+   187    49x          $this->flushed(null);
    188             }
    189
    190             #[Override]
+   191    61x      public function stop(int $stream, int $code): void
    192             {
+   193    61x          $this->live()->stop($stream, $code);
+   194    49x          $this->flushed(null);
    195             }
    196
    197             #[Override]
+   198   272x      public function keepAlive(bool $on): void
    199             {
+   200   272x          $this->core->keepAlive($on);
    201             }
    202
    203             #[Override]
+   204   133x      public function close(int $code, string $reason = ''): void
    205             {
+   206   133x          if (!$this->closed()) {
+   207    96x              $this->core->close($code, $reason);
+   208    96x              $this->flush();
    209                 }
    210
+   211   133x          $this->datagrams->close();
    212             }
    213
    214             #[Override]
+   215   366x      public function closed(): bool
    216             {
+   217   366x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    218             }
    219
+   220   339x      private function receiving(): Core
    221             {
+   222   339x          if ($this->failure instanceof Failure) {
+   223     3x              throw $this->failure;
    224                 }
    225
+   226   336x          return $this->core;
    227             }
    228
+   229   417x      private function live(): Core
    230             {
+   231   417x          $failure = $this->failure ?? $this->core->failure();
    232
+   233   417x          if ($failure instanceof Failure) {
+   234    93x              throw $failure;
    235                 }
    236
+   237   417x          return $this->core;
    238             }
    239
    240             /**
    241              * @template T
    242              *
    243              * @param T $result
    244              *
    245              * @return T
    246              */
+   247   340x      private function flushed(mixed $result): mixed
    248             {
+   249   340x          $this->flush();
+   250   340x          $this->live();
    251
+   252   340x          return $result;
    253             }
    254
+   255   421x      private function flush(): void
    256             {
+   257   421x          $now = hrtime(true);
    258
    259                 try {
+   260   421x              while (($datagram = $this->core->transmit($now)) !== null) {
+   261   421x                  $this->datagrams->send($datagram);
    262                     }
+   263    17x          } catch (Failure $unreachable) {
+   264    16x              $this->unreachable($unreachable);
    265                 }
    266             }
    267
+   268    33x      private function unreachable(Failure $unreachable): void
    269             {
+   270    33x          if ($this->core->failure() instanceof Failure) {
+   271     5x              return;
    272                 }
    273
+   274    28x          if ($unreachable->failure === NetworkFailure::Connect && $this->core->answered()) {
+   275    18x              $this->core->unreachable();
    276                 } else {
+   277    11x              $this->failure = $unreachable;
    278                 }
    279             }
    280         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
