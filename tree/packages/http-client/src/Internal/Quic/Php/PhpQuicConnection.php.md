[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 75 of 75.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `e0a16b1`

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
+    28   389x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     29
     30             /**
     31              * @param list<string> $alpn
     32              * @param (Closure(string, int): Datagrams)|null $datagrams
     33              * @param (Closure(int): string)|null $applicationError
     34              */
+    35   390x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
     36             {
+    37   390x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
     38
     39                 try {
+    40   389x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    41   389x              $local = TransportParameters::client($scid);
+    42   389x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
+    43   389x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null), $transport);
+    44   389x              $connection->flush();
+    45     1x          } catch (Throwable $error) {
+    46     1x              $transport->close();
     47
+    48     1x              throw $error;
     49                 }
     50
+    51   388x          return $connection;
     52             }
     53
     54             #[Override]
+    55   372x      public function socket()
     56             {
+    57   372x          return $this->datagrams->socket();
     58             }
     59
     60             #[Override]
+    61   372x      public function nextTimer(): ?float
     62             {
+    63   372x          $timer = $this->live()->timer();
     64
+    65   371x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     66             }
     67
     68             #[Override]
+    69   384x      public function process(): void
     70             {
+    71   384x          $core = $this->live();
+    72   384x          $now = hrtime(true);
     73
+    74   384x          for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
     75                     try {
+    76   384x                  $datagram = $this->datagrams->receive();
+    77    17x              } catch (Failure $unreachable) {
+    78    17x                  $this->unreachable($unreachable);
+    79    17x                  $this->live();
     80
+    81     9x                  continue;
     82                     }
     83
+    84   376x              if ($datagram === null) {
+    85   375x                  break;
     86                     }
     87
+    88   365x              $core->receive($datagram, $now);
     89                 }
     90
+    91   376x          $timer = $core->timer();
     92
+    93   376x          if ($timer !== null && $timer <= $now) {
+    94   352x              $core->expire($now);
     95                 }
     96
+    97   376x          $this->flush();
+    98   376x          $this->live();
     99             }
    100
    101             #[Override]
+   102   384x      public function established(): bool
    103             {
+   104   384x          return $this->live()->established();
    105             }
    106
    107             #[Override]
+   108    28x      public function answered(): bool
    109             {
+   110    28x          return $this->core->answered();
    111             }
    112
    113             #[Override]
+   114     9x      public function alpn(): string
    115             {
+   116     9x          return $this->live()->alpn();
    117             }
    118
    119             #[Override]
+   120   312x      public function openBidirectional(): ?int
    121             {
+   122   312x          return $this->flushed($this->live()->openBidirectional());
    123             }
    124
    125             #[Override]
+   126   250x      public function availableBidirectional(): int
    127             {
+   128   250x          return $this->live()->availableBidirectional();
    129             }
    130
    131             #[Override]
+   132   256x      public function openUnidirectional(): ?int
    133             {
+   134   256x          return $this->flushed($this->live()->openUnidirectional());
    135             }
    136
    137             #[Override]
+   138   312x      public function write(int $stream, string $bytes, bool $fin = false): int
    139             {
+   140   312x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    141             }
    142
    143             #[Override]
+   144    27x      public function writable(int $stream): int
    145             {
+   146    27x          return $this->live()->writable($stream);
    147             }
    148
    149             #[Override]
+   150   307x      public function read(int $stream): string
    151             {
+   152   307x          $bytes = $this->receiving()->read($stream);
+   153   299x          $this->flush();
    154
+   155   299x          return $bytes;
    156             }
    157
    158             #[Override]
+   159   298x      public function finished(int $stream): bool
    160             {
+   161   298x          return $this->receiving()->finished($stream);
    162             }
    163
    164             #[Override]
+   165   261x      public function incoming(): array
    166             {
+   167   261x          return $this->receiving()->incoming();
    168             }
    169
    170             #[Override]
+   171   274x      public function resetReceived(int $stream): ?int
    172             {
+   173   274x          return $this->receiving()->resetReceived($stream);
    174             }
    175
    176             #[Override]
+   177   256x      public function stopReceived(int $stream): ?int
    178             {
+   179   256x          return $this->live()->stopReceived($stream);
    180             }
    181
    182             #[Override]
+   183    56x      public function reset(int $stream, int $code): void
    184             {
+   185    56x          $this->live()->reset($stream, $code);
+   186    48x          $this->flushed(null);
    187             }
    188
    189             #[Override]
+   190    55x      public function stop(int $stream, int $code): void
    191             {
+   192    55x          $this->live()->stop($stream, $code);
+   193    47x          $this->flushed(null);
    194             }
    195
    196             #[Override]
+   197   246x      public function keepAlive(bool $on): void
    198             {
+   199   246x          $this->core->keepAlive($on);
    200             }
    201
    202             #[Override]
+   203   127x      public function close(int $code, string $reason = ''): void
    204             {
+   205   127x          if (!$this->closed()) {
+   206    92x              $this->core->close($code, $reason);
+   207    92x              $this->flush();
    208                 }
    209
+   210   127x          $this->datagrams->close();
    211             }
    212
    213             #[Override]
+   214   338x      public function closed(): bool
    215             {
+   216   338x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    217             }
    218
+   219   310x      private function receiving(): Core
    220             {
+   221   310x          if ($this->failure instanceof Failure) {
+   222     1x              throw $this->failure;
    223                 }
    224
+   225   309x          return $this->core;
    226             }
    227
+   228   385x      private function live(): Core
    229             {
+   230   385x          $failure = $this->failure ?? $this->core->failure();
    231
+   232   385x          if ($failure instanceof Failure) {
+   233    86x              throw $failure;
    234                 }
    235
+   236   385x          return $this->core;
    237             }
    238
    239             /**
    240              * @template T
    241              *
    242              * @param T $result
    243              *
    244              * @return T
    245              */
+   246   312x      private function flushed(mixed $result): mixed
    247             {
+   248   312x          $this->flush();
+   249   312x          $this->live();
    250
+   251   312x          return $result;
    252             }
    253
+   254   389x      private function flush(): void
    255             {
+   256   389x          $now = hrtime(true);
    257
    258                 try {
+   259   389x              while (($datagram = $this->core->transmit($now)) !== null) {
+   260   389x                  $this->datagrams->send($datagram);
    261                     }
+   262    14x          } catch (Failure $unreachable) {
+   263    13x              $this->unreachable($unreachable);
    264                 }
    265             }
    266
+   267    28x      private function unreachable(Failure $unreachable): void
    268             {
+   269    28x          if ($this->core->failure() instanceof Failure) {
+   270     4x              return;
    271                 }
    272
+   273    24x          if ($this->core->established()) {
+   274    16x              $this->core->unreachable();
    275                 } else {
+   276     9x              $this->failure = $unreachable;
    277                 }
    278             }
    279         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
