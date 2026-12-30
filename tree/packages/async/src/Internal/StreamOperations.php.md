[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `StreamOperations.php`

# `packages/async/src/Internal/StreamOperations.php`

**100.0%** of lines covered: 320 of 320.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ffb040d1f0ddb4e27872958de48d54a7c5d1d014/packages/async/src/Internal/StreamOperations.php) at `ffb040d`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | no change | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use Override;
      8         use PsrComponents\Async\Exceptions\ConnectFailed;
      9         use PsrComponents\Async\Exceptions\ConnectionLost;
     10         use PsrComponents\Async\Exceptions\InvalidOption;
     11         use PsrComponents\Async\Exceptions\ListenFailed;
     12         use PsrComponents\Async\Exceptions\MissingExtension;
     13         use PsrComponents\Async\Exceptions\SocketClosed;
     14         use PsrComponents\Async\Exceptions\TlsFailed;
     15         use PsrComponents\Async\Net\TlsClient;
     16         use PsrComponents\Async\Net\TlsInfo;
     17         use PsrComponents\Async\Net\TlsServer;
     18         use SensitiveParameterValue;
     19
     20         /** @internal */
     21         final readonly class StreamOperations implements Operations
     22         {
     23             private const int CHUNK = 262_144;
     24
     25             private const string UNANSWERED = 'refused or unreachable';
     26
     27             private const int FIRST_PAUSE = 1_000_000;
     28
     29             private const int LONGEST_PAUSE = 50_000_000;
     30
     31             private const int UNPACED_TRIES = 128;
     32
+    33  1465x      public function __construct(private string $family = PHP_OS_FAMILY, private int $patience = ClientHello::PATIENCE, private bool $exclusive = PHP_VERSION_ID < 80_600) {}
     34
     35             /** @param resource $stream */
+    36  1251x      public function adopt(mixed $stream, ?string $path = null): Socket
     37             {
+    38  1251x          $socket = $this->own($stream, (string) stream_socket_get_name($stream, true));
     39
+    40  1251x          if ($path !== null) {
+    41   403x              $socket->path = $path;
+    42   403x              $socket->maker = (int) getmypid();
+    43   403x              $socket->made = self::entry($path);
     44                 }
     45
+    46  1251x          return $socket;
     47             }
     48
     49             #[Override]
+    50  1044x      public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
     51             {
+    52  1044x          PollDriver::shed();
+    53  1044x          $uri = $to->uri();
+    54  1044x          $context = stream_context_create($to->kind === Kind::Tcp ? ['socket' => ['tcp_nodelay' => true]] : []);
+    55  1044x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_client($uri, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context));
     56
+    57  1044x          if (!is_resource($stream)) {
+    58    14x              throw new ConnectFailed($to->port, [$to->address => self::reason($warnings, self::UNANSWERED)]);
     59                 }
     60
+    61  1030x          $dialing = new Socket($this, $stream, '', $to->label);
     62
     63                 try {
+    64  1030x              $peer = $until === 0 ? stream_socket_get_name($stream, true) : false;
     65
     66                     for (;;) {
+    67  1030x                  if ($peer !== false) {
+    68  1014x                      $dialing->stream = null;
     69
+    70  1014x                      return $this->own($stream, $peer);
     71                         }
     72
+    73   426x                  if (!$this->wait($strand, $dialing, true, $until)) {
+    74     4x                      return null;
     75                         }
     76
+    77   420x                  $peer = stream_socket_get_name($stream, true);
     78
+    79   420x                  if ($peer === false && ($until === null || hrtime(true) < $until)) {
+    80  1030x                      throw new ConnectFailed($to->port, [$to->address => $this->unanswered($stream)]);
     81                         }
     82                     }
     83                 } finally {
+    84  1030x              $dialing->close();
     85                 }
     86             }
     87
     88             #[Override]
+    89  1087x      public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
     90             {
+    91  1087x          PollDriver::shed();
+    92  1087x          $file = $at->kind === Kind::Unix ? self::file($at->address) : null;
     93
+    94  1087x          if ($file !== null && self::entry($file) !== null) {
+    95     2x              throw new ListenFailed($at->label, 'a file is already there; remove it if no server uses it, or choose another path');
     96                 }
     97
+    98  1085x          $options = ['backlog' => $backlog];
     99
+   100  1085x          if ($at->kind === Kind::Tcp) {
+   101   715x              $options['tcp_nodelay'] = true;
    102
+   103   715x              if (str_contains($at->address, ':')) {
+   104    12x                  $options['ipv6_v6only'] = true;
    105                     }
    106                 }
    107
+   108  1085x          if ($reusePort) {
+   109     2x              $options['so_reuseport'] = true;
    110                 }
    111
+   112  1085x          $uri = $at->uri();
+   113  1085x          $context = stream_context_create(['socket' => $options]);
+   114  1085x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context));
    115
+   116  1085x          if (!is_resource($stream)) {
+   117     4x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    118                 }
    119
+   120  1085x          return $this->adopt($stream, $file);
    121             }
    122
    123             #[Override]
+   124   510x      public function bind(Endpoint $at, bool $reusePort): Socket
    125             {
+   126   510x          PollDriver::shed();
    127
+   128   510x          if (!$reusePort && $this->exclusive && !Extensions::missing('sockets')) {
+   129   464x              return $this->own(self::alone($at), null);
    130                 }
    131
+   132    46x          $options = ['so_reuseaddr' => false];
    133
+   134    46x          if (str_contains($at->address, ':')) {
+   135     2x              $options['ipv6_v6only'] = true;
    136                 }
    137
+   138    46x          if ($reusePort) {
+   139     8x              $options['so_reuseport'] = true;
    140                 }
    141
+   142    46x          $uri = $at->uri();
+   143    46x          $context = stream_context_create(['socket' => $options]);
+   144    46x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND, $context));
    145
+   146    46x          if (!is_resource($stream)) {
+   147     6x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    148                 }
    149
+   150    40x          return $this->own($stream, null);
    151             }
    152
    153             #[Override]
+   154   360x      public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool
    155             {
    156                 /** @var resource $stream */
+   157   360x          $stream = $socket->stream;
+   158   360x          $address = $to instanceof Endpoint && $socket->remote === null ? $to->label : '';
+   159   360x          $fulls = 0;
    160
    161                 for (;;) {
+   162   360x              Warnings::start();
    163
    164                     try {
+   165   360x                  $sent = stream_socket_sendto($stream, $datagram, 0, $address);
    166                     } finally {
+   167   360x                  $caught = Warnings::stop();
    168                     }
    169
+   170   360x              if (is_int($sent) && $sent >= 0) {
+   171   348x                  return true;
    172                     }
    173
+   174    34x              $warning = trim((string) preg_replace('/\A\w+\(\): /', '', array_pop($caught) ?? ''));
    175
+   176    34x              if (Warnings::tooLong($warning)) {
+   177     6x                  throw new InvalidOption('datagram', sprintf('is %d bytes, more than this socket sends in one datagram (%s); send smaller datagrams', strlen($datagram), $warning));
    178                     }
    179
+   180    28x              if (!Warnings::full($warning)) {
+   181    14x                  if ($to instanceof Endpoint) {
+   182    10x                      throw new ConnectFailed($to->port, [$to->address => $warning]);
    183                         }
    184
+   185     4x                  $peer = (string) $socket->remote;
+   186     4x                  $cut = (int) strrpos($peer, ':');
    187
+   188     4x                  throw new ConnectFailed((int) substr($peer, $cut + 1), [trim(substr($peer, 0, $cut), '[]') => $warning]);
    189                     }
    190
+   191    14x              if (!self::pause($strand, $socket, $fulls, $until)) {
+   192    14x                  return false;
    193                     }
    194
+   195    14x              if (!$this->wait($strand, $socket, true, $until, blocked: $fulls === 0)) {
+   196     2x                  return false;
    197                     }
    198
+   199   360x              ++$fulls;
    200                 }
    201             }
    202
    203             #[Override]
+   204   394x      public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array
    205             {
    206                 /** @var resource $stream */
+   207   394x          $stream = $socket->stream;
    208
+   209   394x          if ($until === null) {
+   210   349x              $ready = $strand->loop->ready($stream, false, null, $or);
    211
+   212   281x              if ($socket->closed) {
+   213     4x                  throw new SocketClosed();
    214                     }
    215
+   216   277x              if (!$ready && $or instanceof Queue) {
+   217     4x                  return null;
    218                     }
+   219   322x          } elseif ($until !== 0 && $until > hrtime(true) && !$this->wait($strand, $socket, false, $until, $or)) {
+   220    28x              return null;
    221                 }
    222
    223                 for (;;) {
+   224   322x              $datagram = @stream_socket_recvfrom($stream, $limit, 0, $from);
    225
+   226   322x              if ($datagram !== false) {
+   227   322x                  return [$datagram, self::address($from)];
    228                     }
    229
+   230    14x              if (!$this->wait($strand, $socket, false, $until, $or, true)) {
+   231   322x                  return null;
    232                     }
    233                 }
    234             }
    235
    236             #[Override]
+   237   985x      public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    238             {
+   239   985x          if ($until === 0) {
+   240     4x              return $this->take($listener);
    241                 }
    242
    243                 /** @var resource $stream */
+   244   984x          $stream = $listener->stream;
+   245   984x          $run = 0;
    246
    247                 for (;;) {
+   248   984x              if ($run === 0 && !$this->wait($strand, $listener, false, $until)) {
+   249    20x                  return null;
    250                     }
    251
+   252   749x              $accepted = $this->take($listener);
    253
+   254   749x              if ($accepted instanceof Socket) {
+   255   729x                  return $accepted;
    256                     }
    257
+   258    32x              $readable = $strand->loop->ready($stream, false, 0);
+   259    32x              self::ensureOpen($listener);
    260
+   261    32x              $run = $readable ? $run + 1 : 0;
    262
+   263    32x              if ($run > 0 && !self::pause($strand, $listener, $run - self::UNPACED_TRIES, $until)) {
+   264   984x                  return null;
    265                     }
    266                 }
    267             }
    268
    269             #[Override]
+   270   713x      public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    271             {
    272                 /** @var resource $stream */
+   273   713x          $stream = $socket->stream;
    274
+   275   713x          $secured = $socket->tls instanceof TlsInfo;
+   276   713x          $waited = $socket->drained && $until !== 0 && ($until === null || $until > hrtime(true));
    277
+   278   713x          if ($waited) {
+   279   116x              $this->wait($strand, $socket, false, $until);
    280                 }
    281
    282                 for (;;) {
+   283   713x              if ($secured) {
+   284    83x                  Warnings::start();
    285
    286                         try {
+   287    83x                      $bytes = fread($stream, $limit);
    288                         } finally {
+   289    83x                      $caught = Warnings::stop();
    290                         }
    291                     } else {
+   292   640x                  $caught = [];
+   293   640x                  $bytes = @fread($stream, $limit);
    294                     }
    295
+   296   713x              if ($bytes === false || ($bytes === '' && $caught !== [])) {
+   297   102x                  $socket->lost = true;
    298
+   299   102x                  throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    300                     }
    301
+   302   711x              if ($bytes !== '') {
+   303   656x                  $socket->drained = $waited && strlen($bytes) < $limit;
    304
+   305   656x                  return $bytes;
    306                     }
    307
+   308   637x              if ((stream_get_meta_data($stream) + ['eof' => true])['eof']) {
+   309   310x                  $socket->ended = true;
    310
+   311   310x                  return '';
    312                     }
    313
+   314   575x              if (!$this->wait($strand, $socket, false, $until, blocked: true)) {
+   315    61x                  return null;
    316                     }
    317
+   318   713x              $waited = true;
    319                 }
    320             }
    321
    322             #[Override]
+   323   713x      public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    324             {
    325                 /** @var resource $stream */
+   326   713x          $stream = $socket->stream;
+   327   713x          $chunk = $offset === 0 && strlen($bytes) <= self::CHUNK ? $bytes : substr($bytes, $offset, self::CHUNK);
+   328   713x          $taken = false;
+   329   713x          $run = 0;
    330
    331                 try {
    332                     for (;;) {
+   333   713x                  Warnings::start();
    334
    335                         try {
+   336   713x                      $written = fwrite($stream, $chunk);
    337                         } finally {
+   338   713x                      $caught = Warnings::stop();
    339                         }
    340
+   341   713x                  if ($written === false || ($written === 0 && $caught !== [])) {
+   342    26x                      $socket->gone = true;
    343
+   344    26x                      throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    345                         }
    346
+   347   711x                  if ($written > 0) {
+   348   711x                      $taken = false;
    349
+   350   711x                      return $written;
    351                         }
    352
+   353   106x                  if ($taken) {
+   354    24x                      $writable = $strand->loop->ready($stream, true, 0);
+   355    24x                      self::ensureOpen($socket);
    356
+   357    24x                      if ($writable) {
+   358    16x                          if (!self::pause($strand, $socket, ++$run - self::UNPACED_TRIES, $until)) {
+   359     4x                              return 0;
    360                                 }
    361
+   362    16x                          continue;
    363                             }
    364
+   365    14x                      $run = 0;
    366                         }
    367
+   368   106x                  $taken = $socket->tls instanceof TlsInfo;
    369
+   370   106x                  if (!$this->wait($strand, $socket, true, $until, blocked: true)) {
+   371   713x                      return 0;
    372                         }
    373                     }
    374                 } finally {
+   375   713x              if ($taken) {
+   376    28x                  $socket->cut = true;
    377                     }
    378                 }
    379             }
    380
    381             #[Override]
+   382   156x      public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string
    383             {
    384                 /** @var resource $stream */
+   385   156x          $stream = $socket->stream;
+   386   156x          $step = 0;
    387
    388                 for (;;) {
+   389   156x              Warnings::start();
    390
    391                     try {
+   392   156x                  $bytes = stream_socket_recvfrom($stream, ClientHello::LONGEST, STREAM_PEEK);
    393                     } finally {
+   394   156x                  Warnings::stop();
    395                     }
    396
+   397   156x              if ($bytes === false) {
+   398    40x                  if (stream_socket_get_name($stream, true) === false) {
+   399     4x                      $socket->lost = true;
    400
+   401     4x                      throw new ConnectionLost((string) $socket->remote);
    402                         }
    403
+   404    36x                  if (!$this->wait($strand, $socket, false, $until)) {
+   405    10x                      return null;
    406                         }
    407
+   408    26x                  continue;
    409                     }
    410
+   411   140x              if ($bytes === '' || strlen($bytes) >= $length) {
+   412   138x                  return $bytes;
    413                     }
    414
+   415    18x              if (!self::pause($strand, $socket, ++$step, $until)) {
+   416   156x                  return null;
    417                     }
    418                 }
    419             }
    420
    421             #[Override]
+   422   251x      public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    423             {
    424                 /** @var resource $stream */
+   425   251x          $stream = $socket->stream;
    426
+   427   251x          if (!str_starts_with(stream_get_meta_data($stream)['stream_type'], 'tcp_socket')) {
+   428     2x              throw new InvalidOption('tls', 'runs over TCP only, and this connection is not a TCP connection; PHP cannot run TLS over a Unix socket');
    429                 }
    430
+   431   249x          if (Extensions::missing('openssl')) {
+   432     2x              throw new MissingExtension('openssl');
    433                 }
    434
+   435   247x          $remote = (string) $socket->remote;
    436
+   437   247x          if ($tls instanceof TlsClient) {
+   438   177x              $host = trim(substr($remote, 0, (int) strrpos($remote, ':')), '[]');
+   439   177x              $address = inet_pton($host) === false ? null : $host;
+   440   177x              $policy = TlsPolicy::client($tls, $address);
+   441   175x              $shared = stream_context_get_options($stream);
+   442   175x              TlsPolicy::refuseInherited($policy, is_array($shared['ssl'] ?? null) ? array_keys($shared['ssl']) : []);
+   443   173x              $methods = TlsPolicy::CLIENT;
+   444   173x              $sealed = null;
+   445   173x              $peer = (string) ($tls->name ?? $address);
+   446   173x              $unread = false;
    447                 } else {
    448                     try {
+   449   146x                  $hello = $this->hello($strand, $socket, $until);
+   450     8x              } catch (ConnectionLost) {
+   451     2x                  throw new TlsFailed($remote, 'the client reset the connection before it sent its hello');
    452                     }
    453
+   454   138x              if ($hello === false) {
+   455    14x                  if ($until !== null && ($until === 0 || hrtime(true) >= $until)) {
+   456     8x                      return null;
    457                         }
    458
+   459     6x                  $hello = null;
    460                     }
    461
+   462   130x              if ($hello instanceof ClientHello && $tls->alpn !== [] && $hello->protocols !== [] && array_intersect($tls->alpn, $hello->protocols) === []) {
+   463     8x                  throw new TlsFailed($remote, sprintf('the client offered only %s and this server speaks only %s, so it closed the connection before the handshake; add a protocol both sides speak', Quote::names($hello->protocols), Quote::names($tls->alpn)));
    464                     }
    465
+   466   124x              $certificate = $tls->choose($hello?->name);
+   467   124x              $policy = TlsPolicy::server($tls, $certificate);
+   468   124x              $methods = TlsPolicy::SERVER;
+   469   124x              $sealed = $certificate->passphrase;
+   470   124x              $peer = '';
+   471   124x              $unread = !$hello instanceof ClientHello && $tls->alpn !== [];
    472                 }
    473
+   474   223x          $again = false;
    475
    476                 for (;;) {
+   477   223x              Warnings::start();
    478
    479                     try {
+   480   223x                  stream_context_set_options($stream, ['ssl' => $sealed instanceof SensitiveParameterValue ? $policy + ['passphrase' => $sealed->getValue() ?? ''] : $policy]);
+   481   223x                  $done = stream_socket_enable_crypto($stream, true, $methods);
    482                     } finally {
+   483   223x                  $warnings = Warnings::stop();
    484                     }
    485
+   486   223x              if ($done === true) {
+   487   175x                  $crypto = self::crypto($stream);
+   488   175x                  $alpn = $crypto['alpn_protocol'] ?? null;
    489
+   490   175x                  if ($unread && $alpn === null) {
+   491     4x                      throw new TlsFailed($remote, sprintf("the client's hello could not be read and no protocol was agreed, so this server closed the connection rather than serve a client that may not speak %s; the client must offer one of them", Quote::names($tls->alpn)));
    492                         }
    493
+   494   175x                  return new TlsInfo((string) ($crypto['protocol'] ?? ''), (string) ($crypto['cipher_name'] ?? ''), $alpn === null ? null : (string) $alpn);
    495                     }
    496
+   497   223x              if ($done === false) {
+   498    42x                  throw new TlsFailed($remote, self::refusal($warnings, $tls, $peer));
    499                     }
    500
+   501   217x              if ($until === 0) {
+   502     4x                  return null;
    503                     }
    504
+   505   213x              $writable = $strand->loop->ready($stream, true, 0);
+   506   207x              self::ensureOpen($socket);
    507
+   508   207x              if ($writable && !$again) {
+   509   207x                  $again = true;
    510
+   511   207x                  continue;
    512                     }
    513
+   514    77x              $again = false;
    515
+   516    77x              if (!$this->wait($strand, $socket, !$writable, $until, blocked: true)) {
+   517   223x                  return null;
    518                     }
    519                 }
    520             }
    521
    522             #[Override]
+   523  1439x      public function close(Socket $socket): void
    524             {
+   525  1439x          $stream = $socket->stream;
+   526  1439x          $file = self::mine($socket);
    527
+   528  1439x          if (is_resource($stream)) {
+   529  1439x              if ($socket->tls instanceof TlsInfo) {
+   530   181x                  Unread::drain($stream);
    531                     }
    532
+   533  1439x              fclose($stream);
    534                 }
    535
+   536  1439x          if ($file !== null) {
+   537   400x              Warnings::collect(static fn(): bool => unlink($file));
    538                 }
    539             }
    540
+   541  1439x      private static function mine(Socket $socket): ?string
    542             {
+   543  1439x          $path = $socket->path;
    544
+   545  1439x          return $path !== null && $socket->made !== null && $socket->maker === getmypid() && self::entry($path) === $socket->made ? $path : null;
    546             }
    547
+   548   404x      private static function file(string $path): string
    549             {
+   550   404x          $here = getcwd();
    551
+   552   404x          return str_starts_with($path, '/') ? $path : ($here === false ? '.' : $here) . '/' . $path;
    553             }
    554
+   555   405x      private static function entry(string $file): ?string
    556             {
+   557   405x          clearstatcache(true, $file);
+   558   405x          Warnings::start();
    559
    560                 try {
+   561   405x              $entry = lstat($file);
    562                 } finally {
+   563   405x              Warnings::stop();
    564                 }
    565
+   566   405x          return $entry === false ? null : sprintf('%d:%d', $entry['dev'], $entry['ino']);
    567             }
    568
    569             /** @return resource */
+   570   464x      private static function alone(Endpoint $at): mixed
    571             {
+   572   464x          Warnings::start();
    573
    574                 try {
+   575   464x              $made = self::made($at);
    576                 } finally {
+   577   464x              Warnings::stop();
    578                 }
    579
+   580   464x          return is_string($made) ? throw new ListenFailed($at->label, $made) : $made;
    581             }
    582
    583             /** @return resource|string */
+   584   464x      private static function made(Endpoint $at): mixed
    585             {
+   586   464x          $six = str_contains($at->address, ':');
+   587   464x          $socket = socket_create($six ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
+   588   464x          $stream = $socket instanceof \Socket
+   589   464x              && (!$six || socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 1))
+   590   464x              && socket_bind($socket, $at->address, $at->port ?? 0)
+   591   464x              && socket_set_nonblock($socket)
+   592   460x                  ? socket_export_stream($socket)
+   593     8x                  : false;
    594
+   595   464x          if (is_resource($stream)) {
+   596   460x              return $stream;
    597                 }
    598
+   599     8x          $error = $socket instanceof \Socket ? socket_last_error($socket) : socket_last_error();
    600
+   601     8x          if ($socket instanceof \Socket) {
+   602     8x              socket_close($socket);
    603                 }
    604
+   605     8x          return socket_strerror($error);
    606             }
    607
+   608   322x      private static function address(mixed $from): string
    609             {
+   610   322x          return is_string($from) ? $from : '';
    611             }
    612
    613             /** @param resource $stream */
+   614  1433x      private function own(mixed $stream, ?string $remote): Socket
    615             {
+   616  1433x          stream_set_blocking($stream, false);
+   617  1433x          stream_set_read_buffer($stream, 0);
    618
+   619  1433x          return new Socket($this, $stream, (string) stream_socket_get_name($stream, false), $remote);
    620             }
    621
+   622   751x      private function take(Socket $listener): ?Socket
    623             {
+   624   751x          PollDriver::shed();
    625                 /** @var resource $stream */
+   626   751x          $stream = $listener->stream;
+   627   751x          Warnings::start();
    628
    629                 try {
+   630   751x              $accepted = stream_socket_accept($stream, 0);
    631                 } finally {
+   632   751x              $caught = Warnings::stop();
    633                 }
    634
+   635   751x          if ($accepted !== false) {
+   636   731x              return $this->adopt($accepted);
    637                 }
    638
+   639    37x          $warning = array_pop($caught) ?? '';
    640
+   641    37x          if (Warnings::exhausted($warning)) {
+   642     4x              throw new ListenFailed($listener->local, $warning, accepting: true);
    643                 }
    644
+   645    33x          return null;
    646             }
    647
+   648   146x      private function hello(Strand $strand, Socket $socket, ?int $until): ClientHello|false|null
    649             {
+   650   146x          if ($this->peek($strand, $socket, 1, $until) === null) {
+   651     6x              return false;
    652                 }
    653
+   654   132x          $patience = Loop::after(hrtime(true), $this->patience);
+   655   132x          $looking = $until === null ? $patience : min($until, $patience);
+   656   132x          $length = 5;
    657
    658                 for (;;) {
+   659   132x              $bytes = $this->peek($strand, $socket, $length, $looking);
    660
+   661   132x              if ($bytes === null) {
+   662     8x                  return false;
    663                     }
    664
+   665   132x              $span = ClientHello::span($bytes);
    666
+   667   132x              if ($span === null || strlen($bytes) < $length) {
+   668     8x                  return null;
    669                     }
    670
+   671   128x              if (strlen($bytes) >= $span) {
+   672   120x                  return ClientHello::read(substr($bytes, 0, $span));
    673                     }
    674
+   675   132x              $length = $span;
    676                 }
    677             }
    678
    679             /**
    680              * @param resource $stream
    681              * @return array<string, int|string>
    682              */
+   683   175x      private static function crypto(mixed $stream): array
    684             {
+   685   175x          return stream_get_meta_data($stream)['crypto'] ?? [];
    686             }
    687
    688             /** @param list<string> $warnings */
+   689    42x      private static function refusal(array $warnings, TlsClient|TlsServer $tls, string $peer): string
    690             {
+   691    42x          $reason = $warnings === [] ? 'the peer ended the connection' : implode('; ', array_map(static fn(string $warning): string => (string) preg_replace(['/\Astream_socket_enable_crypto\(\): /', '/\s+/'], ['', ' '], self::line($warning)), $warnings));
    692
+   693    42x          if ($tls instanceof TlsServer || !$tls->verify) {
+   694    16x              return $reason;
    695                 }
    696
+   697    26x          return $tls->name === null
+   698     2x              ? sprintf('%s; with no name given, the certificate had to name the address connected to, %s: pass the host name to TlsClient if the certificate is for a name', $reason, $peer)
+   699    26x              : sprintf('%s; the certificate had to be valid for %s', $reason, $peer);
    700             }
    701
+   702   168x      private static function line(string $warning): string
    703             {
+   704   168x          return Quote::text((string) preg_replace('/\s*\n(?=error:)/', ' ', $warning));
    705             }
    706
    707             /** @param list<string> $warnings */
+   708    24x      private static function reason(array $warnings, string $otherwise): string
    709             {
+   710    24x          return preg_match('/\(([^()]+)\)\z/', (string) array_pop($warnings), $match) === 1 ? $match[1] : $otherwise;
    711             }
    712
    713             /** @param resource $stream */
+   714    12x      private function unanswered(mixed $stream): string
    715             {
+   716    12x          if ($this->family !== 'Linux') {
+   717     1x              return self::UNANSWERED;
    718                 }
    719
+   720    11x          [, $caught] = Warnings::collect(static fn(): int|false => fwrite($stream, "\0"));
    721
+   722    11x          return preg_match('/errno=\d+ (.+)\z/', (string) array_pop($caught), $match) === 1 ? $match[1] : self::UNANSWERED;
    723             }
    724
+   725  1218x      private function wait(Strand $strand, Socket $socket, bool $write, ?int $until, ?Queue $or = null, bool $blocked = false): bool
    726             {
    727                 /** @var resource $stream */
+   728  1218x          $stream = $socket->stream;
    729
+   730  1218x          if ($until === null) {
+   731   795x              $ready = $strand->loop->ready($stream, $write, null, $or, $blocked);
+   732  1163x          } elseif ($until > hrtime(true)) {
+   733  1147x              $ready = $strand->loop->ready($stream, $write, $until - hrtime(true), $or, $blocked);
    734                 } else {
+   735   141x              return false;
    736                 }
    737
+   738  1169x          self::ensureOpen($socket);
    739
+   740  1167x          return $ready || !$or instanceof Queue;
    741             }
    742
+   743    62x      private static function pause(Strand $strand, Socket $socket, int $step, ?int $until): bool
    744             {
+   745    62x          $left = $until === null ? null : $until - hrtime(true);
    746
+   747    62x          if ($left !== null && $left <= 0) {
+   748    34x              return false;
    749                 }
    750
+   751    58x          if ($step < 1) {
+   752    42x              return true;
    753                 }
    754
+   755    32x          $pause = min(self::FIRST_PAUSE << min($step - 1, 16), self::LONGEST_PAUSE);
+   756    32x          $strand->loop->park(null, min($pause, $left ?? $pause));
+   757    32x          self::ensureOpen($socket);
    758
+   759    32x          return true;
    760             }
    761
+   762  1181x      private static function ensureOpen(Socket $socket): void
    763             {
+   764  1181x          if ($socket->closed) {
+   765    24x              throw new SocketClosed();
    766                 }
    767             }
    768         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
