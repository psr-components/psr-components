[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `PhpQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php`

**100.0%** of lines covered: 89 of 89.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/PhpQuicConnection.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
      9         use PsrComponents\Async\Condition;
     10         use PsrComponents\Async\Task;
     11         use PsrComponents\Http\Client\Internal\Io\Failure;
     12         use PsrComponents\Http\Client\Internal\Quic\Failures;
     13         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     14         use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
     15         use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
     16         use PsrComponents\Http\Client\Internal\Tls13\ClientHandshake;
     17         use PsrComponents\Http\Client\NetworkFailure;
     18         use PsrComponents\Http\Client\Tls;
     19
     20         /**
     21          * @internal
     22          */
     23         final class PhpQuicConnection implements QuicConnection
     24         {
     25             private const int CONNECTION_ID_LENGTH = 8;
     26
     27             private const int DATAGRAMS_PER_PROCESS = 64;
     28
     29             private ?Failure $failure = null;
     30
     31             private ?string $kept = null;
     32
+    33   474x      private function __construct(private readonly Core $core, private readonly Datagrams $datagrams) {}
     34
     35             /**
     36              * @param list<string> $alpn
     37              * @param (Closure(string, int): Datagrams)|null $datagrams
     38              * @param (Closure(int): string)|null $applicationError
     39              */
+    40   491x      public static function connect(string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $datagrams = null, ?Closure $applicationError = null, ?Interop $interop = null): self
     41             {
+    42   491x          $undialable = Failures::undialable($address, $port);
     43
+    44   491x          if ($undialable instanceof Failure) {
+    45    11x              throw $undialable;
     46                 }
     47
+    48   480x          $transport = ($datagrams ?? UdpDatagrams::open(...))($address, $port);
     49
+    50   474x          $connected = false;
     51
     52                 try {
+    53   474x              $scid = random_bytes(self::CONNECTION_ID_LENGTH);
+    54   474x              $local = TransportParameters::client($scid);
+    55   474x              $handshake = new ClientHandshake(trim($host, '[]'), $alpn, $local->encode(), new CertificateValidator($tls), Capabilities::detect(), null, null, $interop?->suites, $interop?->keyLog);
+    56   474x              $connection = new self(new Core($handshake, $local, random_bytes(self::CONNECTION_ID_LENGTH), $scid, $interop?->keyUpdateAfter, $applicationError, $interop?->keyUpdateAfter !== null, $interop?->integrityLimit), $transport);
+    57   474x              $connection->flush();
+    58   472x              $connected = true;
     59                 } finally {
+    60   474x              if (!$connected) {
+    61     2x                  $transport->close();
     62                     }
     63                 }
     64
+    65   472x          return $connection;
     66             }
     67
     68             #[Override]
+    69   453x      public function wait(float $seconds, ?Condition $kick = null): void
     70             {
+    71   453x          if ($this->kept !== null) {
+    72     1x              return;
     73                 }
     74
+    75   453x          if ($seconds <= 0.0) {
+    76     9x              Task::pass();
     77
+    78     9x              return;
     79                 }
     80
     81                 try {
+    82   451x              $this->kept = $this->datagrams->receive($seconds, $kick);
+    83    22x          } catch (Failure $unreachable) {
+    84     7x              $this->unreachable($unreachable);
     85                 }
     86             }
     87
     88             #[Override]
+    89   450x      public function nextTimer(): ?float
     90             {
+    91   450x          $timer = $this->live()->timer();
     92
+    93   448x          return $timer === null ? null : (float) max(0, $timer - hrtime(true)) / 1e9;
     94             }
     95
     96             #[Override]
+    97   466x      public function process(): void
     98             {
+    99   466x          $core = $this->live();
+   100   464x          $now = hrtime(true);
    101
+   102   464x          for ($handled = 0; $handled < self::DATAGRAMS_PER_PROCESS; ++$handled) {
    103                     try {
+   104   464x                  $datagram = $this->kept ?? $this->datagrams->receive();
+   105   454x                  $this->kept = null;
+   106    25x              } catch (Failure $unreachable) {
+   107    25x                  $this->unreachable($unreachable);
+   108    25x                  $this->live();
    109
+   110    14x                  continue;
    111                     }
    112
+   113   454x              if ($datagram === null) {
+   114   453x                  break;
    115                     }
    116
+   117   431x              $core->receive($datagram, $now);
    118                 }
    119
+   120   454x          $timer = $core->timer();
    121
+   122   454x          if ($timer !== null && $timer <= $now) {
+   123   417x              $core->expire($now);
    124                 }
    125
+   126   454x          $this->flush();
+   127   454x          $this->live();
    128             }
    129
    130             #[Override]
+   131   460x      public function established(): bool
    132             {
+   133   460x          return $this->live()->established();
    134             }
    135
    136             #[Override]
+   137    42x      public function answered(): bool
    138             {
+   139    42x          return $this->core->answered();
    140             }
    141
    142             #[Override]
+   143    13x      public function alpn(): string
    144             {
+   145    13x          return $this->live()->alpn();
    146             }
    147
    148             #[Override]
+   149   365x      public function openBidirectional(): ?int
    150             {
+   151   365x          return $this->flushed($this->live()->openBidirectional());
    152             }
    153
    154             #[Override]
+   155   292x      public function availableBidirectional(): int
    156             {
+   157   292x          return $this->live()->availableBidirectional();
    158             }
    159
    160             #[Override]
+   161   303x      public function openUnidirectional(): ?int
    162             {
+   163   303x          return $this->flushed($this->live()->openUnidirectional());
    164             }
    165
    166             #[Override]
+   167   366x      public function write(int $stream, string $bytes, bool $fin = false): int
    168             {
+   169   366x          return $this->flushed($this->live()->write($stream, $bytes, $fin));
    170             }
    171
    172             #[Override]
+   173    32x      public function writable(int $stream): int
    174             {
+   175    32x          return $this->live()->writable($stream);
    176             }
    177
    178             #[Override]
+   179   361x      public function read(int $stream): string
    180             {
+   181   361x          $bytes = $this->receiving()->read($stream);
+   182   349x          $this->flush();
    183
+   184   349x          return $bytes;
    185             }
    186
    187             #[Override]
+   188   350x      public function finished(int $stream): bool
    189             {
+   190   350x          return $this->receiving()->finished($stream);
    191             }
    192
    193             #[Override]
+   194   309x      public function incoming(): array
    195             {
+   196   309x          return $this->receiving()->incoming();
    197             }
    198
    199             #[Override]
+   200   321x      public function resetReceived(int $stream): ?int
    201             {
+   202   321x          return $this->receiving()->resetReceived($stream);
    203             }
    204
    205             #[Override]
+   206    28x      public function resetFinalSize(int $stream): ?int
    207             {
+   208    28x          return $this->receiving()->resetFinalSize($stream);
    209             }
    210
    211             #[Override]
+   212   302x      public function stopReceived(int $stream): ?int
    213             {
+   214   302x          return $this->live()->stopReceived($stream);
    215             }
    216
    217             #[Override]
+   218    67x      public function reset(int $stream, int $code): void
    219             {
+   220    67x          $this->live()->reset($stream, $code);
+   221    55x          $this->flushed(null);
    222             }
    223
    224             #[Override]
+   225    67x      public function stop(int $stream, int $code): void
    226             {
+   227    67x          $this->live()->stop($stream, $code);
+   228    55x          $this->flushed(null);
    229             }
    230
    231             #[Override]
+   232   290x      public function keepAlive(bool $on): void
    233             {
+   234   290x          $this->core->keepAlive($on);
    235             }
    236
    237             #[Override]
+   238   159x      public function close(int $code, string $reason = ''): void
    239             {
+   240   159x          if (!$this->closed()) {
+   241   116x              $this->core->close($code, $reason);
+   242   116x              $this->flush();
    243                 }
    244
+   245   159x          $this->kept = null;
+   246   159x          $this->datagrams->close();
    247             }
    248
    249             #[Override]
+   250   418x      public function closed(): bool
    251             {
+   252   418x          return ($this->failure ?? $this->core->failure()) instanceof Failure;
    253             }
    254
+   255   366x      private function receiving(): Core
    256             {
+   257   366x          if ($this->failure instanceof Failure) {
+   258     3x              throw $this->failure;
    259                 }
    260
+   261   363x          return $this->core;
    262             }
    263
+   264   467x      private function live(): Core
    265             {
+   266   467x          $failure = $this->failure ?? $this->core->failure();
    267
+   268   467x          if ($failure instanceof Failure) {
+   269    97x              throw $failure;
    270                 }
    271
+   272   465x          return $this->core;
    273             }
    274
    275             /**
    276              * @template T
    277              *
    278              * @param T $result
    279              *
    280              * @return T
    281              */
+   282   367x      private function flushed(mixed $result): mixed
    283             {
+   284   367x          $this->flush();
+   285   367x          $this->live();
    286
+   287   367x          return $result;
    288             }
    289
+   290   474x      private function flush(): void
    291             {
+   292   474x          $now = hrtime(true);
    293
    294                 try {
+   295   474x              while (($datagram = $this->core->transmit($now)) !== null) {
+   296   474x                  $this->datagrams->send($datagram);
    297                     }
+   298    21x          } catch (Failure $unreachable) {
+   299    19x              $this->unreachable($unreachable);
    300                 }
    301             }
    302
+   303    47x      private function unreachable(Failure $unreachable): void
    304             {
+   305    47x          if ($this->closed()) {
+   306     7x              return;
    307                 }
    308
+   309    41x          if ($unreachable->failure === NetworkFailure::Connect && $this->core->answered()) {
+   310    26x              $this->core->unreachable();
    311                 } else {
+   312    16x              $this->failure = $unreachable;
    313                 }
    314             }
    315         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
