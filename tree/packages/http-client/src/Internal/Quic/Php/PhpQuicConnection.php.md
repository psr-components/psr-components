[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 80 of 80.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
     10         use PsrComponents\Http\Client\Internal\Quic\Failures;
     11         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     12         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     13         use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
     14         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     15         use PsrComponents\Http\Client\NetworkFailure;
     16         use PsrComponents\Http\Client\Tls;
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
+    29   461x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     30
     31             /**
     32              * @param list<string> $alpn
     33              * @param (Closure(string, int): Datagrams)|null $datagrams
     34              * @param (Closure(int): string)|null $applicationError
     35              */
+    36   476x      public static function connect(string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
     37             {
+    38   476x          $undialable = Failures::undialable($address, $port);
     39
+    40   476x          if ($undialable instanceof Failure) {
+    41    11x              throw $undialable;
     42                 }
     43
+    44   465x          $transport = ($datagrams ?? UdpDatagrams::open(...))($address, $port);
     45
+    46   461x          $connected = false;
     47
     48                 try {
+    49   461x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    50   461x              $local = TransportParameters::client($scid);
+    51   461x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
+    52   461x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null, $interop?->integrityLimit), $transport);
+    53   461x              $connection->flush();
+    54   459x              $connected = true;
     55                 } finally {
+    56   461x              if (!$connected) {
+    57     2x                  $transport->close();
     58                     }
     59                 }
     60
+    61   459x          return $connection;
     62             }
     63
     64             #[Override]
+    65   439x      public function socket()
     66             {
+    67   439x          return $this->datagrams->socket();
     68             }
     69
     70             #[Override]
+    71   439x      public function nextTimer(): ?float
     72             {
+    73   439x          $timer = $this->live()->timer();
     74
+    75   438x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     76             }
     77
     78             #[Override]
+    79   455x      public function process(): void
     80             {
+    81   455x          $core = $this->live();
+    82   455x          $now = hrtime(true);
     83
+    84   455x          for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
     85                     try {
+    86   455x                  $datagram = $this->datagrams->receive();
+    87    25x              } catch (Failure $unreachable) {
+    88    25x                  $this->unreachable($unreachable);
+    89    25x                  $this->live();
     90
+    91    12x                  continue;
     92                     }
     93
+    94   443x              if ($datagram === null) {
+    95   442x                  break;
     96                     }
     97
+    98   423x              $core->receive($datagram, $now);
     99                 }
    100
+   101   443x          $timer = $core->timer();
    102
+   103   443x          if ($timer !== null && $timer <= $now) {
+   104   409x              $core->expire($now);
    105                 }
    106
+   107   443x          $this->flush();
+   108   443x          $this->live();
    109             }
    110
    111             #[Override]
+   112   454x      public function established(): bool
    113             {
+   114   454x          return $this->live()->established();
    115             }
    116
    117             #[Override]
+   118    42x      public function answered(): bool
    119             {
+   120    42x          return $this->core->answered();
    121             }
    122
    123             #[Override]
+   124    13x      public function alpn(): string
    125             {
+   126    13x          return $this->live()->alpn();
    127             }
    128
    129             #[Override]
+   130   360x      public function openBidirectional(): ?int
    131             {
+   132   360x          return $this->flushed($this->live()->openBidirectional());
    133             }
    134
    135             #[Override]
+   136   292x      public function availableBidirectional(): int
    137             {
+   138   292x          return $this->live()->availableBidirectional();
    139             }
    140
    141             #[Override]
+   142   302x      public function openUnidirectional(): ?int
    143             {
+   144   302x          return $this->flushed($this->live()->openUnidirectional());
    145             }
    146
    147             #[Override]
+   148   361x      public function write(int $stream, string $bytes, bool $fin = false): int
    149             {
+   150   361x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    151             }
    152
    153             #[Override]
+   154    32x      public function writable(int $stream): int
    155             {
+   156    32x          return $this->live()->writable($stream);
    157             }
    158
    159             #[Override]
+   160   354x      public function read(int $stream): string
    161             {
+   162   354x          $bytes = $this->receiving()->read($stream);
+   163   342x          $this->flush();
    164
+   165   342x          return $bytes;
    166             }
    167
    168             #[Override]
+   169   345x      public function finished(int $stream): bool
    170             {
+   171   345x          return $this->receiving()->finished($stream);
    172             }
    173
    174             #[Override]
+   175   308x      public function incoming(): array
    176             {
+   177   308x          return $this->receiving()->incoming();
    178             }
    179
    180             #[Override]
+   181   321x      public function resetReceived(int $stream): ?int
    182             {
+   183   321x          return $this->receiving()->resetReceived($stream);
    184             }
    185
    186             #[Override]
+   187    28x      public function resetFinalSize(int $stream): ?int
    188             {
+   189    28x          return $this->receiving()->resetFinalSize($stream);
    190             }
    191
    192             #[Override]
+   193   302x      public function stopReceived(int $stream): ?int
    194             {
+   195   302x          return $this->live()->stopReceived($stream);
    196             }
    197
    198             #[Override]
+   199    67x      public function reset(int $stream, int $code): void
    200             {
+   201    67x          $this->live()->reset($stream, $code);
+   202    55x          $this->flushed(null);
    203             }
    204
    205             #[Override]
+   206    67x      public function stop(int $stream, int $code): void
    207             {
+   208    67x          $this->live()->stop($stream, $code);
+   209    55x          $this->flushed(null);
    210             }
    211
    212             #[Override]
+   213   290x      public function keepAlive(bool $on): void
    214             {
+   215   290x          $this->core->keepAlive($on);
    216             }
    217
    218             #[Override]
+   219   152x      public function close(int $code, string $reason = ''): void
    220             {
+   221   152x          if (!$this->closed()) {
+   222   110x              $this->core->close($code, $reason);
+   223   110x              $this->flush();
    224                 }
    225
+   226   152x          $this->datagrams->close();
    227             }
    228
    229             #[Override]
+   230   401x      public function closed(): bool
    231             {
+   232   401x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    233             }
    234
+   235   359x      private function receiving(): Core
    236             {
+   237   359x          if ($this->failure instanceof Failure) {
+   238     3x              throw $this->failure;
    239                 }
    240
+   241   356x          return $this->core;
    242             }
    243
+   244   456x      private function live(): Core
    245             {
+   246   456x          $failure = $this->failure ?? $this->core->failure();
    247
+   248   456x          if ($failure instanceof Failure) {
+   249    95x              throw $failure;
    250                 }
    251
+   252   456x          return $this->core;
    253             }
    254
    255             /**
    256              * @template T
    257              *
    258              * @param T $result
    259              *
    260              * @return T
    261              */
+   262   361x      private function flushed(mixed $result): mixed
    263             {
+   264   361x          $this->flush();
+   265   361x          $this->live();
    266
+   267   361x          return $result;
    268             }
    269
+   270   461x      private function flush(): void
    271             {
+   272   461x          $now = hrtime(true);
    273
    274                 try {
+   275   461x              while (($datagram = $this->core->transmit($now)) !== null) {
+   276   461x                  $this->datagrams->send($datagram);
    277                     }
+   278    18x          } catch (Failure $unreachable) {
+   279    16x              $this->unreachable($unreachable);
    280                 }
    281             }
    282
+   283    38x      private function unreachable(Failure $unreachable): void
    284             {
+   285    38x          if ($this->core->failure() instanceof Failure) {
+   286     5x              return;
    287                 }
    288
+   289    33x          if ($unreachable->failure === NetworkFailure::Connect && $this->core->answered()) {
+   290    19x              $this->core->unreachable();
    291                 } else {
+   292    15x              $this->failure = $unreachable;
    293                 }
    294             }
    295         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
