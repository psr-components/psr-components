[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `UdpDatagrams.php`

# `packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php`

**100.0%** of lines covered: 28 of 28.

[View on GitHub](https://github.com/psr-components/psr-components/blob/e0a16b11aeaeaf92954cc37583981416bd5b5799/packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php) at `e0a16b1`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     22             /** @param resource $socket */
+    23   387x      private function __construct(private readonly mixed $socket, private readonly int $port) {}
     24
+    25   388x      public static function open(string $host, int $port): self
     26             {
+    27   388x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('udp://' . $host . ':' . $port));
     28
+    29   388x          if (!\is_resource($socket)) {
+    30     1x              $detail = (string) $warning;
+    31     1x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     32
+    33     1x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, str_replace('stream_socket_client(): ', '', $detail));
     34                 }
     35
+    36   387x          stream_set_blocking($socket, false);
     37
+    38   387x          return new self($socket, $port);
     39             }
     40
     41             #[Override]
+    42   370x      public function socket()
     43             {
+    44   370x          return $this->socket;
     45             }
     46
     47             #[Override]
+    48   387x      public function send(string $datagram): void
     49             {
+    50   387x          [, $warning] = Quietly::run(fn(): int|false => stream_socket_sendto($this->socket, $datagram));
     51
+    52   387x          if (str_contains((string) $warning, 'refused')) {
+    53    11x              throw Failures::refused($this->port);
     54                 }
     55             }
     56
     57             #[Override]
+    58   382x      public function receive(): ?string
     59             {
+    60   382x          $read = [$this->socket];
+    61   382x          $write = null;
+    62   382x          $except = null;
+    63   382x          [$ready] = Quietly::run(static function () use (&$read, &$write, &$except): int|false {
+    64   382x              return stream_select($read, $write, $except, 0);
+    65   382x          });
     66
+    67   382x          if ($ready !== 1) {
+    68   374x              return null;
     69                 }
     70
+    71   371x          $datagram = stream_socket_recvfrom($this->socket, self::MAX_DATAGRAM);
     72
+    73   371x          if ($datagram === false) {
+    74    14x              throw Failures::refused($this->port);
     75                 }
     76
+    77   363x          return $datagram;
     78             }
     79
     80             #[Override]
+    81   127x      public function close(): void
     82             {
+    83   127x          if (!$this->closed) {
+    84   127x              $this->closed = true;
+    85   127x              $socket = $this->socket;
+    86   127x              fclose($socket);
     87                 }
     88             }
     89         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
