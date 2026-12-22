[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `UdpDatagrams.php`

# `packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php`

**100.0%** of lines covered: 29 of 29.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     10         use PsrComponents\Http\Client\NetworkFailure;
     11
     12         /**
     13          * @internal
     14          */
     15         final class UdpDatagrams implements Datagrams
     16         {
     17             private const int MAX_DATAGRAM = 65_527;
     18
     19             private bool $closed = false;
     20
     21             /** @param resource $socket */
+    22   310x      private function __construct(private readonly mixed $socket, private readonly int $port) {}
     23
+    24   311x      public static function open(string $host, int $port): self
     25             {
+    26   311x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('udp://' . $host . ':' . $port));
     27
+    28   311x          if (!\is_resource($socket)) {
+    29     1x              $detail = (string) $warning;
+    30     1x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     31
+    32     1x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, str_replace('stream_socket_client(): ', '', $detail));
     33                 }
     34
+    35   310x          stream_set_blocking($socket, false);
     36
+    37   310x          return new self($socket, $port);
     38             }
     39
     40             #[Override]
+    41   301x      public function socket()
     42             {
+    43   301x          return $this->socket;
     44             }
     45
     46             #[Override]
+    47   310x      public function send(string $datagram): void
     48             {
+    49   310x          [, $warning] = Quietly::run(fn(): int|false => stream_socket_sendto($this->socket, $datagram));
     50
+    51   310x          if (str_contains((string) $warning, 'refused')) {
+    52     4x              throw $this->unreachable();
     53                 }
     54             }
     55
     56             #[Override]
+    57   309x      public function receive(): ?string
     58             {
+    59   309x          $read = [$this->socket];
+    60   309x          $write = null;
+    61   309x          $except = null;
+    62   309x          [$ready] = Quietly::run(static function () use (&$read, &$write, &$except): int|false {
+    63   309x              return stream_select($read, $write, $except, 0);
+    64   309x          });
     65
+    66   309x          if ($ready !== 1) {
+    67   301x              return null;
     68                 }
     69
+    70   298x          $datagram = stream_socket_recvfrom($this->socket, self::MAX_DATAGRAM);
     71
+    72   298x          if ($datagram === false) {
+    73     9x              throw $this->unreachable();
     74                 }
     75
+    76   290x          return $datagram;
     77             }
     78
     79             #[Override]
+    80    90x      public function close(): void
     81             {
+    82    90x          if (!$this->closed) {
+    83    90x              $this->closed = true;
+    84    90x              $socket = $this->socket;
+    85    90x              fclose($socket);
     86                 }
     87             }
     88
+    89    12x      private function unreachable(): Failure
     90             {
+    91    12x          return new Failure(NetworkFailure::Connect, \sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $this->port));
     92             }
     93         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
