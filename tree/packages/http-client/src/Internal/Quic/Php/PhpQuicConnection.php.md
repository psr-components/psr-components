[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 76 of 76.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bffd0d35987cbdc057bfc1f38c8ffa148a41ad88/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `bffd0d3`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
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
+    29   435x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     30
     31             /**
     32              * @param list<string> $alpn
     33              * @param (Closure(string, int): Datagrams)|null $datagrams
     34              * @param (Closure(int): string)|null $applicationError
     35              */
+    36   442x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
     37             {
+    38   442x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
     39
     40                 try {
+    41   435x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    42   435x              $local = TransportParameters::client($scid);
+    43   435x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
+    44   435x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null, $interop?->integrityLimit), $transport);
+    45   435x              $connection->flush();
+    46     1x          } catch (Throwable $error) {
+    47     1x              $transport->close();
     48
+    49     1x              throw $error;
     50                 }
     51
+    52   434x          return $connection;
     53             }
     54
     55             #[Override]
+    56   418x      public function socket()
     57             {
+    58   418x          return $this->datagrams->socket();
     59             }
     60
     61             #[Override]
+    62   418x      public function nextTimer(): ?float
     63             {
+    64   418x          $timer = $this->live()->timer();
     65
+    66   417x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     67             }
     68
     69             #[Override]
+    70   430x      public function process(): void
     71             {
+    72   430x          $core = $this->live();
+    73   430x          $now = hrtime(true);
     74
+    75   430x          for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
     76                     try {
+    77   430x                  $datagram = $this->datagrams->receive();
+    78    21x              } catch (Failure $unreachable) {
+    79    21x                  $this->unreachable($unreachable);
+    80    21x                  $this->live();
     81
+    82    12x                  continue;
     83                     }
     84
+    85   422x              if ($datagram === null) {
+    86   421x                  break;
     87                     }
     88
+    89   411x              $core->receive($datagram, $now);
     90                 }
     91
+    92   422x          $timer = $core->timer();
     93
+    94   422x          if ($timer !== null && $timer <= $now) {
+    95   397x              $core->expire($now);
     96                 }
     97
+    98   422x          $this->flush();
+    99   422x          $this->live();
    100             }
    101
    102             #[Override]
+   103   429x      public function established(): bool
    104             {
+   105   429x          return $this->live()->established();
    106             }
    107
    108             #[Override]
+   109    34x      public function answered(): bool
    110             {
+   111    34x          return $this->core->answered();
    112             }
    113
    114             #[Override]
+   115    13x      public function alpn(): string
    116             {
+   117    13x          return $this->live()->alpn();
    118             }
    119
    120             #[Override]
+   121   353x      public function openBidirectional(): ?int
    122             {
+   123   353x          return $this->flushed($this->live()->openBidirectional());
    124             }
    125
    126             #[Override]
+   127   284x      public function availableBidirectional(): int
    128             {
+   129   284x          return $this->live()->availableBidirectional();
    130             }
    131
    132             #[Override]
+   133   294x      public function openUnidirectional(): ?int
    134             {
+   135   294x          return $this->flushed($this->live()->openUnidirectional());
    136             }
    137
    138             #[Override]
+   139   353x      public function write(int $stream, string $bytes, bool $fin = false): int
    140             {
+   141   353x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    142             }
    143
    144             #[Override]
+   145    32x      public function writable(int $stream): int
    146             {
+   147    32x          return $this->live()->writable($stream);
    148             }
    149
    150             #[Override]
+   151   347x      public function read(int $stream): string
    152             {
+   153   347x          $bytes = $this->receiving()->read($stream);
+   154   335x          $this->flush();
    155
+   156   335x          return $bytes;
    157             }
    158
    159             #[Override]
+   160   338x      public function finished(int $stream): bool
    161             {
+   162   338x          return $this->receiving()->finished($stream);
    163             }
    164
    165             #[Override]
+   166   300x      public function incoming(): array
    167             {
+   168   300x          return $this->receiving()->incoming();
    169             }
    170
    171             #[Override]
+   172   314x      public function resetReceived(int $stream): ?int
    173             {
+   174   314x          return $this->receiving()->resetReceived($stream);
    175             }
    176
    177             #[Override]
+   178    28x      public function resetFinalSize(int $stream): ?int
    179             {
+   180    28x          return $this->receiving()->resetFinalSize($stream);
    181             }
    182
    183             #[Override]
+   184   294x      public function stopReceived(int $stream): ?int
    185             {
+   186   294x          return $this->live()->stopReceived($stream);
    187             }
    188
    189             #[Override]
+   190    62x      public function reset(int $stream, int $code): void
    191             {
+   192    62x          $this->live()->reset($stream, $code);
+   193    50x          $this->flushed(null);
    194             }
    195
    196             #[Override]
+   197    62x      public function stop(int $stream, int $code): void
    198             {
+   199    62x          $this->live()->stop($stream, $code);
+   200    50x          $this->flushed(null);
    201             }
    202
    203             #[Override]
+   204   283x      public function keepAlive(bool $on): void
    205             {
+   206   283x          $this->core->keepAlive($on);
    207             }
    208
    209             #[Override]
+   210   133x      public function close(int $code, string $reason = ''): void
    211             {
+   212   133x          if (!$this->closed()) {
+   213    96x              $this->core->close($code, $reason);
+   214    96x              $this->flush();
    215                 }
    216
+   217   133x          $this->datagrams->close();
    218             }
    219
    220             #[Override]
+   221   377x      public function closed(): bool
    222             {
+   223   377x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    224             }
    225
+   226   351x      private function receiving(): Core
    227             {
+   228   351x          if ($this->failure instanceof Failure) {
+   229     3x              throw $this->failure;
    230                 }
    231
+   232   348x          return $this->core;
    233             }
    234
+   235   431x      private function live(): Core
    236             {
+   237   431x          $failure = $this->failure ?? $this->core->failure();
    238
+   239   431x          if ($failure instanceof Failure) {
+   240    95x              throw $failure;
    241                 }
    242
+   243   431x          return $this->core;
    244             }
    245
    246             /**
    247              * @template T
    248              *
    249              * @param T $result
    250              *
    251              * @return T
    252              */
+   253   353x      private function flushed(mixed $result): mixed
    254             {
+   255   353x          $this->flush();
+   256   353x          $this->live();
    257
+   258   353x          return $result;
    259             }
    260
+   261   435x      private function flush(): void
    262             {
+   263   435x          $now = hrtime(true);
    264
    265                 try {
+   266   435x              while (($datagram = $this->core->transmit($now)) !== null) {
+   267   435x                  $this->datagrams->send($datagram);
    268                     }
+   269    17x          } catch (Failure $unreachable) {
+   270    16x              $this->unreachable($unreachable);
    271                 }
    272             }
    273
+   274    34x      private function unreachable(Failure $unreachable): void
    275             {
+   276    34x          if ($this->core->failure() instanceof Failure) {
+   277     5x              return;
    278                 }
    279
+   280    29x          if ($unreachable->failure === NetworkFailure::Connect && $this->core->answered()) {
+   281    19x              $this->core->unreachable();
    282                 } else {
+   283    11x              $this->failure = $unreachable;
    284                 }
    285             }
    286         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
