[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Net](README.md) / `Udp.php`

# `packages/async/src/Net/Udp.php`

**100.0%** of lines covered: 62 of 62.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Net/Udp.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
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
+    26  1257x      public function __construct(private readonly Socket $socket, private readonly Operations $via, private ?Endpoint $peer = null)
     27             {
+    28  1257x          $this->local = $socket->local;
+    29  1257x          $this->remote = $socket->remote;
     30             }
     31
+    32   708x      public static function bind(string $host, int $port, bool $reusePort = false): self
     33             {
+    34   708x          return self::open(Endpoint::udp($host, $port, 'host', any: true), $reusePort);
     35             }
     36
+    37  1034x      public static function connect(string $address, int $port): self
     38             {
+    39  1034x          return self::dial(Endpoint::udp($address, $port, 'address'));
     40             }
     41
+    42  1028x      public function send(string $datagram, ?string $to = null, float|int|null $timeout = null): bool
     43             {
+    44  1028x          $strand = Loop::strand();
     45
+    46  1028x          if (!$strand instanceof Strand) {
+    47    25x              return Loop::outside(fn(): bool => $this->send($datagram, $to, $timeout));
     48                 }
     49
+    50  1028x          if (($to === null) !== ($this->remote !== null)) {
+    51     4x              throw new InvalidOption('to', $to === null
+    52     4x                  ? 'is required on a bound socket; pass the address to send to as receiveFrom() reports it (127.0.0.1:53 or [::1]:53)'
+    53     4x                  : 'is refused on a connected socket, which sends only to its peer; leave it out, or bind a socket to send to many peers');
     54                 }
     55
+    56  1028x          if ($to !== null && $to !== $this->to) {
+    57   431x              $this->peer = Endpoint::peer($to);
+    58   427x              $this->to = $to;
     59                 }
     60
+    61  1024x          $peer = $this->peer;
+    62  1024x          $socket = $this->socket;
     63
+    64  1024x          if ($timeout === 0 || $timeout === 0.0) {
+    65   506x              return $socket->free(true) && $this->via->send($strand, $socket, $datagram, $peer, 0);
     66                 }
     67
+    68   536x          $until = self::until($timeout);
     69
+    70   536x          if (!$socket->begin($strand, true, $until)) {
+    71     2x              return false;
     72                 }
     73
     74                 try {
+    75   532x              return $this->via->send($strand, $socket, $datagram, $peer, $until);
     76                 } finally {
+    77   532x              $socket->end(true);
     78                 }
     79             }
     80
+    81   998x      public function receive(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?string
     82             {
+    83   998x          $strand = Loop::strand();
     84
+    85   998x          if (!$strand instanceof Strand) {
+    86    13x              return Loop::outside(fn(): ?string => $this->receive($limit, $timeout, $or));
     87                 }
     88
+    89   998x          if ($limit < 1 || $limit > 65_535) {
+    90     4x              throw new InvalidOption('limit', sprintf('must be from 1 to 65535, not %d', $limit));
     91                 }
     92
+    93   994x          $socket = $this->socket;
+    94   994x          $queue = $or?->waiters;
     95
+    96   994x          if ($timeout === 0 || $timeout === 0.0) {
+    97   590x              return $socket->free(false) ? $this->via->receive($strand, $socket, $limit, 0, $queue) : null;
     98                 }
     99
+   100   945x          $until = self::until($timeout);
    101
+   102   945x          if (!$socket->begin($strand, false, $until, $queue)) {
+   103     4x              return null;
    104                 }
    105
    106                 try {
+   107   945x              return $this->via->receive($strand, $socket, $limit, $until, $queue);
    108                 } finally {
+   109   945x              $socket->end(false);
    110                 }
    111             }
    112
    113             /** @return array{string, string}|null */
+   114   444x      public function receiveFrom(int $limit = 65_535, float|int|null $timeout = null, ?Condition $or = null): ?array
    115             {
+   116   444x          $strand = Loop::strand();
    117
+   118   444x          if (!$strand instanceof Strand) {
+   119     1x              return Loop::outside(fn(): ?array => $this->receiveFrom($limit, $timeout, $or));
    120                 }
    121
+   122   444x          if ($limit < 1 || $limit > 65_535) {
+   123     4x              throw new InvalidOption('limit', sprintf('must be from 1 to 65535, not %d', $limit));
    124                 }
    125
+   126   440x          $socket = $this->socket;
+   127   440x          $queue = $or?->waiters;
+   128   440x          $until = self::until($timeout);
    129
+   130   440x          if (!$socket->begin($strand, false, $until, $queue)) {
+   131     4x              return null;
    132                 }
    133
    134                 try {
+   135   436x              return $this->via->receiveFrom($strand, $socket, $limit, $until, $queue);
    136                 } finally {
+   137   436x              $socket->end(false);
    138                 }
    139             }
    140
+   141   833x      public function close(): void
    142             {
+   143   833x          $this->socket->close();
    144             }
    145
+   146  1083x      private static function until(float|int|null $timeout): ?int
    147             {
+   148  1083x          return $timeout === null ? null : ($timeout === 0 || $timeout === 0.0 ? 0 : Socket::deadline(Options::nanoseconds('timeout', $timeout)));
    149             }
    150
+   151   708x      private static function open(Endpoint $at, bool $reusePort): self
    152             {
+   153   708x          $strand = Loop::strand();
    154
+   155   708x          if (!$strand instanceof Strand) {
+   156     1x              return Loop::outside(static fn(): self => self::open($at, $reusePort));
    157                 }
    158
+   159   708x          $operations = $strand->loop->operations();
    160
+   161   708x          return new self($operations->bind($at, $reusePort), $operations);
    162             }
    163
+   164  1030x      private static function dial(Endpoint $to): self
    165             {
+   166  1030x          $strand = Loop::strand();
    167
+   168  1030x          if (!$strand instanceof Strand) {
+   169    25x              return Loop::outside(static fn(): self => self::dial($to));
    170                 }
    171
+   172  1030x          $operations = $strand->loop->operations();
+   173  1030x          $socket = $operations->connect($strand, $to, 0);
    174
+   175  1012x          return $socket instanceof Socket ? new self($socket, $operations, $to) : throw new ConnectFailed($to->port, [$to->address => 'the system did not connect the socket at once']);
    176             }
    177         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
