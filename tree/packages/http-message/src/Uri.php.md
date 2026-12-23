[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-message](../README.md) / [src](README.md) / `Uri.php`

# `packages/http-message/src/Uri.php`

**100.0%** of lines covered: 127 of 127.

[View on GitHub](https://github.com/psr-components/psr-components/blob/cf5e771d2c6c8cd896e11f14e4b8984d75cd52f0/packages/http-message/src/Uri.php) at `cf5e771`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Message;
      6
      7         use Error;
      8         use NoDiscard;
      9         use Override;
     10         use Psr\Http\Message\UriInterface;
     11         use PsrComponents\Http\Message\Exceptions\InvalidUri;
     12         use Uri\Rfc3986\Uri as Rfc3986;
     13
     14         final class Uri implements UriInterface
     15         {
     16             private const string IDN = 'convert an international domain name to its ASCII form with idn_to_ascii() first';
     17
     18             private const string NON_ASCII = '/%[89a-f][0-9a-f]|[^\x00-\x7F]/i';
     19
     20             private const string PLAIN = "/^[A-Za-z0-9\-._~:\/?@!$&'()*+,;=]*+(?:#[A-Za-z0-9\-._~:\/?@!$&'()*+,;=]*+)?$/D";
     21
     22             private const string FAST = "`^([A-Za-z][A-Za-z0-9+.\\-]*+)://(?:((?:[A-Za-z0-9\\-._~!$&'()*+,;=:]++|%[0-9A-Fa-f]{2})*+)@)?([A-Za-z0-9\\-._~!$&'()*+,;=]++)(?::([0-9]{1,5}))?(/(?:[A-Za-z0-9\\-._~!$&'()*+,;=:@/]++|%[0-9A-Fa-f]{2})*+)?(?:\\?((?:[A-Za-z0-9\\-._~!$&'()*+,;=:@/?]++|%[0-9A-Fa-f]{2})*+))?(?:\\#((?:[A-Za-z0-9\\-._~!$&'()*+,;=:@/?]++|%[0-9A-Fa-f]{2})*+))?$`D";
     23
     24             private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443];
     25
     26             private string $scheme;
     27
     28             private string $userInfo;
     29
     30             private string $host;
     31
     32             private ?int $port;
     33
     34             private string $path;
     35
     36             private string $query;
     37
     38             private string $fragment;
     39
+    40  1304x      public function __construct(string $uri = '')
     41             {
+    42  1304x          if (preg_match(self::FAST, $uri, $matches) === 1) {
+    43  1064x              $this->scheme = strtolower($matches[1]);
+    44  1064x              $this->userInfo = $matches[2];
+    45  1064x              $this->host = strtolower($matches[3]);
+    46  1064x              $this->port = ($matches[4] ?? '') === '' ? null : self::port((int) $matches[4]);
+    47  1060x              $this->path = $matches[5] ?? '';
+    48  1060x              $this->query = $matches[6] ?? '';
+    49  1060x              $this->fragment = $matches[7] ?? '';
     50
+    51  1060x              return;
     52                 }
     53
+    54   287x          $this->parse($uri);
     55             }
     56
     57             /**
     58              * @return array{scheme: string, userInfo: string, host: string, port: ?int, path: string, query: string, fragment: string}
     59              */
+    60    37x      public function __serialize(): array
     61             {
+    62    37x          return [
+    63    37x              'scheme' => $this->scheme,
+    64    37x              'userInfo' => $this->userInfo,
+    65    37x              'host' => $this->host,
+    66    37x              'port' => $this->port,
+    67    37x              'path' => $this->path,
+    68    37x              'query' => $this->query,
+    69    37x              'fragment' => $this->fragment,
+    70    37x          ];
     71             }
     72
     73             /**
     74              * @param array<array-key, mixed> $data
     75              */
+    76    36x      public function __unserialize(array $data): void
     77             {
+    78    36x          $scheme = $data['scheme'] ?? null;
+    79    36x          $userInfo = $data['userInfo'] ?? null;
+    80    36x          $host = $data['host'] ?? null;
+    81    36x          $port = $data['port'] ?? null;
+    82    36x          $path = $data['path'] ?? null;
+    83    36x          $query = $data['query'] ?? null;
+    84    36x          $fragment = $data['fragment'] ?? null;
     85
+    86    36x          if (!is_string($scheme) || !is_string($userInfo) || !is_string($host) || !array_key_exists('port', $data) || ($port !== null && !is_int($port)) || !is_string($path) || !is_string($query) || !is_string($fragment)) {
+    87     1x              throw new Error(sprintf('Invalid serialization data for %s object', self::class));
     88                 }
     89
+    90    36x          $uri = new self()->withScheme($scheme)->withHost($host)->withPort($port)->withPath($path)->withQuery($query)->withFragment($fragment);
+    91    36x          $this->scheme = $uri->scheme;
+    92    36x          $this->userInfo = self::encode($userInfo, ':');
+    93    36x          $this->host = $uri->host;
+    94    36x          $this->port = $uri->port;
+    95    36x          $this->path = $uri->path;
+    96    36x          $this->query = $uri->query;
+    97    36x          $this->fragment = $uri->fragment;
     98             }
     99
    100             #[Override]
+   101   968x      public function getScheme(): string
    102             {
+   103   968x          return $this->scheme;
    104             }
    105
    106             #[Override]
+   107  1029x      public function getAuthority(): string
    108             {
+   109  1029x          if ($this->host === '') {
+   110    32x              return '';
    111                 }
    112
+   113  1001x          $port = $this->getPort();
    114
+   115  1001x          return ($this->userInfo === '' ? '' : $this->userInfo . '@') . $this->host . ($port === null ? '' : ':' . $port);
    116             }
    117
    118             #[Override]
+   119   669x      public function getUserInfo(): string
    120             {
+   121   669x          return $this->userInfo;
    122             }
    123
    124             #[Override]
+   125  1244x      public function getHost(): string
    126             {
+   127  1244x          return $this->host;
    128             }
    129
    130             #[Override]
+   131  1278x      public function getPort(): ?int
    132             {
+   133  1278x          return $this->port === (self::DEFAULT_PORTS[$this->scheme] ?? null) ? null : $this->port;
    134             }
    135
    136             #[Override]
+   137  1012x      public function getPath(): string
    138             {
+   139  1012x          return str_starts_with($this->path, '//') ? '/' . ltrim($this->path, '/') : $this->path;
    140             }
    141
    142             #[Override]
+   143   970x      public function getQuery(): string
    144             {
+   145   970x          return $this->query;
    146             }
    147
    148             #[Override]
+   149    39x      public function getFragment(): string
    150             {
+   151    39x          return $this->fragment;
    152             }
    153
    154             #[Override]
    155             #[NoDiscard]
+   156   134x      public function withScheme(string $scheme): static
    157             {
+   158   134x          if ($scheme !== '' && preg_match('/^[a-z][a-z0-9+.\-]*$/iD', $scheme) !== 1) {
+   159     5x              throw new InvalidUri($scheme, 'scheme', 'use a letter followed by letters, digits, "+", "-" or "."');
    160                 }
    161
+   162   130x          $new = clone $this;
+   163   130x          $new->scheme = strtolower($scheme);
    164
+   165   130x          return $new;
    166             }
    167
    168             #[Override]
    169             #[NoDiscard]
+   170   634x      public function withUserInfo(string $user, ?string $password = null): static
    171             {
+   172   634x          $userInfo = $user === '' ? '' : self::encode($user, '');
    173
+   174   634x          if ($userInfo !== '' && $password !== null && $password !== '') {
+   175     6x              $userInfo .= ':' . self::encode($password, ':');
    176                 }
    177
+   178   634x          $new = clone $this;
+   179   634x          $new->userInfo = $userInfo;
    180
+   181   634x          return $new;
    182             }
    183
    184             #[Override]
    185             #[NoDiscard]
+   186   124x      public function withHost(string $host): static
    187             {
+   188   124x          $host = strtolower($host);
+   189   124x          $parsed = $host === '' ? null : Rfc3986::parse('//' . $host);
    190
+   191   124x          if (preg_match(self::NON_ASCII, $host) === 1) {
+   192     2x              throw new InvalidUri($host, 'host', self::IDN);
    193                 }
    194
+   195   122x          if (str_contains($host, '%')) {
+   196     4x              throw new InvalidUri($host, 'host', 'use a registered name, an IPv4 address or a bracketed IPv6 address');
    197                 }
    198
+   199   118x          if ($host !== '' && ($parsed?->getRawHost() !== $host || $parsed->getRawPath() !== '' || $parsed->getPort() !== null || $parsed->getRawUserInfo() !== null)) {
+   200     7x              throw new InvalidUri($host, 'host', 'use a registered name, an IPv4 address or a bracketed IPv6 address');
    201                 }
    202
+   203   112x          $new = clone $this;
+   204   112x          $new->host = $host;
    205
+   206   112x          return $new;
    207             }
    208
    209             #[Override]
    210             #[NoDiscard]
+   211   115x      public function withPort(?int $port): static
    212             {
+   213   115x          $new = clone $this;
+   214   115x          $new->port = self::port($port);
    215
+   216   109x          return $new;
    217             }
    218
    219             #[Override]
    220             #[NoDiscard]
+   221   112x      public function withPath(string $path): static
    222             {
+   223   112x          $new = clone $this;
+   224   112x          $new->path = self::encode($path, ':@\/');
    225
+   226   112x          return $new;
    227             }
    228
    229             #[Override]
    230             #[NoDiscard]
+   231   567x      public function withQuery(string $query): static
    232             {
+   233   567x          $new = clone $this;
+   234   567x          $new->query = self::encode($query, ':@\/?');
    235
+   236   567x          return $new;
    237             }
    238
    239             #[Override]
    240             #[NoDiscard]
+   241   543x      public function withFragment(string $fragment): static
    242             {
+   243   543x          $new = clone $this;
+   244   543x          $new->fragment = self::encode($fragment, ':@\/?');
    245
+   246   543x          return $new;
    247             }
    248
    249             #[Override]
+   250  1027x      public function __toString(): string
    251             {
+   252  1027x          $authority = $this->getAuthority();
+   253  1027x          $hasAuthority = $authority !== '' || ($this->scheme === 'file' && str_starts_with($this->path, '/'));
+   254  1027x          $path = $this->path;
    255
+   256  1027x          if ($hasAuthority && $path !== '' && $path[0] !== '/') {
+   257     1x              $path = '/' . $path;
+   258  1026x          } elseif (!$hasAuthority && str_starts_with($path, '//')) {
+   259     2x              $path = '/' . ltrim($path, '/');
+   260  1024x          } elseif (!$hasAuthority && $this->scheme === '' && str_contains(explode('/', $path, 2)[0], ':')) {
+   261     1x              $path = './' . $path;
    262                 }
    263
+   264  1027x          return ($this->scheme === '' ? '' : $this->scheme . ':')
+   265  1027x              . ($hasAuthority ? '//' . $authority : '')
+   266  1027x              . $path
+   267  1027x              . ($this->query === '' ? '' : '?' . $this->query)
+   268  1027x              . ($this->fragment === '' ? '' : '#' . $this->fragment);
    269             }
    270
+   271   287x      private function parse(string $uri): void
    272             {
+   273   287x          $parsed = Rfc3986::parse(preg_match(self::PLAIN, $uri) === 1 ? $uri : self::escape($uri));
    274
+   275   287x          if (!$parsed instanceof Rfc3986) {
+   276    10x              throw new InvalidUri($uri);
    277                 }
    278
+   279   277x          $rawHost = $parsed->getRawHost();
+   280   277x          $host = strtolower($rawHost ?? '');
    281
+   282   277x          if (str_contains($host, '%')) {
+   283     6x              throw preg_match(self::NON_ASCII, $host) === 1 ? new InvalidUri($host, 'host', self::IDN) : new InvalidUri($uri);
    284                 }
    285
+   286   271x          $this->scheme = strtolower($parsed->getRawScheme() ?? '');
    287
+   288   271x          if ($host === '' && $rawHost !== null && isset(self::DEFAULT_PORTS[$this->scheme])) {
+   289     7x              throw new InvalidUri($uri);
    290                 }
    291
+   292   264x          $this->userInfo = $parsed->getRawUserInfo() ?? '';
+   293   264x          $this->host = $host;
+   294   264x          $this->port = self::port($parsed->getPort());
+   295   263x          $this->path = $parsed->getRawPath();
+   296   263x          $this->query = $parsed->getRawQuery() ?? '';
+   297   263x          $this->fragment = $parsed->getRawFragment() ?? '';
    298             }
    299
+   300   967x      private static function port(?int $port): ?int
    301             {
+   302   967x          if ($port !== null && ($port < 0 || $port > 65535)) {
+   303    13x              throw new InvalidUri((string) $port, 'port', 'use a number from 0 to 65535');
    304                 }
    305
+   306   958x          return $port;
    307             }
    308
+   309    26x      private static function escape(string $uri): string
    310             {
+   311    26x          preg_match('#^(?:[A-Za-z][A-Za-z0-9+.\-]*:)?(?://[^/?\#]*)?#', $uri, $matches);
+   312    26x          $head = $matches[0] ?? '';
+   313    26x          $rest = substr($uri, strlen($head));
+   314    26x          $hash = strpos($rest, '#');
+   315    26x          $head = self::encode($head, ':\/\[\]@');
    316
+   317    26x          if ($hash === false) {
+   318    22x              return $head . self::encode($rest, ':@\/?');
    319                 }
    320
+   321     4x          return $head . self::encode(substr($rest, 0, $hash), ':@\/?') . '#' . self::encode(substr($rest, $hash + 1), ':@\/?');
    322             }
    323
+   324   592x      private static function encode(string $value, string $allowed): string
    325             {
+   326   592x          return (string) preg_replace_callback(
+   327   592x              '/[^A-Za-z0-9\-._~!$&\'()*+,;=%' . $allowed . ']++|%(?![A-Fa-f0-9]{2})/',
+   328   592x              static fn(array $match): string => rawurlencode($match[0]),
+   329   592x              $value,
+   330   592x          );
    331             }
    332         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
