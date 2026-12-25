[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `UdpDatagrams.php`

# `packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php`

**100.0%** of lines covered: 37 of 37.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2eb68e9b9c43112d92e7980a9a4b101f58d00f8c/packages/http-client/src/Internal/Quic/Php/UdpDatagrams.php) at `2eb68e9`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    23   419x      private function __construct(private readonly mixed $socket, private readonly int $port) {}
     24
+    25   426x      public static function open(string $host, int $port): self
     26             {
+    27   426x          $undialable = Failures::undialable($host, $port);
     28
+    29   426x          if ($undialable instanceof Failure) {
+    30     8x              throw $undialable;
     31                 }
     32
+    33   420x          [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client('udp://' . $host . ':' . $port));
     34
+    35   420x          if (!\is_resource($socket)) {
+    36     1x              $detail = (string) $warning;
+    37     1x              $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');
     38
+    39     1x              throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, str_replace('stream_socket_client(): ', '', $detail));
     40                 }
     41
+    42   419x          stream_set_blocking($socket, false);
     43
+    44   419x          return new self($socket, $port);
     45             }
     46
     47             #[Override]
+    48   402x      public function socket()
     49             {
     50                 /** @var resource $socket */
+    51   402x          $socket = $this->socket;
     52
+    53   402x          return $socket;
     54             }
     55
     56             #[Override]
+    57   419x      public function send(string $datagram): void
     58             {
+    59   419x          if (!\is_resource($this->socket)) {
+    60     2x              throw Failures::socketClosed();
     61                 }
     62
+    63   419x          [, $warning] = Quietly::run(fn(): int|false => stream_socket_sendto($this->socket, $datagram));
     64
+    65   419x          if (str_contains((string) $warning, 'refused')) {
+    66    12x              throw Failures::refused($this->port);
     67                 }
     68             }
     69
     70             #[Override]
+    71   414x      public function receive(): ?string
     72             {
+    73   414x          if (!\is_resource($this->socket)) {
+    74     1x              throw Failures::socketClosed();
     75                 }
     76
+    77   414x          $read = [$this->socket];
+    78   414x          $write = null;
+    79   414x          $except = null;
+    80   414x          [$ready] = Quietly::run(static function () use (&$read, &$write, &$except): int|false {
+    81   414x              return stream_select($read, $write, $except, 0);
+    82   414x          });
     83
+    84   414x          if ($ready !== 1) {
+    85   406x              return null;
     86                 }
     87
+    88   403x          $datagram = stream_socket_recvfrom($this->socket, self::MAX_DATAGRAM);
     89
+    90   403x          if ($datagram === false) {
+    91    16x              throw Failures::refused($this->port);
     92                 }
     93
+    94   395x          return $datagram;
     95             }
     96
     97             #[Override]
+    98   133x      public function close(): void
     99             {
+   100   133x          if (!$this->closed) {
+   101   133x              $this->closed = true;
+   102   133x              $socket = $this->socket;
    103
+   104   133x              if (\is_resource($socket)) {
+   105   130x                  fclose($socket);
    106                     }
    107                 }
    108             }
    109         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
