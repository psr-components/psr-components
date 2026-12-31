[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `UdpDatagrams.php`

# `packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php`

**100.0%** of lines covered: 38 of 38.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
      8         use PsrComponents\Http\Client\Internal\Io\Failure;
      9         use PsrComponents\Http\Client\Internal\Io\Quietly;
     10         use PsrComponents\Http\Client\Internal\Quic\Failures;
     11         use PsrComponents\Http\Client\NetworkFailure;
     12
     13         /**
     14          * @internal
     15          */
     16         final class UdpDatagrams implements Datagrams
     17         {
     18             private const int MAX_DATAGRAM = 65_527;
     19
     20             private bool $closed = false;
     21
     22             /** @param resource|closed-resource $socket */
+    23   460x      private function __construct(private readonly mixed $socket, private readonly string $address, private readonly int $port) {}
     24
+    25   466x      public static function open(string $address, int $port): self
     26             {
+    27   466x          $undialable = Failures::undialable($address, $port);
     28
+    29   466x          if ($undialable instanceof Failure) {
+    30     1x              throw $undialable;
     31                 }
     32
+    33   465x          $target = str_contains($address, ':') ? '[' . $address . ']' : $address;
+    34   465x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('udp://' . $target . ':' . $port));
     35
+    36   465x          if (!\is_resource($socket)) {
+    37     5x              throw new Failure(NetworkFailure::Connect, str_replace('stream_socket_client(): ', '', (string) $warning));
     38                 }
     39
+    40   460x          stream_set_blocking($socket, false);
     41
+    42   460x          return new self($socket, $address, $port);
     43             }
     44
     45             #[Override]
+    46   438x      public function socket()
     47             {
     48                 /** @var resource $socket */
+    49   438x          $socket = $this->socket;
     50
+    51   438x          return $socket;
     52             }
     53
     54             #[Override]
+    55   459x      public function send(string $datagram): void
     56             {
+    57   459x          if (!\is_resource($this->socket)) {
+    58     2x              throw Failures::socketClosed();
     59                 }
     60
+    61   459x          [, $warning] = Quietly::run(fn(): int|false => stream_socket_sendto($this->socket, $datagram));
     62
+    63   459x          if (str_contains((string) $warning, 'refused')) {
+    64    12x              throw Failures::refused($this->port, $this->address);
     65                 }
     66             }
     67
     68             #[Override]
+    69   454x      public function receive(): ?string
     70             {
+    71   454x          if (!\is_resource($this->socket)) {
+    72     1x              throw Failures::socketClosed();
     73                 }
     74
+    75   454x          $read = [$this->socket];
+    76   454x          $write = null;
+    77   454x          $except = null;
+    78   454x          [$ready, $warning] = Quietly::run(static function () use (&$read, &$write, &$except): int|false {
+    79   454x              return stream_select($read, $write, $except, 0);
+    80   454x          });
     81
+    82   454x          if ($ready === false && str_contains((string) $warning, 'FD_SETSIZE')) {
+    83     3x              throw Failures::descriptorLimit();
     84                 }
     85
+    86   451x          if ($ready !== 1) {
+    87   441x              return null;
     88                 }
     89
+    90   431x          $datagram = stream_socket_recvfrom($this->socket, self::MAX_DATAGRAM);
     91
+    92   431x          if ($datagram === false) {
+    93    19x              throw Failures::refused($this->port, $this->address);
     94                 }
     95
+    96   421x          return $datagram;
     97             }
     98
     99             #[Override]
+   100   154x      public function close(): void
    101             {
+   102   154x          if (!$this->closed) {
+   103   154x              $this->closed = true;
+   104   154x              $socket = $this->socket;
    105
+   106   154x              if (\is_resource($socket)) {
+   107   151x                  fclose($socket);
    108                     }
    109                 }
    110             }
    111         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
