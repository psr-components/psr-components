[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Io](README.md) / `Dial.php`

# `packages/http-client/src/Internal/Io/Dial.php`

**100.0%** of lines covered: 94 of 94.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Io/Dial.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | added | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Io;
      6
      7         use Psr\Http\Message\UriInterface;
      8         use PsrComponents\Async\Exceptions\ConnectFailed;
      9         use PsrComponents\Async\Exceptions\DescriptorLimit;
     10         use PsrComponents\Async\Exceptions\TimedOut;
     11         use PsrComponents\Async\Exceptions\TlsFailed;
     12         use PsrComponents\Async\Net\Connection;
     13         use PsrComponents\Async\Net\Tcp;
     14         use PsrComponents\Async\Net\TlsClient;
     15         use PsrComponents\Async\Scope;
     16         use PsrComponents\Dns\ResolverExceptionInterface;
     17         use PsrComponents\Dns\ResolverInterface;
     18         use PsrComponents\Http\Client\Internal\Host;
     19         use PsrComponents\Http\Client\Internal\Quote;
     20         use PsrComponents\Http\Client\Internal\TlsClients;
     21         use PsrComponents\Http\Client\NetworkFailure;
     22         use PsrComponents\Http\Client\Tls;
     23
     24         /**
     25          * @internal
     26          */
     27         final readonly class Dial
     28         {
     29             private const string NON_ASCII = '/%[89a-f][0-9a-f]|[^\x00-\x7F]/i';
     30
     31             private const string NUMBER = '/\A(?:[0-9]+|0[xX][0-9A-Fa-f]*)\z/';
     32
     33             /** @param non-empty-list<string>|null $literal */
+    34   811x      private function __construct(
     35                 public string $host,
     36                 public int $port,
     37                 public Deadline $deadline,
     38                 private bool $secure,
     39                 private float $connectTimeout,
     40                 private bool $byRequest,
     41                 private ?array $literal,
+    42   811x      ) {}
     43
     44             /** @param list<string> $alpn */
+    45   652x      public static function tcp(UriInterface $uri, Tls $tls, array $alpn, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline): Connection
     46             {
+    47   652x          $dial = self::to($uri, $connectTimeout, $deadline);
+    48   598x          $client = $dial->client($tls, $alpn);
     49
+    50   597x          return $dial->connect($dial->addresses($resolver), $client);
     51             }
     52
+    53   869x      public static function to(UriInterface $uri, float $connectTimeout, Deadline $deadline): self
     54             {
+    55   869x          $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
+    56   869x          $secure = strtolower($uri->getScheme()) === 'https';
+    57   869x          $port = $uri->getPort() ?? ($secure ? 443 : 80);
+    58   869x          $bare = Host::bare($uri->getHost());
     59
+    60   840x          if ($port < 1 || $port > 65_535) {
+    61     6x              throw new Failure(NetworkFailure::Connect, sprintf('cannot connect to %s on port %d: a port must be between 1 and 65535', Quote::text($bare), $port));
     62                 }
     63
+    64   835x          $address = Host::address($bare);
     65
+    66   835x          if (!$address) {
+    67   126x              self::refuse($bare);
     68                 }
     69
+    70   811x          return new self($bare, $port, $connectDeadline, $secure, $connectTimeout, $connectDeadline === $deadline, $address ? [$bare] : null);
     71             }
     72
     73             /** @param list<string> $alpn */
+    74   634x      public function client(Tls $tls, array $alpn): ?TlsClient
     75             {
+    76   634x          return $this->secure ? TlsClients::of($tls, $this->host, $alpn) : null;
     77             }
     78
     79             /** @return non-empty-list<string> */
+    80   809x      public function addresses(ResolverInterface $resolver): array
     81             {
+    82   809x          if ($this->literal !== null) {
+    83   716x              return $this->literal;
     84                 }
     85
+    86    99x          $left = $this->deadline->remaining();
     87
+    88    99x          if ($left <= 0.0) {
+    89     2x              throw new Failure(NetworkFailure::Resolve, sprintf('%s was not resolved: %s', Quote::text($this->host), $this->noTime()));
     90                 }
     91
+    92    97x          $host = $this->host;
     93
     94                 try {
+    95    97x              $answer = Scope::open(static fn(): array => $resolver->resolve($host), timeout: $left);
+    96    17x          } catch (ResolverExceptionInterface $error) {
+    97    12x              throw new Failure(NetworkFailure::Resolve, sprintf('cannot resolve %s: %s', Quote::text($host), $error->getMessage()), previous: $error);
+    98     5x          } catch (TimedOut $error) {
+    99     4x              throw new Failure(NetworkFailure::Resolve, sprintf('%s did not resolve: %s, or check that the resolver answers', Quote::text($host), $this->within($left)), previous: $error);
    100                 }
    101
+   102    80x          $addresses = array_values(array_filter($answer, Host::address(...)));
    103
+   104    80x          if ($addresses === []) {
+   105    21x              throw new Failure(NetworkFailure::Resolve, sprintf('%s resolved to no IP address the client can connect to: the resolver returned %s. Check that the resolver answers IP addresses for it', Quote::text($host), Quote::list($answer)));
    106                 }
    107
+   108    59x          return $addresses;
    109             }
    110
    111             /** @param non-empty-list<string> $addresses */
+   112   745x      private function left(array $addresses): float
    113             {
+   114   745x          $left = $this->deadline->remaining();
    115
+   116   745x          if ($left <= 0.0) {
+   117     6x              throw new Failure(NetworkFailure::Connect, sprintf('no connection to %s on port %d (%s) was tried: %s', Quote::text($this->host), $this->port, Quote::list($addresses), $this->noTime()));
    118                 }
    119
+   120   741x          return $left;
    121             }
    122
    123             /** @param non-empty-list<string> $addresses */
+   124   190x      public function ensureTimeLeft(array $addresses): float
    125             {
+   126   190x          return $this->left($addresses);
    127             }
    128
+   129     9x      public function afterLookup(float $left): string
    130             {
+   131     9x          $used = $this->connectTimeout - $left;
    132
+   133     9x          return $this->byRequest || $used < 0.01
+   134     8x              ? $this->within($left)
+   135     9x              : sprintf("connectTimeout's %s seconds ran out, and the lookup used %s seconds of them. Raise connectTimeout", $this->connectTimeout, round($used, 3));
    136             }
    137
    138             /** @param non-empty-list<string> $addresses */
+   139   594x      public function connect(array $addresses, ?TlsClient $client): Connection
    140             {
+   141   594x          $left = $this->left($addresses);
+   142   590x          $host = Quote::text($this->host);
+   143   590x          $port = $this->port;
    144
    145                 try {
+   146   590x              return Tcp::connect($addresses, $port, $client, timeout: $left);
+   147    61x          } catch (ConnectFailed $error) {
+   148    30x              throw new Failure(NetworkFailure::Connect, sprintf('cannot connect to %s on port %d (%s). Check that a server listens there and that the address is reachable', $host, $port, self::answers($error->answers)), previous: $error);
+   149    31x          } catch (TimedOut $error) {
+   150    14x              throw $error->operation === 'handshake'
+   151     8x                  ? new Failure(NetworkFailure::Tls, sprintf('the TLS handshake with %s did not finish: %s, or check that the server speaks TLS on port %d', $host, $this->within($left), $port), previous: $error)
+   152    14x                  : new Failure(NetworkFailure::Connect, sprintf('the connection to %s on port %d did not open: %s, or check that the address is reachable and that no firewall drops the connection (%s)', $host, $port, $this->within($left), self::answers($error->answers)), previous: $error);
+   153    18x          } catch (DescriptorLimit $error) {
+   154     3x              throw new Failure(NetworkFailure::Connect, sprintf('the socket has descriptor %d or higher, which is beyond what stream_select() can watch. Keep fewer files and sockets open, or run where the runtime waits with Io\\Poll (PHP 8.6 or later, except on Windows)', $error->limit), previous: $error);
+   155    15x          } catch (TlsFailed $error) {
+   156     5x              throw new Failure(NetworkFailure::Tls, $error->legacy
+   157     1x                  ? sprintf('the TLS handshake with %s failed (%s). The server ended it with a handshake failure, so it may offer only older TLS 1.2 suites: upgrade the server if you can, or pass tls: new Tls(legacy: true)', $host, $error->reason)
+   158     5x                  : sprintf("the TLS handshake with %s failed (%s). Check that the server's certificate is for %s and signed by an authority the client trusts (pass caFile or caPath to Tls for a private one), and that the server speaks TLS 1.2 or 1.3", $host, $error->reason, $host), previous: $error);
    159                 }
    160             }
    161
+   162   126x      private static function refuse(string $bare): void
    163             {
+   164   126x          if (preg_match(self::NON_ASCII, $bare) === 1) {
+   165     5x              throw new Failure(NetworkFailure::Resolve, sprintf('%s is not an ASCII host name: convert an international domain name to its ASCII form with idn_to_ascii() first', Quote::text($bare)));
    166                 }
    167
+   168   121x          if (str_contains($bare, ':')) {
+   169     3x              throw new Failure(NetworkFailure::Resolve, sprintf('%s is neither a host name nor an IP address the client can connect to; an IPv6 zone, after %%25 or %%, is 1 to 32 letters, digits, dots, hyphens and underscores', Quote::text($bare)));
    170                 }
    171
+   172   118x          $name = str_ends_with($bare, '.') ? substr($bare, 0, -1) : $bare;
+   173   118x          $dot = strrpos($name, '.');
    174
+   175   118x          if (preg_match(self::NUMBER, $dot === false ? $name : substr($name, $dot + 1)) === 1) {
+   176    17x              $full = self::ipv4($name);
    177
+   178    17x              throw new Failure(NetworkFailure::Resolve, $full === null
+   179     6x                  ? sprintf('%s ends in a number, so some systems read it as an IPv4 address and others as a name: write an IPv4 address in full as four decimal numbers, or use a name whose last label is not a number', Quote::text($bare))
+   180    17x                  : sprintf('%s is the IPv4 address %s written in a form that systems read differently: write it in full, as %s', Quote::text($bare), $full, $full));
    181                 }
    182             }
    183
+   184    17x      private static function ipv4(string $name): ?string
    185             {
+   186    17x          $labels = explode('.', $name);
+   187    17x          $count = count($labels);
    188
+   189    17x          if ($count > 4) {
+   190     1x              return null;
    191                 }
    192
+   193    16x          $value = 0;
    194
+   195    16x          foreach ($labels as $position => $label) {
+   196    16x              if (preg_match('/\A(?:0[xX]0*([0-9A-Fa-f]{0,8})|0+([0-7]{1,11})|([1-9][0-9]{0,9})|(0))\z/', $label, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
+   197     3x                  return null;
    198                     }
    199
+   200    13x              $number = match (true) {
+   201    13x                  $match[1] !== null => (int) hexdec('0' . $match[1]),
+   202    11x                  $match[2] !== null => (int) octdec($match[2]),
+   203    11x                  $match[3] !== null => (int) $match[3],
+   204     4x                  default => 0,
    205                     };
+   206    13x              $last = $position === $count - 1;
    207
+   208    13x              if ($number >= ($last ? 256 ** (5 - $count) : 256)) {
+   209     2x                  return null;
    210                     }
    211
+   212    12x              $value += $last ? $number : $number << (24 - 8 * $position);
    213                 }
    214
+   215    11x          return long2ip($value);
    216             }
    217
    218             /** @param array<string, ?string> $answers */
+   219    36x      private static function answers(array $answers): string
    220             {
+   221    36x          $tried = [];
    222
+   223    36x          foreach ($answers as $address => $answer) {
+   224    36x              $tried[] = $address . ': ' . ($answer ?? 'no answer yet');
    225                 }
    226
+   227    36x          return Quote::list($tried, '; ');
    228             }
    229
+   230    24x      private function within(float $left): string
    231             {
+   232    24x          return $this->byRequest
+   233     8x              ? sprintf("the request's timeout ran out, with %s seconds of it left for this step. Raise the request's timeout", round($left, 3))
+   234    24x              : sprintf("connectTimeout's %s seconds ran out. Raise connectTimeout", $this->connectTimeout);
    235             }
    236
+   237     6x      private function noTime(): string
    238             {
+   239     6x          return $this->byRequest
+   240     6x              ? "the request's timeout had run out. Raise the request's timeout"
+   241     6x              : sprintf("connectTimeout's %s seconds had run out. Raise connectTimeout", $this->connectTimeout);
    242             }
    243         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
