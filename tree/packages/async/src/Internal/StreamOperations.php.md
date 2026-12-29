[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `StreamOperations.php`

# `packages/async/src/Internal/StreamOperations.php`

**100.0%** of lines covered: 310 of 310.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/StreamOperations.php) at `c86345e`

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
+    33   714x      public function __construct(private string $family = PHP_OS_FAMILY, private int $patience = ClientHello::PATIENCE, private bool $exclusive = PHP_VERSION_ID < 80_600) {}
     34
     35             /** @param resource $stream */
+    36   612x      public function adopt(mixed $stream, ?string $path = null): Socket
     37             {
+    38   612x          $socket = $this->own($stream, (string) stream_socket_get_name($stream, true));
     39
+    40   612x          if ($path !== null) {
+    41    84x              $socket->path = $path;
+    42    84x              $socket->maker = (int) getmypid();
+    43    84x              $socket->made = self::entry($path);
     44                 }
     45
+    46   612x          return $socket;
     47             }
     48
     49             #[Override]
+    50   371x      public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
     51             {
+    52   371x          $uri = $to->uri();
+    53   371x          $context = stream_context_create($to->kind === Kind::Tcp ? ['socket' => ['tcp_nodelay' => true]] : []);
+    54   371x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_client($uri, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context));
     55
+    56   371x          if (!is_resource($stream)) {
+    57     8x              throw new ConnectFailed($to->port, [$to->address => self::reason($warnings, self::UNANSWERED)]);
     58                 }
     59
+    60   363x          $dialing = new Socket($this, $stream, '', $to->label);
     61
     62                 try {
+    63   363x              $connected = $until === 0 && stream_socket_get_name($stream, true) !== false;
     64
+    65   363x              while (!$connected) {
+    66   348x                  if (!$this->wait($strand, $dialing, true, $until)) {
+    67     4x                      return null;
     68                         }
     69
+    70   342x                  $connected = stream_socket_get_name($stream, true) !== false;
     71
+    72   342x                  if (!$connected && ($until === null || hrtime(true) < $until)) {
+    73    12x                      throw new ConnectFailed($to->port, [$to->address => $this->unanswered($stream)]);
     74                         }
     75                     }
     76
+    77   347x              $dialing->stream = null;
     78
+    79   347x              return $this->adopt($stream);
     80                 } finally {
+    81   363x              $dialing->close();
     82                 }
     83             }
     84
     85             #[Override]
+    86   384x      public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
     87             {
+    88   384x          $file = $at->kind === Kind::Unix ? self::file($at->address) : null;
     89
+    90   384x          if ($file !== null && self::entry($file) !== null) {
+    91     2x              throw new ListenFailed($at->label, 'a file is already there; remove it if no server uses it, or choose another path');
     92                 }
     93
+    94   382x          $options = ['backlog' => $backlog];
     95
+    96   382x          if ($at->kind === Kind::Tcp) {
+    97   299x              $options['tcp_nodelay'] = true;
     98
+    99   299x              if (str_contains($at->address, ':')) {
+   100    10x                  $options['ipv6_v6only'] = true;
    101                     }
    102                 }
    103
+   104   382x          if ($reusePort) {
+   105     2x              $options['so_reuseport'] = true;
    106                 }
    107
+   108   382x          $uri = $at->uri();
+   109   382x          $context = stream_context_create(['socket' => $options]);
+   110   382x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context));
    111
+   112   382x          if (!is_resource($stream)) {
+   113     4x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    114                 }
    115
+   116   382x          return $this->adopt($stream, $file);
    117             }
    118
    119             #[Override]
+   120    89x      public function bind(Endpoint $at, bool $reusePort): Socket
    121             {
+   122    89x          if (!$reusePort && $this->exclusive && !Extensions::missing('sockets')) {
+   123    47x              return $this->own(self::alone($at), null);
    124                 }
    125
+   126    42x          $options = ['so_reuseaddr' => false];
    127
+   128    42x          if (str_contains($at->address, ':')) {
+   129     2x              $options['ipv6_v6only'] = true;
    130                 }
    131
+   132    42x          if ($reusePort) {
+   133     8x              $options['so_reuseport'] = true;
    134                 }
    135
+   136    42x          $uri = $at->uri();
+   137    42x          $context = stream_context_create(['socket' => $options]);
+   138    42x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND, $context));
    139
+   140    42x          if (!is_resource($stream)) {
+   141     6x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    142                 }
    143
+   144    36x          return $this->own($stream, null);
    145             }
    146
    147             #[Override]
+   148    77x      public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool
    149             {
    150                 /** @var resource $stream */
+   151    77x          $stream = $socket->stream;
+   152    77x          $address = $to instanceof Endpoint && $socket->remote === null ? $to->label : '';
+   153    77x          $fulls = 0;
    154
    155                 for (;;) {
+   156    77x              Warnings::start();
    157
    158                     try {
+   159    77x                  $sent = stream_socket_sendto($stream, $datagram, 0, $address);
    160                     } finally {
+   161    77x                  $caught = Warnings::stop();
    162                     }
    163
+   164    77x              if (is_int($sent) && $sent >= 0) {
+   165    65x                  return true;
    166                     }
    167
+   168    34x              $warning = trim((string) preg_replace('/\A\w+\(\): /', '', array_pop($caught) ?? ''));
    169
+   170    34x              if (Warnings::tooLong($warning)) {
+   171     6x                  throw new InvalidOption('datagram', sprintf('is %d bytes, more than this socket sends in one datagram (%s); send smaller datagrams', strlen($datagram), $warning));
    172                     }
    173
+   174    28x              if (!Warnings::full($warning)) {
+   175    14x                  if ($to instanceof Endpoint) {
+   176    10x                      throw new ConnectFailed($to->port, [$to->address => $warning]);
    177                         }
    178
+   179     4x                  $peer = (string) $socket->remote;
+   180     4x                  $cut = (int) strrpos($peer, ':');
    181
+   182     4x                  throw new ConnectFailed((int) substr($peer, $cut + 1), [trim(substr($peer, 0, $cut), '[]') => $warning]);
    183                     }
    184
+   185    14x              if (!self::pause($strand, $socket, $fulls, $until)) {
+   186    14x                  return false;
    187                     }
    188
+   189    14x              if (!$this->wait($strand, $socket, true, $until, blocked: $fulls === 0)) {
+   190     2x                  return false;
    191                     }
    192
+   193    77x              ++$fulls;
    194                 }
    195             }
    196
    197             #[Override]
+   198    47x      public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array
    199             {
    200                 /** @var resource $stream */
+   201    47x          $stream = $socket->stream;
    202
+   203    47x          if ($until !== 0 && ($until === null || $until > hrtime(true)) && !$this->wait($strand, $socket, false, $until, $or)) {
+   204     4x              return null;
    205                 }
    206
    207                 for (;;) {
+   208    43x              $datagram = @stream_socket_recvfrom($stream, $limit, 0, $from);
    209
+   210    43x              if ($datagram !== false) {
+   211    43x                  return [$datagram, self::address($from)];
    212                     }
    213
+   214    14x              if (!$this->wait($strand, $socket, false, $until, $or, true)) {
+   215    43x                  return null;
    216                     }
    217                 }
    218             }
    219
    220             #[Override]
+   221   360x      public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    222             {
+   223   360x          if ($until === 0) {
+   224     3x              return $this->take($listener);
    225                 }
    226
    227                 /** @var resource $stream */
+   228   360x          $stream = $listener->stream;
+   229   360x          $run = 0;
    230
    231                 for (;;) {
+   232   360x              if ($run === 0 && !$this->wait($strand, $listener, false, $until)) {
+   233    20x                  return null;
    234                     }
    235
+   236   357x              $accepted = $this->take($listener);
    237
+   238   357x              if ($accepted instanceof Socket) {
+   239   337x                  return $accepted;
    240                     }
    241
+   242    32x              $readable = $strand->loop->ready($stream, false, 0);
+   243    32x              self::ensureOpen($listener);
    244
+   245    32x              $run = $readable ? $run + 1 : 0;
    246
+   247    32x              if ($run > 0 && !self::pause($strand, $listener, $run - self::UNPACED_TRIES, $until)) {
+   248   360x                  return null;
    249                     }
    250                 }
    251             }
    252
    253             #[Override]
+   254   313x      public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    255             {
    256                 /** @var resource $stream */
+   257   313x          $stream = $socket->stream;
    258
+   259   313x          $secured = $socket->tls instanceof TlsInfo;
+   260   313x          $waited = $socket->drained && $until !== 0 && ($until === null || $until > hrtime(true));
    261
+   262   313x          if ($waited) {
+   263    48x              $this->wait($strand, $socket, false, $until);
    264                 }
    265
    266                 for (;;) {
+   267   313x              if ($secured) {
+   268    83x                  Warnings::start();
    269
    270                         try {
+   271    83x                      $bytes = fread($stream, $limit);
    272                         } finally {
+   273    83x                      $caught = Warnings::stop();
    274                         }
    275                     } else {
+   276   240x                  $caught = [];
+   277   240x                  $bytes = @fread($stream, $limit);
    278                     }
    279
+   280   313x              if ($bytes === false || ($bytes === '' && $caught !== [])) {
+   281    14x                  $socket->lost = true;
    282
+   283    14x                  throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    284                     }
    285
+   286   311x              if ($bytes !== '') {
+   287   260x                  $socket->drained = $waited && strlen($bytes) < $limit;
    288
+   289   260x                  return $bytes;
    290                     }
    291
+   292   237x              if ((stream_get_meta_data($stream) + ['eof' => true])['eof']) {
+   293    86x                  $socket->ended = true;
    294
+   295    86x                  return '';
    296                     }
    297
+   298   177x              if (!$this->wait($strand, $socket, false, $until, blocked: true)) {
+   299    40x                  return null;
    300                     }
    301
+   302   313x              $waited = true;
    303                 }
    304             }
    305
    306             #[Override]
+   307   315x      public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    308             {
    309                 /** @var resource $stream */
+   310   315x          $stream = $socket->stream;
+   311   315x          $chunk = $offset === 0 && strlen($bytes) <= self::CHUNK ? $bytes : substr($bytes, $offset, self::CHUNK);
+   312   315x          $taken = false;
+   313   315x          $run = 0;
    314
    315                 try {
    316                     for (;;) {
+   317   315x                  Warnings::start();
    318
    319                         try {
+   320   315x                      $written = fwrite($stream, $chunk);
    321                         } finally {
+   322   315x                      $caught = Warnings::stop();
    323                         }
    324
+   325   315x                  if ($written === false || ($written === 0 && $caught !== [])) {
+   326    26x                      $socket->gone = true;
    327
+   328    26x                      throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    329                         }
    330
+   331   313x                  if ($written > 0) {
+   332   313x                      $taken = false;
    333
+   334   313x                      return $written;
    335                         }
    336
+   337    90x                  if ($taken) {
+   338    24x                      $writable = $strand->loop->ready($stream, true, 0);
+   339    24x                      self::ensureOpen($socket);
    340
+   341    24x                      if ($writable) {
+   342    16x                          if (!self::pause($strand, $socket, ++$run - self::UNPACED_TRIES, $until)) {
+   343     4x                              return 0;
    344                                 }
    345
+   346    16x                          continue;
    347                             }
    348
+   349    14x                      $run = 0;
    350                         }
    351
+   352    90x                  $taken = $socket->tls instanceof TlsInfo;
    353
+   354    90x                  if (!$this->wait($strand, $socket, true, $until, blocked: true)) {
+   355   315x                      return 0;
    356                         }
    357                     }
    358                 } finally {
+   359   315x              if ($taken) {
+   360    28x                  $socket->cut = true;
    361                     }
    362                 }
    363             }
    364
    365             #[Override]
+   366   156x      public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string
    367             {
    368                 /** @var resource $stream */
+   369   156x          $stream = $socket->stream;
+   370   156x          $step = 0;
    371
    372                 for (;;) {
+   373   156x              Warnings::start();
    374
    375                     try {
+   376   156x                  $bytes = stream_socket_recvfrom($stream, ClientHello::LONGEST, STREAM_PEEK);
    377                     } finally {
+   378   156x                  Warnings::stop();
    379                     }
    380
+   381   156x              if ($bytes === false) {
+   382    40x                  if (stream_socket_get_name($stream, true) === false) {
+   383     4x                      $socket->lost = true;
    384
+   385     4x                      throw new ConnectionLost((string) $socket->remote);
    386                         }
    387
+   388    36x                  if (!$this->wait($strand, $socket, false, $until)) {
+   389    10x                      return null;
    390                         }
    391
+   392    26x                  continue;
    393                     }
    394
+   395   140x              if ($bytes === '' || strlen($bytes) >= $length) {
+   396   138x                  return $bytes;
    397                     }
    398
+   399    18x              if (!self::pause($strand, $socket, ++$step, $until)) {
+   400   156x                  return null;
    401                     }
    402                 }
    403             }
    404
    405             #[Override]
+   406   251x      public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    407             {
    408                 /** @var resource $stream */
+   409   251x          $stream = $socket->stream;
    410
+   411   251x          if (!str_starts_with(stream_get_meta_data($stream)['stream_type'], 'tcp_socket')) {
+   412     2x              throw new InvalidOption('tls', 'runs over TCP only, and this connection is not a TCP connection; PHP cannot run TLS over a Unix socket');
    413                 }
    414
+   415   249x          if (Extensions::missing('openssl')) {
+   416     2x              throw new MissingExtension('openssl');
    417                 }
    418
+   419   247x          $remote = (string) $socket->remote;
    420
+   421   247x          if ($tls instanceof TlsClient) {
+   422   177x              $host = trim(substr($remote, 0, (int) strrpos($remote, ':')), '[]');
+   423   177x              $address = inet_pton($host) === false ? null : $host;
+   424   177x              $policy = TlsPolicy::client($tls, $address);
+   425   175x              $shared = stream_context_get_options($stream);
+   426   175x              TlsPolicy::refuseInherited($policy, is_array($shared['ssl'] ?? null) ? array_keys($shared['ssl']) : []);
+   427   173x              $methods = TlsPolicy::CLIENT;
+   428   173x              $sealed = null;
+   429   173x              $peer = (string) ($tls->name ?? $address);
+   430   173x              $unread = false;
    431                 } else {
    432                     try {
+   433   146x                  $hello = $this->hello($strand, $socket, $until);
+   434     8x              } catch (ConnectionLost) {
+   435     2x                  throw new TlsFailed($remote, 'the client reset the connection before it sent its hello');
    436                     }
    437
+   438   138x              if ($hello === false) {
+   439    14x                  if ($until !== null && ($until === 0 || hrtime(true) >= $until)) {
+   440     8x                      return null;
    441                         }
    442
+   443     6x                  $hello = null;
    444                     }
    445
+   446   130x              if ($hello instanceof ClientHello && $tls->alpn !== [] && $hello->protocols !== [] && array_intersect($tls->alpn, $hello->protocols) === []) {
+   447     8x                  throw new TlsFailed($remote, sprintf('the client offered only %s and this server speaks only %s, so it closed the connection before the handshake; add a protocol both sides speak', Quote::names($hello->protocols), Quote::names($tls->alpn)));
    448                     }
    449
+   450   124x              $certificate = $tls->choose($hello?->name);
+   451   124x              $policy = TlsPolicy::server($tls, $certificate);
+   452   124x              $methods = TlsPolicy::SERVER;
+   453   124x              $sealed = $certificate->passphrase;
+   454   124x              $peer = '';
+   455   124x              $unread = !$hello instanceof ClientHello && $tls->alpn !== [];
    456                 }
    457
+   458   223x          $again = false;
    459
    460                 for (;;) {
+   461   223x              Warnings::start();
    462
    463                     try {
+   464   223x                  stream_context_set_options($stream, ['ssl' => $sealed instanceof SensitiveParameterValue ? $policy + ['passphrase' => $sealed->getValue() ?? ''] : $policy]);
+   465   223x                  $done = stream_socket_enable_crypto($stream, true, $methods);
    466                     } finally {
+   467   223x                  $warnings = Warnings::stop();
    468                     }
    469
+   470   223x              if ($done === true) {
+   471   175x                  $crypto = self::crypto($stream);
+   472   175x                  $alpn = $crypto['alpn_protocol'] ?? null;
    473
+   474   175x                  if ($unread && $alpn === null) {
+   475     4x                      throw new TlsFailed($remote, sprintf("the client's hello could not be read and no protocol was agreed, so this server closed the connection rather than serve a client that may not speak %s; the client must offer one of them", Quote::names($tls->alpn)));
    476                         }
    477
+   478   175x                  return new TlsInfo((string) ($crypto['protocol'] ?? ''), (string) ($crypto['cipher_name'] ?? ''), $alpn === null ? null : (string) $alpn);
    479                     }
    480
+   481   223x              if ($done === false) {
+   482    42x                  throw new TlsFailed($remote, self::refusal($warnings, $tls, $peer));
    483                     }
    484
+   485   217x              if ($until === 0) {
+   486     4x                  return null;
    487                     }
    488
+   489   213x              $writable = $strand->loop->ready($stream, true, 0);
+   490   207x              self::ensureOpen($socket);
    491
+   492   207x              if ($writable && !$again) {
+   493   207x                  $again = true;
    494
+   495   207x                  continue;
    496                     }
    497
+   498    77x              $again = false;
    499
+   500    77x              if (!$this->wait($strand, $socket, !$writable, $until, blocked: true)) {
+   501   223x                  return null;
    502                     }
    503                 }
    504             }
    505
    506             #[Override]
+   507   682x      public function close(Socket $socket): void
    508             {
+   509   682x          $stream = $socket->stream;
+   510   682x          $file = self::mine($socket);
    511
+   512   682x          if (is_resource($stream)) {
+   513   682x              if ($socket->tls instanceof TlsInfo) {
+   514   181x                  Unread::drain($stream);
    515                     }
    516
+   517   682x              fclose($stream);
    518                 }
    519
+   520   682x          if ($file !== null) {
+   521    81x              Warnings::collect(static fn(): bool => unlink($file));
    522                 }
    523             }
    524
+   525   682x      private static function mine(Socket $socket): ?string
    526             {
+   527   682x          $path = $socket->path;
    528
+   529   682x          return $path !== null && $socket->made !== null && $socket->maker === getmypid() && self::entry($path) === $socket->made ? $path : null;
    530             }
    531
+   532    85x      private static function file(string $path): string
    533             {
+   534    85x          $here = getcwd();
    535
+   536    85x          return str_starts_with($path, '/') ? $path : ($here === false ? '.' : $here) . '/' . $path;
    537             }
    538
+   539    86x      private static function entry(string $file): ?string
    540             {
+   541    86x          clearstatcache(true, $file);
+   542    86x          Warnings::start();
    543
    544                 try {
+   545    86x              $entry = lstat($file);
    546                 } finally {
+   547    86x              Warnings::stop();
    548                 }
    549
+   550    86x          return $entry === false ? null : sprintf('%d:%d', $entry['dev'], $entry['ino']);
    551             }
    552
    553             /** @return resource */
+   554    47x      private static function alone(Endpoint $at): mixed
    555             {
+   556    47x          Warnings::start();
    557
    558                 try {
+   559    47x              $made = self::made($at);
    560                 } finally {
+   561    47x              Warnings::stop();
    562                 }
    563
+   564    47x          return is_string($made) ? throw new ListenFailed($at->label, $made) : $made;
    565             }
    566
    567             /** @return resource|string */
+   568    47x      private static function made(Endpoint $at): mixed
    569             {
+   570    47x          $six = str_contains($at->address, ':');
+   571    47x          $socket = socket_create($six ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
+   572    47x          $stream = $socket instanceof \Socket
+   573    47x              && (!$six || socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 1))
+   574    47x              && socket_bind($socket, $at->address, $at->port ?? 0)
+   575    47x              && socket_set_nonblock($socket)
+   576    43x                  ? socket_export_stream($socket)
+   577     8x                  : false;
    578
+   579    47x          if (is_resource($stream)) {
+   580    43x              return $stream;
    581                 }
    582
+   583     8x          $error = $socket instanceof \Socket ? socket_last_error($socket) : socket_last_error();
    584
+   585     8x          if ($socket instanceof \Socket) {
+   586     8x              socket_close($socket);
    587                 }
    588
+   589     8x          return socket_strerror($error);
    590             }
    591
+   592    43x      private static function address(mixed $from): string
    593             {
+   594    43x          return is_string($from) ? $from : '';
    595             }
    596
    597             /** @param resource $stream */
+   598   676x      private function own(mixed $stream, ?string $remote): Socket
    599             {
+   600   676x          stream_set_blocking($stream, false);
+   601   676x          stream_set_read_buffer($stream, 0);
    602
+   603   676x          return new Socket($this, $stream, (string) stream_socket_get_name($stream, false), $remote);
    604             }
    605
+   606   358x      private function take(Socket $listener): ?Socket
    607             {
    608                 /** @var resource $stream */
+   609   358x          $stream = $listener->stream;
+   610   358x          Warnings::start();
    611
    612                 try {
+   613   358x              $accepted = stream_socket_accept($stream, 0);
    614                 } finally {
+   615   358x              $caught = Warnings::stop();
    616                 }
    617
+   618   358x          if ($accepted !== false) {
+   619   338x              return $this->adopt($accepted);
    620                 }
    621
+   622    37x          $warning = array_pop($caught) ?? '';
    623
+   624    37x          if (Warnings::exhausted($warning)) {
+   625     4x              throw new ListenFailed($listener->local, $warning, accepting: true);
    626                 }
    627
+   628    33x          return null;
    629             }
    630
+   631   146x      private function hello(Strand $strand, Socket $socket, ?int $until): ClientHello|false|null
    632             {
+   633   146x          if ($this->peek($strand, $socket, 1, $until) === null) {
+   634     6x              return false;
    635                 }
    636
+   637   132x          $patience = Loop::after(hrtime(true), $this->patience);
+   638   132x          $looking = $until === null ? $patience : min($until, $patience);
+   639   132x          $length = 5;
    640
    641                 for (;;) {
+   642   132x              $bytes = $this->peek($strand, $socket, $length, $looking);
    643
+   644   132x              if ($bytes === null) {
+   645     8x                  return false;
    646                     }
    647
+   648   132x              $span = ClientHello::span($bytes);
    649
+   650   132x              if ($span === null || strlen($bytes) < $length) {
+   651     8x                  return null;
    652                     }
    653
+   654   128x              if (strlen($bytes) >= $span) {
+   655   120x                  return ClientHello::read(substr($bytes, 0, $span));
    656                     }
    657
+   658   132x              $length = $span;
    659                 }
    660             }
    661
    662             /**
    663              * @param resource $stream
    664              * @return array<string, int|string>
    665              */
+   666   175x      private static function crypto(mixed $stream): array
    667             {
+   668   175x          return stream_get_meta_data($stream)['crypto'] ?? [];
    669             }
    670
    671             /** @param list<string> $warnings */
+   672    42x      private static function refusal(array $warnings, TlsClient|TlsServer $tls, string $peer): string
    673             {
+   674    42x          $reason = $warnings === [] ? 'the peer ended the connection' : implode('; ', array_map(static fn(string $warning): string => (string) preg_replace(['/\Astream_socket_enable_crypto\(\): /', '/\s+/'], ['', ' '], self::line($warning)), $warnings));
    675
+   676    42x          if ($tls instanceof TlsServer || !$tls->verify) {
+   677    16x              return $reason;
    678                 }
    679
+   680    26x          return $tls->name === null
+   681     2x              ? sprintf('%s; with no name given, the certificate had to name the address connected to, %s: pass the host name to TlsClient if the certificate is for a name', $reason, $peer)
+   682    26x              : sprintf('%s; the certificate had to be valid for %s', $reason, $peer);
    683             }
    684
+   685    80x      private static function line(string $warning): string
    686             {
+   687    80x          return Quote::text((string) preg_replace('/\s*\n(?=error:)/', ' ', $warning));
    688             }
    689
    690             /** @param list<string> $warnings */
+   691    18x      private static function reason(array $warnings, string $otherwise): string
    692             {
+   693    18x          return preg_match('/\(([^()]+)\)\z/', (string) array_pop($warnings), $match) === 1 ? $match[1] : $otherwise;
    694             }
    695
    696             /** @param resource $stream */
+   697    12x      private function unanswered(mixed $stream): string
    698             {
+   699    12x          if ($this->family !== 'Linux') {
+   700     1x              return self::UNANSWERED;
    701                 }
    702
+   703    11x          [, $caught] = Warnings::collect(static fn(): int|false => fwrite($stream, "\0"));
    704
+   705    11x          return preg_match('/errno=\d+ (.+)\z/', (string) array_pop($caught), $match) === 1 ? $match[1] : self::UNANSWERED;
    706             }
    707
+   708   585x      private function wait(Strand $strand, Socket $socket, bool $write, ?int $until, ?Queue $or = null, bool $blocked = false): bool
    709             {
    710                 /** @var resource $stream */
+   711   585x          $stream = $socket->stream;
    712
+   713   585x          if ($until === null) {
+   714   174x              $ready = $strand->loop->ready($stream, $write, null, $or, $blocked);
+   715   531x          } elseif ($until > hrtime(true)) {
+   716   515x              $ready = $strand->loop->ready($stream, $write, $until - hrtime(true), $or, $blocked);
    717                 } else {
+   718   120x              return false;
    719                 }
    720
+   721   549x          self::ensureOpen($socket);
    722
+   723   547x          return $ready || !$or instanceof Queue;
    724             }
    725
+   726    62x      private static function pause(Strand $strand, Socket $socket, int $step, ?int $until): bool
    727             {
+   728    62x          $left = $until === null ? null : $until - hrtime(true);
    729
+   730    62x          if ($left !== null && $left <= 0) {
+   731    34x              return false;
    732                 }
    733
+   734    58x          if ($step < 1) {
+   735    42x              return true;
    736                 }
    737
+   738    32x          $pause = min(self::FIRST_PAUSE << min($step - 1, 16), self::LONGEST_PAUSE);
+   739    32x          $strand->loop->park(null, min($pause, $left ?? $pause));
+   740    32x          self::ensureOpen($socket);
    741
+   742    32x          return true;
    743             }
    744
+   745   561x      private static function ensureOpen(Socket $socket): void
    746             {
+   747   561x          if ($socket->closed) {
+   748    24x              throw new SocketClosed();
    749                 }
    750             }
    751         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
