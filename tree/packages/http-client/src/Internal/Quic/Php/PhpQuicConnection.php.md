[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 77 of 77.

[View on GitHub](https://github.com/psr-components/psr-components/blob/4bbf6c8df552264a0161bcde2da7313c4179fd16/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `4bbf6c8`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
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
+    28   450x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     29
     30             /**
     31              * @param list<string> $alpn
     32              * @param (Closure(string, int): Datagrams)|null $datagrams
     33              * @param (Closure(int): string)|null $applicationError
     34              */
+    35   457x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
     36             {
+    37   457x          $transport = ($datagrams ?? UdpDatagrams::open(...))($host, $port);
     38
+    39   450x          $connected = false;
     40
     41                 try {
+    42   450x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    43   450x              $local = TransportParameters::client($scid);
+    44   450x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
+    45   450x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null, $interop?->integrityLimit), $transport);
+    46   450x              $connection->flush();
+    47   448x              $connected = true;
     48                 } finally {
+    49   450x              if (!$connected) {
+    50     2x                  $transport->close();
     51                     }
     52                 }
     53
+    54   448x          return $connection;
     55             }
     56
     57             #[Override]
+    58   430x      public function socket()
     59             {
+    60   430x          return $this->datagrams->socket();
     61             }
     62
     63             #[Override]
+    64   430x      public function nextTimer(): ?float
     65             {
+    66   430x          $timer = $this->live()->timer();
     67
+    68   429x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     69             }
     70
     71             #[Override]
+    72   444x      public function process(): void
     73             {
+    74   444x          $core = $this->live();
+    75   444x          $now = hrtime(true);
     76
+    77   444x          for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
     78                     try {
+    79   444x                  $datagram = $this->datagrams->receive();
+    80    23x              } catch (Failure $unreachable) {
+    81    23x                  $this->unreachable($unreachable);
+    82    23x                  $this->live();
     83
+    84    12x                  continue;
     85                     }
     86
+    87   434x              if ($datagram === null) {
+    88   433x                  break;
     89                     }
     90
+    91   419x              $core->receive($datagram, $now);
     92                 }
     93
+    94   434x          $timer = $core->timer();
     95
+    96   434x          if ($timer !== null && $timer <= $now) {
+    97   405x              $core->expire($now);
     98                 }
     99
+   100   434x          $this->flush();
+   101   434x          $this->live();
    102             }
    103
    104             #[Override]
+   105   443x      public function established(): bool
    106             {
+   107   443x          return $this->live()->established();
    108             }
    109
    110             #[Override]
+   111    38x      public function answered(): bool
    112             {
+   113    38x          return $this->core->answered();
    114             }
    115
    116             #[Override]
+   117    13x      public function alpn(): string
    118             {
+   119    13x          return $this->live()->alpn();
    120             }
    121
    122             #[Override]
+   123   359x      public function openBidirectional(): ?int
    124             {
+   125   359x          return $this->flushed($this->live()->openBidirectional());
    126             }
    127
    128             #[Override]
+   129   291x      public function availableBidirectional(): int
    130             {
+   131   291x          return $this->live()->availableBidirectional();
    132             }
    133
    134             #[Override]
+   135   301x      public function openUnidirectional(): ?int
    136             {
+   137   301x          return $this->flushed($this->live()->openUnidirectional());
    138             }
    139
    140             #[Override]
+   141   360x      public function write(int $stream, string $bytes, bool $fin = false): int
    142             {
+   143   360x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    144             }
    145
    146             #[Override]
+   147    32x      public function writable(int $stream): int
    148             {
+   149    32x          return $this->live()->writable($stream);
    150             }
    151
    152             #[Override]
+   153   353x      public function read(int $stream): string
    154             {
+   155   353x          $bytes = $this->receiving()->read($stream);
+   156   341x          $this->flush();
    157
+   158   341x          return $bytes;
    159             }
    160
    161             #[Override]
+   162   344x      public function finished(int $stream): bool
    163             {
+   164   344x          return $this->receiving()->finished($stream);
    165             }
    166
    167             #[Override]
+   168   307x      public function incoming(): array
    169             {
+   170   307x          return $this->receiving()->incoming();
    171             }
    172
    173             #[Override]
+   174   320x      public function resetReceived(int $stream): ?int
    175             {
+   176   320x          return $this->receiving()->resetReceived($stream);
    177             }
    178
    179             #[Override]
+   180    28x      public function resetFinalSize(int $stream): ?int
    181             {
+   182    28x          return $this->receiving()->resetFinalSize($stream);
    183             }
    184
    185             #[Override]
+   186   301x      public function stopReceived(int $stream): ?int
    187             {
+   188   301x          return $this->live()->stopReceived($stream);
    189             }
    190
    191             #[Override]
+   192    67x      public function reset(int $stream, int $code): void
    193             {
+   194    67x          $this->live()->reset($stream, $code);
+   195    55x          $this->flushed(null);
    196             }
    197
    198             #[Override]
+   199    67x      public function stop(int $stream, int $code): void
    200             {
+   201    67x          $this->live()->stop($stream, $code);
+   202    55x          $this->flushed(null);
    203             }
    204
    205             #[Override]
+   206   289x      public function keepAlive(bool $on): void
    207             {
+   208   289x          $this->core->keepAlive($on);
    209             }
    210
    211             #[Override]
+   212   141x      public function close(int $code, string $reason = ''): void
    213             {
+   214   141x          if (!$this->closed()) {
+   215   102x              $this->core->close($code, $reason);
+   216   102x              $this->flush();
    217                 }
    218
+   219   141x          $this->datagrams->close();
    220             }
    221
    222             #[Override]
+   223   390x      public function closed(): bool
    224             {
+   225   390x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    226             }
    227
+   228   358x      private function receiving(): Core
    229             {
+   230   358x          if ($this->failure instanceof Failure) {
+   231     3x              throw $this->failure;
    232                 }
    233
+   234   355x          return $this->core;
    235             }
    236
+   237   445x      private function live(): Core
    238             {
+   239   445x          $failure = $this->failure ?? $this->core->failure();
    240
+   241   445x          if ($failure instanceof Failure) {
+   242    92x              throw $failure;
    243                 }
    244
+   245   445x          return $this->core;
    246             }
    247
    248             /**
    249              * @template T
    250              *
    251              * @param T $result
    252              *
    253              * @return T
    254              */
+   255   360x      private function flushed(mixed $result): mixed
    256             {
+   257   360x          $this->flush();
+   258   360x          $this->live();
    259
+   260   360x          return $result;
    261             }
    262
+   263   450x      private function flush(): void
    264             {
+   265   450x          $now = hrtime(true);
    266
    267                 try {
+   268   450x              while (($datagram = $this->core->transmit($now)) !== null) {
+   269   450x                  $this->datagrams->send($datagram);
    270                     }
+   271    18x          } catch (Failure $unreachable) {
+   272    16x              $this->unreachable($unreachable);
    273                 }
    274             }
    275
+   276    36x      private function unreachable(Failure $unreachable): void
    277             {
+   278    36x          if ($this->core->failure() instanceof Failure) {
+   279     5x              return;
    280                 }
    281
+   282    31x          if ($unreachable->failure === NetworkFailure::Connect && $this->core->answered()) {
+   283    19x              $this->core->unreachable();
    284                 } else {
+   285    13x              $this->failure = $unreachable;
    286                 }
    287             }
    288         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
