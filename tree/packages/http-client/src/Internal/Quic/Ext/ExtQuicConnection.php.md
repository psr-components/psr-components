[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Ext](README.md) / `ExtQuicConnection.php`

# `packages/http-client/src/Internal/Quic/Ext/ExtQuicConnection.php`

**100.0%** of lines covered: 75 of 75.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Ext/ExtQuicConnection.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
      9         use PsrComponents\Async\Condition;
     10         use PsrComponents\Http\Client\Internal\Io\Failure;
     11         use PsrComponents\Http\Client\Internal\Io\Ready;
     12         use PsrComponents\Http\Client\Internal\Quic\Failures;
     13         use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
     14         use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
     15         use PsrComponents\Http\Client\Internal\Tls13\Alert;
     16         use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
     17         use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
     18         use PsrComponents\Http\Client\Tls;
     19         use PsrComponents\Http\Ext\Quic\Connection;
     20         use PsrComponents\Http\Ext\Quic\Exception;
     21         use Throwable;
     22
     23         /**
     24          * @internal
     25          */
     26         final class ExtQuicConnection implements QuicConnection
     27         {
     28             private ?Failure $failure = null;
     29
     30             private bool $verified = false;
     31
     32             /** @param (Closure(int): string)|null $applicationError */
+    33    50x      private function __construct(
     34                 private readonly Connection $connection,
     35                 private readonly string $address,
     36                 private readonly string $host,
     37                 private readonly int $port,
     38                 private readonly Tls $tls,
     39                 private readonly ?Closure $applicationError,
+    40    50x      ) {}
     41
     42             /**
     43              * @param list<string> $alpn
     44              * @param (Closure(int): string)|null $applicationError
     45              */
+    46    58x      public static function connect(string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): self
     47             {
+    48    58x          $undialable = Failures::undialable($address, $port);
     49
+    50    58x          if ($undialable instanceof Failure) {
+    51     6x              throw $undialable;
     52                 }
     53
+    54    52x          $local = TransportParameters::client('');
     55
     56                 try {
+    57    52x              $connection = Connection::connect($address, $port, trim($host, '[]'), $alpn, [
+    58    52x                  'maxIdleTimeout' => $local->maxIdleTimeout,
+    59    52x                  'initialMaxData' => $local->initialMaxData,
+    60    52x                  'initialMaxStreamDataBidiLocal' => $local->initialMaxStreamDataBidiLocal,
+    61    52x                  'initialMaxStreamDataBidiRemote' => $local->initialMaxStreamDataBidiRemote,
+    62    52x                  'initialMaxStreamDataUni' => $local->initialMaxStreamDataUni,
+    63    52x                  'initialMaxStreamsBidi' => $local->initialMaxStreamsBidi,
+    64    52x                  'initialMaxStreamsUni' => $local->initialMaxStreamsUni,
+    65    52x                  'ackDelayExponent' => $local->ackDelayExponent,
+    66    52x                  'maxAckDelay' => $local->maxAckDelay,
+    67    52x                  'activeConnectionIdLimit' => $local->activeConnectionIdLimit,
+    68    52x              ]);
+    69     2x          } catch (Exception $error) {
+    70     2x              throw self::translate($error, $address, $port, null, $applicationError);
     71                 }
     72
+    73    50x          return new self($connection, $address, $host, $port, $tls, $applicationError);
     74             }
     75
     76             #[Override]
+    77     2x      public function wait(float $seconds, ?Condition $kick = null): void
     78             {
     79                 /** @var resource $socket */
+    80     2x          $socket = $this->guard(fn(): mixed => $this->connection->socket());
     81
+    82     2x          Ready::readable($socket, $seconds, $kick);
     83             }
     84
     85             #[Override]
+    86     1x      public function nextTimer(): ?float
     87             {
+    88     1x          return $this->guard(fn(): ?float => $this->connection->nextTimer());
     89             }
     90
     91             #[Override]
+    92    25x      public function process(): void
     93             {
+    94    25x          if ($this->failure instanceof Failure) {
+    95     2x              throw $this->failure;
     96                 }
     97
+    98    25x          $this->guard(fn() => $this->connection->process());
     99
+   100     9x          if (!$this->verified) {
+   101     9x              $this->verify();
    102                 }
    103             }
    104
    105             #[Override]
+   106     1x      public function established(): bool
    107             {
+   108     1x          return $this->guard(fn(): bool => $this->connection->established());
    109             }
    110
    111             #[Override]
+   112     1x      public function answered(): bool
    113             {
+   114     1x          return $this->guard(fn(): bool => $this->connection->answered());
    115             }
    116
    117             #[Override]
+   118     1x      public function alpn(): string
    119             {
+   120     1x          return $this->guard(fn(): string => $this->connection->alpn());
    121             }
    122
    123             #[Override]
+   124     1x      public function openBidirectional(): ?int
    125             {
+   126     1x          return $this->guard(fn(): ?int => $this->connection->openBidirectional());
    127             }
    128
    129             #[Override]
+   130     1x      public function availableBidirectional(): int
    131             {
+   132     1x          return $this->guard(fn(): int => $this->connection->availableBidirectional());
    133             }
    134
    135             #[Override]
+   136     1x      public function openUnidirectional(): ?int
    137             {
+   138     1x          return $this->guard(fn(): ?int => $this->connection->openUnidirectional());
    139             }
    140
    141             #[Override]
+   142     2x      public function write(int $stream, string $bytes, bool $fin = false): int
    143             {
+   144     2x          return $this->guard(fn(): int => $this->connection->write($stream, $bytes, $fin));
    145             }
    146
    147             #[Override]
+   148     1x      public function writable(int $stream): int
    149             {
+   150     1x          return $this->guard(fn(): int => $this->connection->writable($stream));
    151             }
    152
    153             #[Override]
+   154     4x      public function read(int $stream): string
    155             {
+   156     4x          return $this->guard(fn(): string => $this->connection->read($stream));
    157             }
    158
    159             #[Override]
+   160     2x      public function finished(int $stream): bool
    161             {
+   162     2x          return $this->guard(fn(): bool => $this->connection->finished($stream));
    163             }
    164
    165             /** @return list<int> */
    166             #[Override]
+   167     2x      public function incoming(): array
    168             {
+   169     2x          return $this->guard(fn(): array => $this->connection->incoming());
    170             }
    171
    172             #[Override]
+   173     2x      public function resetReceived(int $stream): ?int
    174             {
+   175     2x          return $this->guard(fn(): ?int => $this->connection->resetReceived($stream));
    176             }
    177
    178             #[Override]
+   179     2x      public function resetFinalSize(int $stream): ?int
    180             {
+   181     2x          return $this->guard(fn(): ?int => $this->connection->resetFinalSize($stream));
    182             }
    183
    184             #[Override]
+   185     1x      public function stopReceived(int $stream): ?int
    186             {
+   187     1x          return $this->guard(fn(): ?int => $this->connection->stopReceived($stream));
    188             }
    189
    190             #[Override]
+   191     1x      public function reset(int $stream, int $code): void
    192             {
+   193     1x          $this->guard(fn() => $this->connection->reset($stream, $code));
    194             }
    195
    196             #[Override]
+   197     1x      public function stop(int $stream, int $code): void
    198             {
+   199     1x          $this->guard(fn() => $this->connection->stop($stream, $code));
    200             }
    201
    202             #[Override]
+   203     1x      public function keepAlive(bool $on): void
    204             {
+   205     1x          $this->guard(fn() => $this->connection->keepAlive($on));
    206             }
    207
    208             #[Override]
+   209     1x      public function close(int $code, string $reason = ''): void
    210             {
+   211     1x          $this->guard(fn() => $this->connection->close($code, $reason));
    212             }
    213
    214             #[Override]
+   215     1x      public function closed(): bool
    216             {
+   217     1x          return $this->guard(fn(): bool => $this->connection->closed());
    218             }
    219
+   220     9x      private function verify(): void
    221             {
+   222     9x          $chain = $this->guard(fn(): ?array => $this->connection->pendingCertificates());
    223
+   224     7x          if ($chain === null) {
+   225     3x              return;
    226                 }
    227
+   228     6x          $this->verified = true;
    229
    230                 try {
+   231     6x              new CertificateValidator($this->tls)->validate($chain, trim($this->host, '[]'));
+   232     4x          } catch (HandshakeFailure $failure) {
+   233     3x              $this->reject($failure->alert->value, $failure->getMessage());
+   234     1x          } catch (Throwable) {
+   235     1x              $this->reject(Alert::InternalError->value, 'the server certificate could not be checked because of an unexpected error. Report this to the psr-components maintainers');
    236                 }
    237
+   238     2x          $this->guard(fn() => $this->connection->verdict(null));
    239             }
    240
+   241     4x      private function reject(int $alert, string $message): never
    242             {
+   243     4x          $this->failure ??= Failures::handshake($alert, $message);
    244
    245                 try {
+   246     4x              $this->connection->verdict($alert, $message);
+   247     1x          } catch (Exception) {
    248                 }
    249
+   250     4x          throw $this->failure;
    251             }
    252
    253             /**
    254              * @template T
    255              *
    256              * @param Closure(): T $call
    257              *
    258              * @return T
    259              */
+   260    48x      private function guard(Closure $call): mixed
    261             {
    262                 try {
+   263    48x              return $call();
+   264    20x          } catch (Exception $error) {
+   265    18x              throw $this->failure ??= self::translate($error, $this->address, $this->port, $this->connection, $this->applicationError);
    266                 }
    267             }
    268
    269             /** @param (Closure(int): string)|null $applicationError */
+   270    19x      private static function translate(Exception $e, string $address, int $port, ?Connection $connection, ?Closure $applicationError): Failure
    271             {
+   272    19x          return match ($e->event) {
+   273     3x              Exception::RESOLVE, Exception::CONNECT => Failures::dial($address, $port, $e->reason),
+   274     3x              Exception::REFUSED => $connection?->answered() === true ? Failures::unreachable(false) : Failures::refused($port, $address),
+   275     4x              Exception::UNREACHABLE => Failures::unreachable(),
+   276     1x              Exception::VERSION_NEGOTIATION => Failures::versionNegotiation(),
+   277     1x              Exception::HANDSHAKE => Failures::handshake((int) $e->alert, $e->reason),
+   278     1x              Exception::PROTOCOL => Failures::local((int) $e->error, $e->reason),
+   279     2x              Exception::PEER_CLOSED => Failures::peerClosed($e->application, (int) $e->error, $e->reason, $applicationError),
+   280     2x              Exception::CLOSED => $e->error === null ? Failures::socketClosed() : Failures::closed($e->error, $e->reason, $applicationError),
+   281     1x              Exception::IDLE => Failures::idle((int) $e->nanoseconds, $connection?->answered() ?? false),
+   282    19x              default => Failures::statelessReset(),
    283                 };
    284             }
    285         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
