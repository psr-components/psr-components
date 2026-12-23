[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Ext](README.md) / `ExtQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Ext/ExtQuicConnection.php`

**100.0%** of lines covered: 72 of 72.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/packages/http-client/src/Internal/Quic/Ext/ExtQuicConnection.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    31    46x      private function __construct(
     32                 private readonly Connection $connection,
     33                 private readonly string $host,
     34                 private readonly int $port,
     35                 private readonly Tls $tls,
     36                 private readonly ?Closure $applicationError,
+    37    46x      ) {}
     38
     39             /**
     40              * @param list<string> $alpn
     41              * @param (Closure(int): string)|null $applicationError
     42              */
+    43    48x      public static function connect(string $host, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): self
     44             {
+    45    48x          $bare = trim($host, '[]');
+    46    48x          $local = TransportParameters::client('');
     47
     48                 try {
+    49    48x              $connection = Connection::connect($bare, $port, $bare, $alpn, [
+    50    48x                  'maxIdleTimeout' => $local->maxIdleTimeout,
+    51    48x                  'initialMaxData' => $local->initialMaxData,
+    52    48x                  'initialMaxStreamDataBidiLocal' => $local->initialMaxStreamDataBidiLocal,
+    53    48x                  'initialMaxStreamDataBidiRemote' => $local->initialMaxStreamDataBidiRemote,
+    54    48x                  'initialMaxStreamDataUni' => $local->initialMaxStreamDataUni,
+    55    48x                  'initialMaxStreamsBidi' => $local->initialMaxStreamsBidi,
+    56    48x                  'initialMaxStreamsUni' => $local->initialMaxStreamsUni,
+    57    48x                  'ackDelayExponent' => $local->ackDelayExponent,
+    58    48x                  'maxAckDelay' => $local->maxAckDelay,
+    59    48x                  'activeConnectionIdLimit' => $local->activeConnectionIdLimit,
+    60    48x              ]);
+    61     2x          } catch (Exception $error) {
+    62     2x              throw self::translate($error, $host, $port, null, $applicationError);
     63                 }
     64
+    65    46x          return new self($connection, $host, $port, $tls, $applicationError);
     66             }
     67
     68             /** @return resource */
     69             #[Override]
+    70     1x      public function socket(): mixed
     71             {
+    72     1x          return $this->guard(fn(): mixed => $this->connection->socket());
     73             }
     74
     75             #[Override]
+    76     1x      public function nextTimer(): ?float
     77             {
+    78     1x          return $this->guard(fn(): ?float => $this->connection->nextTimer());
     79             }
     80
     81             #[Override]
+    82    23x      public function process(): void
     83             {
+    84    23x          if ($this->failure instanceof Failure) {
+    85     2x              throw $this->failure;
     86                 }
     87
+    88    23x          $this->guard(fn() => $this->connection->process());
     89
+    90     9x          if (!$this->verified) {
+    91     9x              $this->verify();
     92                 }
     93             }
     94
     95             #[Override]
+    96     1x      public function established(): bool
     97             {
+    98     1x          return $this->guard(fn(): bool => $this->connection->established());
     99             }
    100
    101             #[Override]
+   102     1x      public function answered(): bool
    103             {
+   104     1x          return $this->guard(fn(): bool => $this->connection->answered());
    105             }
    106
    107             #[Override]
+   108     1x      public function alpn(): string
    109             {
+   110     1x          return $this->guard(fn(): string => $this->connection->alpn());
    111             }
    112
    113             #[Override]
+   114     1x      public function openBidirectional(): ?int
    115             {
+   116     1x          return $this->guard(fn(): ?int => $this->connection->openBidirectional());
    117             }
    118
    119             #[Override]
+   120     1x      public function availableBidirectional(): int
    121             {
+   122     1x          return $this->guard(fn(): int => $this->connection->availableBidirectional());
    123             }
    124
    125             #[Override]
+   126     1x      public function openUnidirectional(): ?int
    127             {
+   128     1x          return $this->guard(fn(): ?int => $this->connection->openUnidirectional());
    129             }
    130
    131             #[Override]
+   132     2x      public function write(int $stream, string $bytes, bool $fin = false): int
    133             {
+   134     2x          return $this->guard(fn(): int => $this->connection->write($stream, $bytes, $fin));
    135             }
    136
    137             #[Override]
+   138     1x      public function writable(int $stream): int
    139             {
+   140     1x          return $this->guard(fn(): int => $this->connection->writable($stream));
    141             }
    142
    143             #[Override]
+   144     4x      public function read(int $stream): string
    145             {
+   146     4x          return $this->guard(fn(): string => $this->connection->read($stream));
    147             }
    148
    149             #[Override]
+   150     2x      public function finished(int $stream): bool
    151             {
+   152     2x          return $this->guard(fn(): bool => $this->connection->finished($stream));
    153             }
    154
    155             /** @return list<int> */
    156             #[Override]
+   157     2x      public function incoming(): array
    158             {
+   159     2x          return $this->guard(fn(): array => $this->connection->incoming());
    160             }
    161
    162             #[Override]
+   163     2x      public function resetReceived(int $stream): ?int
    164             {
+   165     2x          return $this->guard(fn(): ?int => $this->connection->resetReceived($stream));
    166             }
    167
    168             #[Override]
+   169     1x      public function stopReceived(int $stream): ?int
    170             {
+   171     1x          return $this->guard(fn(): ?int => $this->connection->stopReceived($stream));
    172             }
    173
    174             #[Override]
+   175     1x      public function reset(int $stream, int $code): void
    176             {
+   177     1x          $this->guard(fn() => $this->connection->reset($stream, $code));
    178             }
    179
    180             #[Override]
+   181     1x      public function stop(int $stream, int $code): void
    182             {
+   183     1x          $this->guard(fn() => $this->connection->stop($stream, $code));
    184             }
    185
    186             #[Override]
+   187     1x      public function keepAlive(bool $on): void
    188             {
+   189     1x          $this->guard(fn() => $this->connection->keepAlive($on));
    190             }
    191
    192             #[Override]
+   193     1x      public function close(int $code, string $reason = ''): void
    194             {
+   195     1x          $this->guard(fn() => $this->connection->close($code, $reason));
    196             }
    197
    198             #[Override]
+   199     1x      public function closed(): bool
    200             {
+   201     1x          return $this->guard(fn(): bool => $this->connection->closed());
    202             }
    203
+   204     9x      private function verify(): void
    205             {
+   206     9x          $chain = $this->guard(fn(): ?array => $this->connection->pendingCertificates());
    207
+   208     7x          if ($chain === null) {
+   209     3x              return;
    210                 }
    211
+   212     6x          $this->verified = true;
    213
    214                 try {
+   215     6x              new CertificateValidator($this->tls)->validate($chain, trim($this->host, '[]'));
+   216     4x          } catch (HandshakeFailure $failure) {
+   217     3x              $this->reject($failure->alert->value, $failure->getMessage());
+   218     1x          } catch (Throwable) {
+   219     1x              $this->reject(Alert::InternalError->value, 'the server certificate could not be checked because of an unexpected error. Report this to the psr-components maintainers');
    220                 }
    221
+   222     2x          $this->guard(fn() => $this->connection->verdict(null));
    223             }
    224
+   225     4x      private function reject(int $alert, string $message): never
    226             {
+   227     4x          $this->failure ??= Failures::handshake($alert, $message);
    228
    229                 try {
+   230     4x              $this->connection->verdict($alert, $message);
+   231     1x          } catch (Exception) {
    232                 }
    233
+   234     4x          throw $this->failure;
    235             }
    236
    237             /**
    238              * @template T
    239              *
    240              * @param Closure(): T $call
    241              *
    242              * @return T
    243              */
+   244    44x      private function guard(Closure $call): mixed
    245             {
    246                 try {
+   247    44x              return $call();
+   248    18x          } catch (Exception $error) {
+   249    16x              throw $this->failure ??= self::translate($error, $this->host, $this->port, $this->connection, $this->applicationError);
    250                 }
    251             }
    252
    253             /** @param (Closure(int): string)|null $applicationError */
+   254    17x      private static function translate(Exception $e, string $host, int $port, ?Connection $connection, ?Closure $applicationError): Failure
    255             {
+   256    17x          return match ($e->event) {
+   257     2x              Exception::RESOLVE => Failures::resolve($host, $e->reason),
+   258     1x              Exception::CONNECT => Failures::dial($host, $port, $e->reason),
+   259     2x              Exception::REFUSED => Failures::refused($port),
+   260     4x              Exception::UNREACHABLE => Failures::unreachable(),
+   261     1x              Exception::VERSION_NEGOTIATION => Failures::versionNegotiation(),
+   262     1x              Exception::HANDSHAKE => Failures::handshake((int) $e->alert, $e->reason),
+   263     1x              Exception::PROTOCOL => Failures::local((int) $e->error, $e->reason),
+   264     2x              Exception::PEER_CLOSED => Failures::peerClosed($e->application, (int) $e->error, $e->reason, $applicationError),
+   265     1x              Exception::CLOSED => Failures::closed((int) $e->error, $e->reason, $applicationError),
+   266     1x              Exception::IDLE => Failures::idle((int) $e->nanoseconds, $connection?->answered() ?? false),
+   267    17x              default => Failures::statelessReset(),
    268                 };
    269             }
    270         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
