[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `StreamOperations.php`

# `packages/async/src/Internal/StreamOperations.php`

**100.0%** of lines covered: 390 of 390.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/StreamOperations.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2027-01-02 | no change | 100.0% | [#109 feat\(http-client\): run the PHP QUIC transport on async's UDP socket](https://github.com/psr-components/psr-components/pull/109) |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
      7         use Closure;
      8         use Override;
      9         use PsrComponents\Async\Exceptions\ConnectFailed;
     10         use PsrComponents\Async\Exceptions\ConnectionLost;
     11         use PsrComponents\Async\Exceptions\InvalidOption;
     12         use PsrComponents\Async\Exceptions\ListenFailed;
     13         use PsrComponents\Async\Exceptions\MissingExtension;
     14         use PsrComponents\Async\Exceptions\PeerUnreachable;
     15         use PsrComponents\Async\Exceptions\SocketClosed;
     16         use PsrComponents\Async\Exceptions\TlsFailed;
     17         use PsrComponents\Async\Net\TlsClient;
     18         use PsrComponents\Async\Net\TlsInfo;
     19         use PsrComponents\Async\Net\TlsServer;
     20         use SensitiveParameterValue;
     21
     22         /** @internal */
     23         final readonly class StreamOperations implements Operations
     24         {
     25             private const string UNANSWERED = 'refused or unreachable';
     26
     27             private const string UNKNOWN = 'the system reported an error on the socket, and which one is not known on the first receive of a socket or without ext-sockets';
     28
     29             private const int FIRST_PAUSE = 1_000_000;
     30
     31             private const int LONGEST_PAUSE = 50_000_000;
     32
     33             private const int UNPACED_TRIES = 128;
     34
     35             private const int LONGEST_BACKOFF = 63;
     36
     37             /** @var Closure(): bool */
     38             private Closure $quiet;
     39
+    40  1957x      public function __construct(private string $family = PHP_OS_FAMILY, private int $patience = ClientHello::PATIENCE, private bool $exclusive = PHP_VERSION_ID < 80_600)
     41             {
+    42  1957x          $this->quiet = static fn(): bool => true;
     43             }
     44
     45             /** @param resource $stream */
+    46  1495x      public function adopt(mixed $stream, ?string $path = null): Socket
     47             {
+    48  1495x          $socket = $this->own($stream, (string) stream_socket_get_name($stream, true));
     49
+    50  1495x          if ($path !== null) {
+    51   443x              $socket->path = $path;
+    52   443x              $socket->maker = (int) getmypid();
+    53   443x              $socket->made = self::entry($path);
     54                 }
     55
+    56  1495x          return $socket;
     57             }
     58
     59             #[Override]
+    60  2459x      public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
     61             {
+    62  2459x          PollDriver::shed();
+    63  2459x          $uri = $to->uri();
+    64  2459x          $context = stream_context_create($to->kind === Kind::Tcp ? ['socket' => ['tcp_nodelay' => true]] : []);
+    65  2459x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_client($uri, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context));
     66
+    67  2459x          if (!is_resource($stream)) {
+    68    27x              throw new ConnectFailed($to->port, [$to->address => self::reason($warnings, self::UNANSWERED)]);
     69                 }
     70
+    71  2433x          $dialing = new Socket($this, $stream, '', $to->label);
     72
     73                 try {
+    74  2433x              $peer = $until === 0 ? stream_socket_get_name($stream, true) : false;
     75
     76                     for (;;) {
+    77  2433x                  if ($peer !== false) {
+    78  2395x                      $dialing->stream = null;
     79
+    80  2395x                      return $this->own($stream, $peer);
     81                         }
     82
+    83  1169x                  if (!$this->wait($strand, $dialing, true, $until)) {
+    84     4x                      return null;
     85                         }
     86
+    87  1159x                  $peer = stream_socket_get_name($stream, true);
     88
+    89  1159x                  if ($peer === false && ($until === null || hrtime(true) < $until)) {
+    90  2433x                      throw new ConnectFailed($to->port, [$to->address => $this->unanswered($stream)]);
     91                         }
     92                     }
     93                 } finally {
+    94  2433x              $dialing->close();
     95                 }
     96             }
     97
     98             #[Override]
+    99  1233x      public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
    100             {
+   101  1233x          PollDriver::shed();
+   102  1233x          $file = $at->kind === Kind::Unix ? self::file($at->address) : null;
    103
+   104  1233x          if ($file !== null && self::entry($file) !== null) {
+   105     2x              throw new ListenFailed($at->label, 'a file is already there; remove it if no server uses it, or choose another path');
    106                 }
    107
+   108  1231x          $options = ['backlog' => $backlog];
    109
+   110  1231x          if ($at->kind === Kind::Tcp) {
+   111   821x              $options['tcp_nodelay'] = true;
    112
+   113   821x              if (str_contains($at->address, ':')) {
+   114    13x                  $options['ipv6_v6only'] = true;
    115                     }
    116                 }
    117
+   118  1231x          if ($reusePort) {
+   119     2x              $options['so_reuseport'] = true;
    120                 }
    121
+   122  1231x          $uri = $at->uri();
+   123  1231x          $context = stream_context_create(['socket' => $options]);
+   124  1231x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context));
    125
+   126  1231x          if (!is_resource($stream)) {
+   127     4x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    128                 }
    129
+   130  1231x          return $this->adopt($stream, $file);
    131             }
    132
    133             #[Override]
+   134   711x      public function bind(Endpoint $at, bool $reusePort): Socket
    135             {
+   136   711x          PollDriver::shed();
    137
+   138   711x          if (!$reusePort && $this->exclusive && !Extensions::missing('sockets')) {
+   139   602x              return $this->own(self::alone($at), null);
    140                 }
    141
+   142   109x          $options = ['so_reuseaddr' => false];
    143
+   144   109x          if (str_contains($at->address, ':')) {
+   145     4x              $options['ipv6_v6only'] = true;
    146                 }
    147
+   148   109x          if ($reusePort) {
+   149     8x              $options['so_reuseport'] = true;
    150                 }
    151
+   152   109x          $uri = $at->uri();
+   153   109x          $context = stream_context_create(['socket' => $options]);
+   154   109x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND, $context));
    155
+   156   109x          if (!is_resource($stream)) {
+   157     6x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    158                 }
    159
+   160   103x          return $this->own($stream, null);
    161             }
    162
    163             #[Override]
+   164  1019x      public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool
    165             {
    166                 /** @var resource $stream */
+   167  1019x          $stream = $socket->stream;
+   168  1019x          $imported = $socket->imported;
+   169  1019x          $address = $to instanceof Endpoint && $socket->remote === null ? $to->label : '';
+   170  1019x          $fulls = 0;
    171
    172                 for (;;) {
+   173  1019x              if ($imported instanceof \Socket) {
+   174   475x                  set_error_handler($this->quiet);
    175
    176                         try {
+   177   475x                      $sent = socket_send($imported, $datagram, strlen($datagram), 0);
    178                         } finally {
+   179   475x                      restore_error_handler();
    180                         }
    181
+   182   475x                  if ($sent !== false) {
+   183   475x                      return true;
    184                         }
    185
+   186    22x                  $warning = socket_strerror(socket_last_error($imported));
    187                     } else {
+   188  1000x                  Warnings::start();
    189
    190                         try {
+   191  1000x                      $sent = stream_socket_sendto($stream, $datagram, 0, $address);
    192                         } finally {
+   193  1000x                      $caught = Warnings::stop();
    194                         }
    195
+   196  1000x                  if (is_int($sent) && $sent >= 0) {
+   197   992x                      return true;
    198                         }
    199
+   200    51x                  $warning = trim((string) preg_replace('/\A\w+\(\): /', '', array_pop($caught) ?? ''));
    201                     }
    202
+   203    73x              if (Warnings::tooLong($warning)) {
+   204    12x                  throw new InvalidOption('datagram', sprintf('is %d bytes, more than this socket sends in one datagram (%s); send smaller datagrams', strlen($datagram), $warning));
    205                     }
    206
+   207    64x              if (!Warnings::full($warning)) {
+   208    48x                  ++$socket->reports;
    209
+   210    48x                  if ($to instanceof Endpoint) {
+   211    44x                      throw new PeerUnreachable($to->address, $to->port ?? 0, $warning);
    212                         }
    213
+   214     4x                  throw self::unreachable($socket, $warning);
    215                     }
    216
+   217    16x              if (!self::pause($strand, $socket, $fulls, $until)) {
+   218    16x                  return false;
    219                     }
    220
+   221    16x              if (!$this->wait($strand, $socket, true, $until, blocked: $fulls === 0)) {
+   222     2x                  return false;
    223                     }
    224
+   225  1019x              ++$fulls;
    226                 }
    227             }
    228
    229             #[Override]
+   230  1006x      public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?string
    231             {
+   232  1006x          if ($socket->remote === null) {
+   233    68x              return $this->receiveFrom($strand, $socket, $limit, $until, $or)[0] ?? null;
    234                 }
    235
+   236   944x          $reports = $socket->reports;
+   237   944x          $imported = $socket->imported;
    238
+   239   944x          if ($imported === null) {
+   240   944x              if ($socket->received) {
    241                         /** @var resource $stream */
+   242   564x                  $stream = $socket->stream;
+   243   564x                  $imported = Extensions::missing('sockets') ? false : socket_import_stream($stream);
+   244   564x                  $socket->imported = $imported;
    245                     } else {
+   246   944x                  $socket->received = true;
    247                     }
    248                 }
    249
+   250   944x          $told = $until === 0 ? false : self::heed($strand, $socket, $until, $or);
    251
+   252   923x          if ($told === null) {
+   253    82x              return null;
    254                 }
    255
+   256   899x          if (!$imported instanceof \Socket) {
    257                     /** @var resource $stream */
+   258   896x              $stream = $socket->stream;
    259
    260                     for (;;) {
+   261   896x                  $readable = $told ? true : $strand->loop->readable($stream);
    262
+   263   896x                  if ($readable === false) {
+   264   522x                      return null;
    265                         }
    266
+   267   391x                  $datagram = @stream_socket_recvfrom($stream, $limit);
    268
+   269   391x                  if ($datagram !== false) {
+   270   332x                      return $datagram;
    271                         }
    272
+   273    80x                  if ($readable === null) {
+   274     6x                      return null;
    275                         }
    276
+   277    74x                  if ($socket->reports === $reports) {
+   278    66x                      throw self::unreachable($socket, self::UNKNOWN);
    279                         }
    280
+   281     8x                  $reports = $socket->reports;
+   282     8x                  $told = self::heed($strand, $socket, $until, $or, true);
    283
+   284     8x                  if ($told === null) {
+   285   896x                      return null;
    286                         }
    287                     }
    288                 }
    289
    290                 for (;;) {
+   291   523x              set_error_handler($this->quiet);
    292
    293                     try {
+   294   523x                  $length = socket_recv($imported, $datagram, $limit, 0);
    295                     } finally {
+   296   523x                  restore_error_handler();
    297                     }
    298
+   299   523x              if ($length !== false) {
+   300   466x                  return self::text($datagram);
    301                     }
    302
+   303   503x              $error = socket_last_error($imported);
    304
+   305   503x              if ($error !== SOCKET_EWOULDBLOCK) {
+   306    33x                  throw self::unreachable($socket, socket_strerror($error));
    307                     }
    308
+   309   499x              if ($until === 0 || !$this->wait($strand, $socket, false, $until, $or, true)) {
+   310   523x                  return null;
    311                     }
    312                 }
    313             }
    314
    315             #[Override]
+   316   492x      public function receiveFrom(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array
    317             {
+   318   492x          $remote = $socket->remote;
    319
+   320   492x          if ($remote !== null) {
+   321    22x              $datagram = $this->receive($strand, $socket, $limit, $until, $or);
    322
+   323    16x              return $datagram === null ? null : [$datagram, $remote];
    324                 }
    325
    326                 /** @var resource $stream */
+   327   474x          $stream = $socket->stream;
    328
+   329   474x          if (self::heed($strand, $socket, $until, $or) === null) {
+   330     8x              return null;
    331                 }
    332
    333                 for (;;) {
+   334   402x              $datagram = @stream_socket_recvfrom($stream, $limit, 0, $from);
    335
+   336   402x              if ($datagram !== false) {
+   337   394x                  return [$datagram, self::text($from)];
    338                     }
    339
+   340    26x              if (!$this->wait($strand, $socket, false, $until, $or, true)) {
+   341   402x                  return null;
    342                     }
    343                 }
    344             }
    345
    346             #[Override]
+   347  1127x      public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    348             {
+   349  1127x          if ($until === 0) {
+   350     4x              return $this->take($listener);
    351                 }
    352
    353                 /** @var resource $stream */
+   354  1126x          $stream = $listener->stream;
+   355  1126x          $run = 0;
    356
    357                 for (;;) {
+   358  1126x              if ($run === 0 && !$this->wait($strand, $listener, false, $until)) {
+   359    20x                  return null;
    360                     }
    361
+   362   853x              $accepted = $this->take($listener);
    363
+   364   853x              if ($accepted instanceof Socket) {
+   365   833x                  return $accepted;
    366                     }
    367
+   368    32x              $readable = $strand->loop->ready($stream, false, 0);
+   369    32x              self::ensureOpen($listener);
    370
+   371    32x              $run = $readable ? $run + 1 : 0;
    372
+   373    32x              if ($run > 0 && !self::pause($strand, $listener, $run - self::UNPACED_TRIES, $until)) {
+   374  1126x                  return null;
    375                     }
    376                 }
    377             }
    378
    379             #[Override]
+   380  1365x      public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    381             {
    382                 /** @var resource $stream */
+   383  1365x          $stream = $socket->stream;
    384
+   385  1365x          $secured = $socket->tls instanceof TlsInfo;
+   386  1365x          $waited = $socket->waitsFirst > 0 && $until !== 0 && ($until === null || $until > hrtime(true));
    387
+   388  1365x          if ($waited) {
+   389   296x              --$socket->waitsFirst;
+   390   296x              $this->wait($strand, $socket, false, $until);
    391                 }
    392
    393                 for (;;) {
+   394  1365x              if ($secured) {
+   395   146x                  Warnings::start();
    396
    397                         try {
+   398   146x                      $bytes = fread($stream, $limit);
    399                         } finally {
+   400   146x                      $caught = Warnings::stop();
    401                         }
    402                     } else {
+   403  1248x                  $caught = [];
+   404  1248x                  $bytes = @fread($stream, $limit);
    405                     }
    406
+   407  1365x              if ($bytes === false || ($bytes === '' && $caught !== [])) {
+   408    22x                  $socket->lost = true;
    409
+   410    22x                  throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    411                     }
    412
+   413  1363x              if ($bytes !== '') {
+   414  1277x                  if (!$waited) {
+   415   815x                      $socket->waitsFirst = 0;
+   416   815x                      $socket->backoff = 0;
+   417  1043x                  } elseif (strlen($bytes) === $limit) {
+   418   128x                      $socket->waitsFirst = 0;
    419                         }
    420
+   421  1277x                  return $bytes;
    422                     }
    423
+   424  1262x              if ((stream_get_meta_data($stream) + ['eof' => true])['eof']) {
+   425   352x                  $socket->ended = true;
    426
+   427   352x                  return '';
    428                     }
    429
+   430  1195x              if (!$this->wait($strand, $socket, false, $until, blocked: true)) {
+   431   376x                  return null;
    432                     }
    433
+   434  1083x              if (!$waited) {
+   435  1083x                  $socket->backoff = min(self::LONGEST_BACKOFF, $socket->backoff * 2 + 1);
+   436  1083x                  $socket->waitsFirst = $socket->backoff;
    437                     }
    438
+   439  1365x              $waited = true;
    440                 }
    441             }
    442
    443             #[Override]
+   444  1382x      public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    445             {
    446                 /** @var resource $stream */
+   447  1382x          $stream = $socket->stream;
+   448  1382x          $chunk = $offset === 0 && strlen($bytes) <= Socket::CHUNK ? $bytes : substr($bytes, $offset, Socket::CHUNK);
+   449  1382x          $taken = false;
+   450  1382x          $run = 0;
    451
    452                 try {
    453                     for (;;) {
+   454  1382x                  Warnings::start();
    455
    456                         try {
+   457  1382x                      $written = fwrite($stream, $chunk);
    458                         } finally {
+   459  1382x                      $caught = Warnings::stop();
    460                         }
    461
+   462  1382x                  if ($written === false || ($written === 0 && $caught !== [])) {
+   463    33x                      $socket->gone = true;
    464
+   465    33x                      throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    466                         }
    467
+   468  1376x                  if ($written > 0) {
+   469  1376x                      $taken = false;
    470
+   471  1376x                      return $written;
    472                         }
    473
+   474   219x                  if ($taken) {
+   475    38x                      $writable = $strand->loop->ready($stream, true, 0);
+   476    38x                      self::ensureOpen($socket);
    477
+   478    38x                      if ($writable) {
+   479    16x                          if (!self::pause($strand, $socket, ++$run - self::UNPACED_TRIES, $until)) {
+   480     4x                              return 0;
    481                                 }
    482
+   483    16x                          continue;
    484                             }
    485
+   486    28x                      $run = 0;
    487                         }
    488
+   489   219x                  $taken = $socket->tls instanceof TlsInfo;
    490
+   491   219x                  if (!$this->wait($strand, $socket, true, $until, blocked: true)) {
+   492    99x                      return 0;
    493                         }
    494
+   495   185x                  if ($taken && $offset === 0 && strlen($chunk) > Socket::RECORD) {
+   496     3x                      $chunk = substr($chunk, 0, Socket::RECORD);
+   497  1382x                      $socket->narrowed = true;
    498                         }
    499                     }
    500                 } finally {
+   501  1382x              if ($taken) {
+   502    60x                  $socket->cut = true;
    503                     }
    504                 }
    505             }
    506
    507             #[Override]
+   508   186x      public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string
    509             {
    510                 /** @var resource $stream */
+   511   186x          $stream = $socket->stream;
+   512   186x          $step = 0;
    513
    514                 for (;;) {
+   515   186x              Warnings::start();
    516
    517                     try {
+   518   186x                  $bytes = stream_socket_recvfrom($stream, ClientHello::LONGEST, STREAM_PEEK);
    519                     } finally {
+   520   186x                  Warnings::stop();
    521                     }
    522
+   523   186x              if ($bytes === false) {
+   524    40x                  if (stream_socket_get_name($stream, true) === false) {
+   525     4x                      $socket->lost = true;
    526
+   527     4x                      throw new ConnectionLost((string) $socket->remote);
    528                         }
    529
+   530    36x                  if (!$this->wait($strand, $socket, false, $until)) {
+   531    10x                      return null;
    532                         }
    533
+   534    26x                  continue;
    535                     }
    536
+   537   170x              if ($bytes === '' || strlen($bytes) >= $length) {
+   538   168x                  return $bytes;
    539                     }
    540
+   541    18x              if (!self::pause($strand, $socket, ++$step, $until)) {
+   542   186x                  return null;
    543                     }
    544                 }
    545             }
    546
    547             #[Override]
+   548   447x      public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    549             {
    550                 /** @var resource $stream */
+   551   447x          $stream = $socket->stream;
    552
+   553   447x          if (!str_starts_with(stream_get_meta_data($stream)['stream_type'], 'tcp_socket')) {
+   554     2x              throw new InvalidOption('tls', 'runs over TCP only, and this connection is not a TCP connection; PHP cannot run TLS over a Unix socket');
    555                 }
    556
+   557   445x          if (Extensions::missing('openssl')) {
+   558     2x              throw new MissingExtension('openssl');
    559                 }
    560
+   561   443x          $remote = (string) $socket->remote;
    562
+   563   443x          if ($tls instanceof TlsClient) {
+   564   373x              $host = trim(substr($remote, 0, (int) strrpos($remote, ':')), '[]');
+   565   373x              $address = inet_pton($host) === false ? null : $host;
+   566   373x              $policy = TlsPolicy::client($tls, $address);
+   567   371x              $shared = stream_context_get_options($stream);
+   568   371x              TlsPolicy::refuseInherited($policy, is_array($shared['ssl'] ?? null) ? array_keys($shared['ssl']) : []);
+   569   369x              $methods = TlsPolicy::CLIENT;
+   570   369x              $sealed = null;
+   571   369x              $peer = (string) ($tls->name ?? $address);
+   572   369x              $unread = false;
    573                 } else {
    574                     try {
+   575   176x                  $hello = $this->hello($strand, $socket, $until);
+   576     8x              } catch (ConnectionLost) {
+   577     2x                  throw new TlsFailed($remote, 'the client reset the connection before it sent its hello');
    578                     }
    579
+   580   168x              if ($hello === false) {
+   581    14x                  if ($until !== null && ($until === 0 || hrtime(true) >= $until)) {
+   582     8x                      return null;
    583                         }
    584
+   585     6x                  $hello = null;
    586                     }
    587
+   588   160x              if ($hello instanceof ClientHello && $tls->alpn !== [] && $hello->protocols !== [] && array_intersect($tls->alpn, $hello->protocols) === []) {
+   589     8x                  throw new TlsFailed($remote, sprintf('the client offered only %s and this server speaks only %s, so it closed the connection before the handshake; add a protocol both sides speak', Quote::names($hello->protocols), Quote::names($tls->alpn)));
    590                     }
    591
+   592   154x              $certificate = $tls->choose($hello?->name);
+   593   154x              $policy = TlsPolicy::server($tls, $certificate);
+   594   154x              $methods = TlsPolicy::SERVER;
+   595   154x              $sealed = $certificate->passphrase;
+   596   154x              $peer = '';
+   597   154x              $unread = !$hello instanceof ClientHello && $tls->alpn !== [];
    598                 }
    599
+   600   419x          $again = false;
    601
    602                 for (;;) {
+   603   419x              Warnings::start();
    604
    605                     try {
+   606   419x                  stream_context_set_options($stream, ['ssl' => $sealed instanceof SensitiveParameterValue ? $policy + ['passphrase' => $sealed->getValue() ?? ''] : $policy]);
+   607   419x                  $done = stream_socket_enable_crypto($stream, true, $methods);
    608                     } finally {
+   609   419x                  $warnings = Warnings::stop();
    610                     }
    611
+   612   419x              if ($done === true) {
+   613   313x                  $crypto = self::crypto($stream);
+   614   313x                  $alpn = $crypto['alpn_protocol'] ?? null;
    615
+   616   313x                  if ($unread && $alpn === null) {
+   617     4x                      throw new TlsFailed($remote, sprintf("the client's hello could not be read and no protocol was agreed, so this server closed the connection rather than serve a client that may not speak %s; the client must offer one of them", Quote::names($tls->alpn)));
    618                         }
    619
+   620   313x                  return new TlsInfo((string) ($crypto['protocol'] ?? ''), (string) ($crypto['cipher_name'] ?? ''), $alpn === null ? null : (string) $alpn);
    621                     }
    622
+   623   419x              if ($done === false) {
+   624    98x                  $legacy = $tls instanceof TlsClient && !$tls->legacy && array_any($warnings, Warnings::handshakeFailure(...));
    625
+   626    98x                  throw new TlsFailed($remote, self::refusal($warnings, $tls, $peer, $legacy), $legacy);
    627                     }
    628
+   629   413x              if ($until === 0) {
+   630     4x                  return null;
    631                     }
    632
+   633   409x              $writable = $strand->loop->ready($stream, true, 0);
+   634   403x              self::ensureOpen($socket);
    635
+   636   403x              if ($writable && !$again) {
+   637   403x                  $again = true;
    638
+   639   403x                  continue;
    640                     }
    641
+   642   169x              $again = false;
    643
+   644   169x              if (!$this->wait($strand, $socket, !$writable, $until, blocked: true)) {
+   645   419x                  return null;
    646                     }
    647                 }
    648             }
    649
    650             #[Override]
+   651  2955x      public function close(Socket $socket): void
    652             {
+   653  2955x          $socket->imported = null;
+   654  2955x          $stream = $socket->stream;
+   655  2955x          $file = self::mine($socket);
    656
+   657  2955x          if (is_resource($stream)) {
+   658  2659x              if ($socket->tls instanceof TlsInfo) {
+   659   295x                  Unread::drain($stream);
    660                     }
    661
+   662  2659x              fclose($stream);
    663                 }
    664
+   665  2955x          if ($file !== null) {
+   666   440x              Warnings::collect(static fn(): bool => unlink($file));
    667                 }
    668             }
    669
+   670  2955x      private static function mine(Socket $socket): ?string
    671             {
+   672  2955x          $path = $socket->path;
    673
+   674  2955x          return $path !== null && $socket->made !== null && $socket->maker === getmypid() && self::entry($path) === $socket->made ? $path : null;
    675             }
    676
+   677   444x      private static function file(string $path): string
    678             {
+   679   444x          $here = getcwd();
    680
+   681   444x          return str_starts_with($path, '/') ? $path : ($here === false ? '.' : $here) . '/' . $path;
    682             }
    683
+   684   445x      private static function entry(string $file): ?string
    685             {
+   686   445x          clearstatcache(true, $file);
+   687   445x          Warnings::start();
    688
    689                 try {
+   690   445x              $entry = lstat($file);
    691                 } finally {
+   692   445x              Warnings::stop();
    693                 }
    694
+   695   445x          return $entry === false ? null : sprintf('%d:%d', $entry['dev'], $entry['ino']);
    696             }
    697
    698             /** @return resource */
+   699   602x      private static function alone(Endpoint $at): mixed
    700             {
+   701   602x          Warnings::start();
    702
    703                 try {
+   704   602x              $made = self::made($at);
    705                 } finally {
+   706   602x              Warnings::stop();
    707                 }
    708
+   709   602x          return is_string($made) ? throw new ListenFailed($at->label, $made) : $made;
    710             }
    711
    712             /** @return resource|string */
+   713   602x      private static function made(Endpoint $at): mixed
    714             {
+   715   602x          $six = str_contains($at->address, ':');
+   716   602x          $socket = socket_create($six ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
+   717   602x          $stream = $socket instanceof \Socket
+   718   602x              && (!$six || socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 1))
+   719   602x              && socket_bind($socket, $at->address, $at->port ?? 0)
+   720   602x              && socket_set_nonblock($socket)
+   721   598x                  ? socket_export_stream($socket)
+   722     8x                  : false;
    723
+   724   602x          if (is_resource($stream)) {
+   725   598x              return $stream;
    726                 }
    727
+   728     8x          $error = $socket instanceof \Socket ? socket_last_error($socket) : socket_last_error();
    729
+   730     8x          if ($socket instanceof \Socket) {
+   731     8x              socket_close($socket);
    732                 }
    733
+   734     8x          return socket_strerror($error);
    735             }
    736
+   737   834x      private static function text(mixed $value): string
    738             {
+   739   834x          return is_string($value) ? $value : '';
    740             }
    741
    742             /** @param resource $stream */
+   743  2930x      private function own(mixed $stream, ?string $remote): Socket
    744             {
+   745  2930x          stream_set_blocking($stream, false);
+   746  2930x          stream_set_read_buffer($stream, 0);
    747
+   748  2930x          return new Socket($this, $stream, (string) stream_socket_get_name($stream, false), $remote);
    749             }
    750
+   751   855x      private function take(Socket $listener): ?Socket
    752             {
+   753   855x          PollDriver::shed();
    754                 /** @var resource $stream */
+   755   855x          $stream = $listener->stream;
+   756   855x          Warnings::start();
    757
    758                 try {
+   759   855x              $accepted = stream_socket_accept($stream, 0);
    760                 } finally {
+   761   855x              $caught = Warnings::stop();
    762                 }
    763
+   764   855x          if ($accepted !== false) {
+   765   835x              return $this->adopt($accepted);
    766                 }
    767
+   768    37x          $warning = array_pop($caught) ?? '';
    769
+   770    37x          if (Warnings::exhausted($warning)) {
+   771     4x              throw new ListenFailed($listener->local, $warning, accepting: true);
    772                 }
    773
+   774    33x          return null;
    775             }
    776
+   777   176x      private function hello(Strand $strand, Socket $socket, ?int $until): ClientHello|false|null
    778             {
+   779   176x          if ($this->peek($strand, $socket, 1, $until) === null) {
+   780     6x              return false;
    781                 }
    782
+   783   162x          $patience = Loop::after(hrtime(true), $this->patience);
+   784   162x          $looking = $until === null ? $patience : min($until, $patience);
+   785   162x          $length = 5;
    786
    787                 for (;;) {
+   788   162x              $bytes = $this->peek($strand, $socket, $length, $looking);
    789
+   790   162x              if ($bytes === null) {
+   791     8x                  return false;
    792                     }
    793
+   794   162x              $span = ClientHello::span($bytes);
    795
+   796   162x              if ($span === null || strlen($bytes) < $length) {
+   797     8x                  return null;
    798                     }
    799
+   800   158x              if (strlen($bytes) >= $span) {
+   801   150x                  return ClientHello::read(substr($bytes, 0, $span));
    802                     }
    803
+   804   162x              $length = $span;
    805                 }
    806             }
    807
    808             /**
    809              * @param resource $stream
    810              * @return array<string, int|string>
    811              */
+   812   313x      private static function crypto(mixed $stream): array
    813             {
+   814   313x          return stream_get_meta_data($stream)['crypto'] ?? [];
    815             }
    816
    817             /** @param list<string> $warnings */
+   818    98x      private static function refusal(array $warnings, TlsClient|TlsServer $tls, string $peer, bool $legacy): string
    819             {
+   820    98x          $reason = $warnings === [] ? 'the peer ended the connection' : implode('; ', array_map(static fn(string $warning): string => (string) preg_replace(['/\Astream_socket_enable_crypto\(\): /', '/\s+/'], ['', ' '], self::line($warning)), $warnings));
    821
+   822    98x          if ($legacy || $tls instanceof TlsServer || !$tls->verify) {
+   823    29x              return $reason;
    824                 }
    825
+   826    71x          return $tls->name === null
+   827     3x              ? sprintf('%s; with no name given, the certificate had to name the address connected to, %s: pass the host name to TlsClient if the certificate is for a name', $reason, $peer)
+   828    71x              : sprintf('%s; the certificate had to be valid for %s', $reason, $peer);
    829             }
    830
+   831   151x      private static function line(string $warning): string
    832             {
+   833   151x          return Quote::text((string) preg_replace('/\s*\n(?=error:)/', ' ', $warning));
    834             }
    835
    836             /** @param list<string> $warnings */
+   837    37x      private static function reason(array $warnings, string $otherwise): string
    838             {
+   839    37x          return preg_match('/\(([^()]+)\)\z/', (string) array_pop($warnings), $match) === 1 ? $match[1] : $otherwise;
    840             }
    841
    842             /** @param resource $stream */
+   843    65x      private function unanswered(mixed $stream): string
    844             {
+   845    65x          if ($this->family !== 'Linux') {
+   846     1x              return self::UNANSWERED;
    847                 }
    848
+   849    64x          [, $caught] = Warnings::collect(static fn(): int|false => fwrite($stream, "\0"));
    850
+   851    64x          return preg_match('/errno=\d+ (.+)\z/', (string) array_pop($caught), $match) === 1 ? $match[1] : self::UNANSWERED;
    852             }
    853
+   854  1027x      private static function heed(Strand $strand, Socket $socket, ?int $until, ?Queue $or, bool $blocked = false): ?bool
    855             {
    856                 /** @var resource $stream */
+   857  1027x          $stream = $socket->stream;
    858
+   859  1027x          if ($until === null) {
+   860   403x              $told = $strand->loop->ready($stream, false, null, $or, $blocked);
+   861   945x          } elseif ($until !== 0 && ($left = $until - hrtime(true)) > 0) {
+   862   943x              $told = $strand->loop->ready($stream, false, $left, $or, $blocked);
    863                 } else {
+   864    22x              return false;
    865                 }
    866
+   867   928x          if ($socket->closed) {
+   868     4x              throw new SocketClosed();
    869                 }
    870
+   871   924x          return $told || !$or instanceof Queue ? $told : null;
    872             }
    873
+   874   102x      private static function unreachable(Socket $socket, string $reason): PeerUnreachable
    875             {
+   876   102x          $peer = (string) $socket->remote;
+   877   102x          $cut = (int) strrpos($peer, ':');
    878
+   879   102x          return new PeerUnreachable(trim(substr($peer, 0, $cut), '[]'), (int) substr($peer, $cut + 1), $reason);
    880             }
    881
+   882  2105x      private function wait(Strand $strand, Socket $socket, bool $write, ?int $until, ?Queue $or = null, bool $blocked = false): bool
    883             {
    884                 /** @var resource $stream */
+   885  2105x          $stream = $socket->stream;
    886
+   887  2105x          if ($until === null) {
+   888   962x              $ready = $strand->loop->ready($stream, $write, null, $or, $blocked);
+   889  1781x          } elseif (($left = $until - hrtime(true)) > 0) {
+   890  1674x              $ready = $strand->loop->ready($stream, $write, $left, $or, $blocked);
    891                 } else {
+   892   592x              return false;
    893                 }
    894
+   895  1712x          if ($socket->closed) {
+   896    14x              throw new SocketClosed();
    897                 }
    898
+   899  1710x          return $ready || !$or instanceof Queue;
    900             }
    901
+   902    64x      private static function pause(Strand $strand, Socket $socket, int $step, ?int $until): bool
    903             {
+   904    64x          $left = $until === null ? null : $until - hrtime(true);
    905
+   906    64x          if ($left !== null && $left <= 0) {
+   907    36x              return false;
    908                 }
    909
+   910    60x          if ($step < 1) {
+   911    44x              return true;
    912                 }
    913
+   914    32x          $pause = min(self::FIRST_PAUSE << min($step - 1, 16), self::LONGEST_PAUSE);
+   915    32x          $strand->loop->park(null, min($pause, $left ?? $pause));
+   916    32x          self::ensureOpen($socket);
    917
+   918    32x          return true;
    919             }
    920
+   921   451x      private static function ensureOpen(Socket $socket): void
    922             {
+   923   451x          if ($socket->closed) {
+   924     8x              throw new SocketClosed();
    925                 }
    926             }
    927         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
