[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Ext](README.md) / `ExtQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Ext/ExtQuicConnection.php`

**100.0%** of lines covered: 74 of 74.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Quic/Ext/ExtQuicConnection.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
| 2026-12-25 | no change | 100.0% | [#92 fix\(http-client\): fair HTTP/3 uploads, resets that prove a response began, ASCII-only certificate names](https://github.com/psr-components/psr-components/pull/92) |
| 2026-12-25 | no change | 100.0% | [#87 fix\(http-client\): refuse undialable targets, and survive a spoofed refusal or a closed socket](https://github.com/psr-components/psr-components/pull/87) |
| 2026-12-23 | added | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic\Ext;
      6
      7         use Closure;
      8         use Override;
      9         use PsrComponents\Http\Client\Internal\Io\Failure;
     10         use PsrComponents\Http\Client\Internal\Quic\Failures;
     11         use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
     12         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     13         use PsrComponents\Http\Client\Internal\Tls13\Alert;
     14         use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
     15         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     16         use PsrComponents\Http\Client\Tls;
     17         use PsrComponents\Http\Ext\Quic\Connection;
     18         use PsrComponents\Http\Ext\Quic\Exception;
     19         use Throwable;
     20
     21         /**
     22          * @internal
     23          */
     24         final class ExtQuicConnection implements QuicConnection
     25         {
     26             private ?Failure $failure = null;
     27
     28             private bool $verified = false;
     29
     30             /** @param (Closure(int): string)|null $applicationError */
+    31    49x      private function __construct(
     32                 private readonly Connection $connection,
     33                 private readonly string $address,
     34                 private readonly string $host,
     35                 private readonly int $port,
     36                 private readonly Tls $tls,
     37                 private readonly ?Closure $applicationError,
+    38    49x      ) {}
     39
     40             /**
     41              * @param list<string> $alpn
     42              * @param (Closure(int): string)|null $applicationError
     43              */
+    44    57x      public static function connect(string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): self
     45             {
+    46    57x          $undialable = Failures::undialable($address, $port);
     47
+    48    57x          if ($undialable instanceof Failure) {
+    49     6x              throw $undialable;
     50                 }
     51
+    52    51x          $local = TransportParameters::client('');
     53
     54                 try {
+    55    51x              $connection = Connection::connect($address, $port, trim($host, '[]'), $alpn, [
+    56    51x                  'maxIdleTimeout' => $local->maxIdleTimeout,
+    57    51x                  'initialMaxData' => $local->initialMaxData,
+    58    51x                  'initialMaxStreamDataBidiLocal' => $local->initialMaxStreamDataBidiLocal,
+    59    51x                  'initialMaxStreamDataBidiRemote' => $local->initialMaxStreamDataBidiRemote,
+    60    51x                  'initialMaxStreamDataUni' => $local->initialMaxStreamDataUni,
+    61    51x                  'initialMaxStreamsBidi' => $local->initialMaxStreamsBidi,
+    62    51x                  'initialMaxStreamsUni' => $local->initialMaxStreamsUni,
+    63    51x                  'ackDelayExponent' => $local->ackDelayExponent,
+    64    51x                  'maxAckDelay' => $local->maxAckDelay,
+    65    51x                  'activeConnectionIdLimit' => $local->activeConnectionIdLimit,
+    66    51x              ]);
+    67     2x          } catch (Exception $error) {
+    68     2x              throw self::translate($error, $address, $port, null, $applicationError);
     69                 }
     70
+    71    49x          return new self($connection, $address, $host, $port, $tls, $applicationError);
     72             }
     73
     74             /** @return resource */
     75             #[Override]
+    76     1x      public function socket(): mixed
     77             {
+    78     1x          return $this->guard(fn(): mixed => $this->connection->socket());
     79             }
     80
     81             #[Override]
+    82     1x      public function nextTimer(): ?float
     83             {
+    84     1x          return $this->guard(fn(): ?float => $this->connection->nextTimer());
     85             }
     86
     87             #[Override]
+    88    25x      public function process(): void
     89             {
+    90    25x          if ($this->failure instanceof Failure) {
+    91     2x              throw $this->failure;
     92                 }
     93
+    94    25x          $this->guard(fn() => $this->connection->process());
     95
+    96     9x          if (!$this->verified) {
+    97     9x              $this->verify();
     98                 }
     99             }
    100
    101             #[Override]
+   102     1x      public function established(): bool
    103             {
+   104     1x          return $this->guard(fn(): bool => $this->connection->established());
    105             }
    106
    107             #[Override]
+   108     1x      public function answered(): bool
    109             {
+   110     1x          return $this->guard(fn(): bool => $this->connection->answered());
    111             }
    112
    113             #[Override]
+   114     1x      public function alpn(): string
    115             {
+   116     1x          return $this->guard(fn(): string => $this->connection->alpn());
    117             }
    118
    119             #[Override]
+   120     1x      public function openBidirectional(): ?int
    121             {
+   122     1x          return $this->guard(fn(): ?int => $this->connection->openBidirectional());
    123             }
    124
    125             #[Override]
+   126     1x      public function availableBidirectional(): int
    127             {
+   128     1x          return $this->guard(fn(): int => $this->connection->availableBidirectional());
    129             }
    130
    131             #[Override]
+   132     1x      public function openUnidirectional(): ?int
    133             {
+   134     1x          return $this->guard(fn(): ?int => $this->connection->openUnidirectional());
    135             }
    136
    137             #[Override]
+   138     2x      public function write(int $stream, string $bytes, bool $fin = false): int
    139             {
+   140     2x          return $this->guard(fn(): int => $this->connection->write($stream, $bytes, $fin));
    141             }
    142
    143             #[Override]
+   144     1x      public function writable(int $stream): int
    145             {
+   146     1x          return $this->guard(fn(): int => $this->connection->writable($stream));
    147             }
    148
    149             #[Override]
+   150     4x      public function read(int $stream): string
    151             {
+   152     4x          return $this->guard(fn(): string => $this->connection->read($stream));
    153             }
    154
    155             #[Override]
+   156     2x      public function finished(int $stream): bool
    157             {
+   158     2x          return $this->guard(fn(): bool => $this->connection->finished($stream));
    159             }
    160
    161             /** @return list<int> */
    162             #[Override]
+   163     2x      public function incoming(): array
    164             {
+   165     2x          return $this->guard(fn(): array => $this->connection->incoming());
    166             }
    167
    168             #[Override]
+   169     2x      public function resetReceived(int $stream): ?int
    170             {
+   171     2x          return $this->guard(fn(): ?int => $this->connection->resetReceived($stream));
    172             }
    173
    174             #[Override]
+   175     2x      public function resetFinalSize(int $stream): ?int
    176             {
+   177     2x          return $this->guard(fn(): ?int => $this->connection->resetFinalSize($stream));
    178             }
    179
    180             #[Override]
+   181     1x      public function stopReceived(int $stream): ?int
    182             {
+   183     1x          return $this->guard(fn(): ?int => $this->connection->stopReceived($stream));
    184             }
    185
    186             #[Override]
+   187     1x      public function reset(int $stream, int $code): void
    188             {
+   189     1x          $this->guard(fn() => $this->connection->reset($stream, $code));
    190             }
    191
    192             #[Override]
+   193     1x      public function stop(int $stream, int $code): void
    194             {
+   195     1x          $this->guard(fn() => $this->connection->stop($stream, $code));
    196             }
    197
    198             #[Override]
+   199     1x      public function keepAlive(bool $on): void
    200             {
+   201     1x          $this->guard(fn() => $this->connection->keepAlive($on));
    202             }
    203
    204             #[Override]
+   205     1x      public function close(int $code, string $reason = ''): void
    206             {
+   207     1x          $this->guard(fn() => $this->connection->close($code, $reason));
    208             }
    209
    210             #[Override]
+   211     1x      public function closed(): bool
    212             {
+   213     1x          return $this->guard(fn(): bool => $this->connection->closed());
    214             }
    215
+   216     9x      private function verify(): void
    217             {
+   218     9x          $chain = $this->guard(fn(): ?array => $this->connection->pendingCertificates());
    219
+   220     7x          if ($chain === null) {
+   221     3x              return;
    222                 }
    223
+   224     6x          $this->verified = true;
    225
    226                 try {
+   227     6x              new CertificateValidator($this->tls)->validate($chain, trim($this->host, '[]'));
+   228     4x          } catch (HandshakeFailure $failure) {
+   229     3x              $this->reject($failure->alert->value, $failure->getMessage());
+   230     1x          } catch (Throwable) {
+   231     1x              $this->reject(Alert::InternalError->value, 'the server certificate could not be checked because of an unexpected error. Report this to the psr-components maintainers');
    232                 }
    233
+   234     2x          $this->guard(fn() => $this->connection->verdict(null));
    235             }
    236
+   237     4x      private function reject(int $alert, string $message): never
    238             {
+   239     4x          $this->failure ??= Failures::handshake($alert, $message);
    240
    241                 try {
+   242     4x              $this->connection->verdict($alert, $message);
+   243     1x          } catch (Exception) {
    244                 }
    245
+   246     4x          throw $this->failure;
    247             }
    248
    249             /**
    250              * @template T
    251              *
    252              * @param Closure(): T $call
    253              *
    254              * @return T
    255              */
+   256    47x      private function guard(Closure $call): mixed
    257             {
    258                 try {
+   259    47x              return $call();
+   260    20x          } catch (Exception $error) {
+   261    18x              throw $this->failure ??= self::translate($error, $this->address, $this->port, $this->connection, $this->applicationError);
    262                 }
    263             }
    264
    265             /** @param (Closure(int): string)|null $applicationError */
+   266    19x      private static function translate(Exception $e, string $address, int $port, ?Connection $connection, ?Closure $applicationError): Failure
    267             {
+   268    19x          return match ($e->event) {
+   269     3x              Exception::RESOLVE, Exception::CONNECT => Failures::dial($address, $port, $e->reason),
+   270     3x              Exception::REFUSED => $connection?->answered() === true ? Failures::unreachable(false) : Failures::refused($port, $address),
+   271     4x              Exception::UNREACHABLE => Failures::unreachable(),
+   272     1x              Exception::VERSION_NEGOTIATION => Failures::versionNegotiation(),
+   273     1x              Exception::HANDSHAKE => Failures::handshake((int) $e->alert, $e->reason),
+   274     1x              Exception::PROTOCOL => Failures::local((int) $e->error, $e->reason),
+   275     2x              Exception::PEER_CLOSED => Failures::peerClosed($e->application, (int) $e->error, $e->reason, $applicationError),
+   276     2x              Exception::CLOSED => $e->error === null ? Failures::socketClosed() : Failures::closed($e->error, $e->reason, $applicationError),
+   277     1x              Exception::IDLE => Failures::idle((int) $e->nanoseconds, $connection?->answered() ?? false),
+   278    19x              default => Failures::statelessReset(),
    279                 };
    280             }
    281         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
