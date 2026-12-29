[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Net](README.md) / `Udp.php`

# `packages/async/src/Net/Udp.php`

**100.0%** of lines covered: 46 of 46.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Net/Udp.php) at `c86345e`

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
      7         use PsrComponents\Async\Condition;
      8         use PsrComponents\Async\Exceptions\ConnectFailed;
      9         use PsrComponents\Async\Exceptions\InvalidOption;
     10         use PsrComponents\Async\Internal\Endpoint;
     11         use PsrComponents\Async\Internal\Loop;
     12         use PsrComponents\Async\Internal\Operations;
     13         use PsrComponents\Async\Internal\Options;
     14         use PsrComponents\Async\Internal\Socket;
     15         use PsrComponents\Async\Internal\Strand;
     16
     17         final class Udp
     18         {
     19             public readonly string $local;
     20
     21             public readonly ?string $remote;
     22
     23             private ?string $to = null;
     24
     25             /** @internal */
+    26    91x      public function __construct(private readonly Socket $socket, private readonly Operations $via, private ?Endpoint $peer = null)
     27             {
+    28    91x          $this->local = $socket->local;
+    29    91x          $this->remote = $socket->remote;
     30             }
     31
+    32    87x      public static function bind(string $host, int $port, bool $reusePort = false): self
     33             {
+    34    87x          return self::open(Endpoint::udp($host, $port, 'host', any: true), $reusePort);
     35             }
     36
+    37    23x      public static function connect(string $address, int $port): self
     38             {
+    39    23x          return self::dial(Endpoint::udp($address, $port, 'address'));
     40             }
     41
+    42    83x      public function send(string $datagram, ?string $to = null, float|int|null $timeout = null): bool
     43             {
+    44    83x          $strand = Loop::strand();
     45
+    46    83x          if (!$strand instanceof Strand) {
+    47     1x              return Loop::outside(fn(): bool => $this->send($datagram, $to, $timeout));
     48                 }
     49
+    50    83x          if (($to === null) !== ($this->remote !== null)) {
+    51     4x              throw new InvalidOption('to', $to === null
+    52     4x                  ? 'is required on a bound socket; pass the address to send to as receiveFrom() reports it (127.0.0.1:53 or [::1]:53)'
+    53     4x                  : 'is refused on a connected socket, which sends only to its peer; leave it out, or bind a socket to send to many peers');
     54                 }
     55
+    56    83x          if ($to !== null && $to !== $this->to) {
+    57    61x              $this->peer = Endpoint::peer($to);
+    58    57x              $this->to = $to;
     59                 }
     60
+    61    79x          $peer = $this->peer;
+    62    79x          $socket = $this->socket;
+    63    79x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout));
     64
+    65    79x          if (!$socket->begin($strand, true, $until)) {
+    66     4x              return false;
     67                 }
     68
     69                 try {
+    70    75x              return $this->via->send($strand, $socket, $datagram, $peer, $until);
     71                 } finally {
+    72    75x              $socket->end(true);
     73                 }
     74             }
     75
+    76    45x      public function receive(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?string
     77             {
+    78    45x          return $this->receiveFrom($limit, $timeout, $or)[0] ?? null;
     79             }
     80
     81             /** @return array{string, string}|null */
+    82    49x      public function receiveFrom(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?array
     83             {
+    84    49x          $strand = Loop::strand();
     85
+    86    49x          if (!$strand instanceof Strand) {
+    87     1x              return Loop::outside(fn(): ?array => $this->receiveFrom($limit, $timeout, $or));
     88                 }
     89
+    90    49x          if ($limit < 1 || $limit > 65_535) {
+    91     4x              throw new InvalidOption('limit', sprintf('must be from 1 to 65535, not %d', $limit));
     92                 }
     93
+    94    45x          $socket = $this->socket;
+    95    45x          $queue = $or?->waiters;
+    96    45x          $until = Socket::deadline($timeout === null ? null : Options::nanoseconds('timeout', $timeout));
     97
+    98    45x          if (!$socket->begin($strand, false, $until, $queue)) {
+    99     4x              return null;
    100                 }
    101
    102                 try {
+   103    45x              return $this->via->receive($strand, $socket, $limit, $until, $queue);
    104                 } finally {
+   105    45x              $socket->end(false);
    106                 }
    107             }
    108
+   109    47x      public function close(): void
    110             {
+   111    47x          $this->socket->close();
    112             }
    113
+   114    87x      private static function open(Endpoint $at, bool $reusePort): self
    115             {
+   116    87x          $strand = Loop::strand();
    117
+   118    87x          if (!$strand instanceof Strand) {
+   119     1x              return Loop::outside(static fn(): self => self::open($at, $reusePort));
    120                 }
    121
+   122    87x          $operations = $strand->loop->operations();
    123
+   124    87x          return new self($operations->bind($at, $reusePort), $operations);
    125             }
    126
+   127    19x      private static function dial(Endpoint $to): self
    128             {
+   129    19x          $strand = Loop::strand();
    130
+   131    19x          if (!$strand instanceof Strand) {
+   132     1x              return Loop::outside(static fn(): self => self::dial($to));
    133                 }
    134
+   135    19x          $operations = $strand->loop->operations();
+   136    19x          $socket = $operations->connect($strand, $to, 0);
    137
+   138    11x          return $socket instanceof Socket ? new self($socket, $operations, $to) : throw new ConnectFailed($to->port, [$to->address => 'the system did not connect the socket at once']);
    139             }
    140         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
