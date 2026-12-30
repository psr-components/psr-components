[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Net](README.md) / `Tcp.php`

# `packages/async/src/Net/Tcp.php`

**100.0%** of lines covered: 27 of 27.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Net/Tcp.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Net;
      6
      7         use PsrComponents\Async\Exceptions\InvalidOption;
      8         use PsrComponents\Async\Exceptions\TimedOut;
      9         use PsrComponents\Async\Internal\Attempts;
     10         use PsrComponents\Async\Internal\Endpoint;
     11         use PsrComponents\Async\Internal\Loop;
     12         use PsrComponents\Async\Internal\Options;
     13         use PsrComponents\Async\Internal\Socket;
     14         use PsrComponents\Async\Internal\Strand;
     15         use Throwable;
     16
     17         final class Tcp
     18         {
     19             /** @param string|array<mixed> $address */
+    20   376x      public static function connect(string|array $address, int $port, ?TlsClient $tls = null, float|int|null $timeout = null): Connection
     21             {
+    22   376x          if ($address === []) {
+    23     2x              throw new InvalidOption('address', 'takes an IP address or a list of at least one; resolve a host name to its addresses with psr-components/dns first');
     24                 }
     25
+    26   374x          return self::dial(array_map(static fn(mixed $each): Endpoint => is_string($each)
+    27   374x              ? Endpoint::tcp($each, $port, 'address')
+    28   374x              : throw new InvalidOption('address', sprintf('takes IP addresses as strings, not %s; resolve a host name to its addresses with psr-components/dns first', get_debug_type($each))), is_string($address) ? [$address] : array_values($address)), $tls, $timeout);
     29             }
     30
+    31   713x      public static function listen(string $host, int $port, int $backlog = 4_096, bool $reusePort = false): Listener
     32             {
+    33   713x          return self::open(Endpoint::tcp($host, $port, 'host', any: true), $backlog, $reusePort);
     34             }
     35
     36             /** @param non-empty-list<Endpoint> $to */
+    37   358x      private static function dial(array $to, ?TlsClient $tls, float|int|null $timeout): Connection
     38             {
+    39   358x          $strand = Loop::strand();
     40
+    41   358x          if (!$strand instanceof Strand) {
+    42    10x              return Loop::outside(static fn(): Connection => self::dial($to, $tls, $timeout));
     43                 }
     44
+    45   358x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout));
+    46   358x          $socket = Attempts::race($strand->loop->operations(), $to, $until);
     47
+    48   342x          if (!$socket instanceof Socket) {
+    49    12x              throw new TimedOut((float) $timeout, 'connect');
     50                 }
     51
+    52   330x          $connection = new Connection($socket);
     53
+    54   330x          if ($tls instanceof TlsClient) {
     55                     try {
+    56     6x                  $connection->handshake($strand, $tls, $until, $timeout);
+    57     4x              } catch (Throwable $failed) {
+    58     4x                  $connection->close();
     59
+    60     4x                  throw $failed;
     61                     }
     62                 }
     63
+    64   326x          return $connection;
     65             }
     66
+    67   712x      private static function open(Endpoint $at, int $backlog, bool $reusePort): Listener
     68             {
+    69   712x          if ($backlog < 1) {
+    70     1x              throw new InvalidOption('backlog', sprintf('must be at least 1, not %d', $backlog));
     71                 }
     72
+    73   711x          $strand = Loop::strand();
     74
+    75   711x          if (!$strand instanceof Strand) {
+    76     9x              return Loop::outside(static fn(): Listener => self::open($at, $backlog, $reusePort));
     77                 }
     78
+    79   711x          $operations = $strand->loop->operations();
     80
+    81   711x          return new Listener($operations->listen($at, $backlog, $reusePort), $operations);
     82             }
     83         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
