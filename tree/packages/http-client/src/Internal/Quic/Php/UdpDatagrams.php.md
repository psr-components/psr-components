[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `UdpDatagrams.php`

# `packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php`

**100.0%** of lines covered: 23 of 23.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
| 2026-12-28 | no change | 100.0% | [#104 feat\(http-client\): run the client on the async runtime](https://github.com/psr-components/psr-components/pull/104) |
| 2026-12-25 | no change | 100.0% | [#87 fix\(http-client\): refuse undialable targets, and survive a spoofed refusal or a closed socket](https://github.com/psr-components/psr-components/pull/87) |
| 2026-12-23 | no change | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |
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
      7         use Override;
      8         use PsrComponents\Async\Condition;
      9         use PsrComponents\Async\Exceptions\ConnectFailed;
     10         use PsrComponents\Async\Exceptions\DescriptorLimit;
     11         use PsrComponents\Async\Exceptions\InvalidOption;
     12         use PsrComponents\Async\Exceptions\PeerUnreachable;
     13         use PsrComponents\Async\Exceptions\SocketClosed;
     14         use PsrComponents\Async\Net\Udp;
     15         use PsrComponents\Http\Client\Internal\Io\Failure;
     16         use PsrComponents\Http\Client\Internal\Io\Ready;
     17         use PsrComponents\Http\Client\Internal\Quic\Failures;
     18
     19         /**
     20          * @internal
     21          */
     22         final readonly class UdpDatagrams implements Datagrams
     23         {
     24             private const int MAX_DATAGRAM = 65_527;
     25
+    26   496x      private function __construct(private Udp $udp, private string $address, private int $port) {}
     27
+    28   504x      public static function open(string $address, int $port): self
     29             {
+    30   504x          $undialable = Failures::undialable($address, $port);
     31
+    32   504x          if ($undialable instanceof Failure) {
+    33     2x              throw $undialable;
     34                 }
     35
     36                 try {
+    37   502x              return new self(Udp::connect($address, $port), $address, $port);
+    38     8x          } catch (ConnectFailed|InvalidOption $failed) {
+    39     8x              $answers = $failed instanceof ConnectFailed ? array_values($failed->answers) : [];
     40
+    41     8x              throw Failures::dial(str_contains($address, ':') ? '[' . $address . ']' : $address, $port, \count($answers) === 1 ? $answers[0] : $failed->getMessage());
     42                 }
     43             }
     44
     45             #[Override]
+    46   490x      public function send(string $datagram): void
     47             {
     48                 try {
+    49   490x              $this->udp->send($datagram, timeout: 0);
+    50    22x          } catch (PeerUnreachable $unreachable) {
+    51    14x              if (str_contains($unreachable->reason, 'refused')) {
+    52    14x                  throw Failures::refused($this->port, $this->address);
     53                     }
+    54    11x          } catch (InvalidOption) {
+    55     5x          } catch (SocketClosed) {
+    56     5x              throw Failures::socketClosed();
     57                 }
     58             }
     59
     60             #[Override]
+    61   479x      public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
     62             {
     63                 try {
+    64   479x              return $this->udp->receive(self::MAX_DATAGRAM, min(max($seconds, 0.0), Ready::LONGEST), $kick);
+    65    50x          } catch (PeerUnreachable) {
+    66    24x              throw Failures::refused($this->port, $this->address);
+    67    26x          } catch (DescriptorLimit) {
+    68     5x              throw Failures::descriptorLimit();
+    69    21x          } catch (SocketClosed) {
+    70     6x              throw Failures::socketClosed();
     71                 }
     72             }
     73
     74             #[Override]
+    75   180x      public function close(): void
     76             {
+    77   180x          $this->udp->close();
     78             }
     79         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
