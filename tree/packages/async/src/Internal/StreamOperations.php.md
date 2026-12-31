[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `StreamOperations.php`

# `packages/async/src/Internal/StreamOperations.php`

**100.0%** of lines covered: 332 of 332.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/async/src/Internal/StreamOperations.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     23             private const string UNANSWERED = 'refused or unreachable';
     24
     25             private const int FIRST_PAUSE = 1_000_000;
     26
     27             private const int LONGEST_PAUSE = 50_000_000;
     28
     29             private const int UNPACED_TRIES = 128;
     30
     31             private const int LONGEST_BACKOFF = 63;
     32
+    33  1731x      public function __construct(private string $family = PHP_OS_FAMILY, private int $patience = ClientHello::PATIENCE, private bool $exclusive = PHP_VERSION_ID < 80_600) {}
     34
     35             /** @param resource $stream */
+    36  1475x      public function adopt(mixed $stream, ?string $path = null): Socket
     37             {
+    38  1475x          $socket = $this->own($stream, (string) stream_socket_get_name($stream, true));
     39
+    40  1475x          if ($path !== null) {
+    41   443x              $socket->path = $path;
+    42   443x              $socket->maker = (int) getmypid();
+    43   443x              $socket->made = self::entry($path);
     44                 }
     45
+    46  1475x          return $socket;
     47             }
     48
     49             #[Override]
+    50  1830x      public function connect(Strand $strand, Endpoint $to, ?int $until): ?Socket
     51             {
+    52  1830x          PollDriver::shed();
+    53  1830x          $uri = $to->uri();
+    54  1830x          $context = stream_context_create($to->kind === Kind::Tcp ? ['socket' => ['tcp_nodelay' => true]] : []);
+    55  1830x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_client($uri, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $context));
     56
+    57  1830x          if (!is_resource($stream)) {
+    58    21x              throw new ConnectFailed($to->port, [$to->address => self::reason($warnings, self::UNANSWERED)]);
     59                 }
     60
+    61  1810x          $dialing = new Socket($this, $stream, '', $to->label);
     62
     63                 try {
+    64  1810x              $peer = $until === 0 ? stream_socket_get_name($stream, true) : false;
     65
     66                     for (;;) {
+    67  1810x                  if ($peer !== false) {
+    68  1769x                      $dialing->stream = null;
     69
+    70  1769x                      return $this->own($stream, $peer);
     71                         }
     72
+    73  1168x                  if (!$this->wait($strand, $dialing, true, $until)) {
+    74     4x                      return null;
     75                         }
     76
+    77  1158x                  $peer = stream_socket_get_name($stream, true);
     78
+    79  1158x                  if ($peer === false && ($until === null || hrtime(true) < $until)) {
+    80  1810x                      throw new ConnectFailed($to->port, [$to->address => $this->unanswered($stream)]);
     81                         }
     82                     }
     83                 } finally {
+    84  1810x              $dialing->close();
     85                 }
     86             }
     87
     88             #[Override]
+    89  1215x      public function listen(Endpoint $at, int $backlog, bool $reusePort): Socket
     90             {
+    91  1215x          PollDriver::shed();
+    92  1215x          $file = $at->kind === Kind::Unix ? self::file($at->address) : null;
     93
+    94  1215x          if ($file !== null && self::entry($file) !== null) {
+    95     2x              throw new ListenFailed($at->label, 'a file is already there; remove it if no server uses it, or choose another path');
     96                 }
     97
+    98  1213x          $options = ['backlog' => $backlog];
     99
+   100  1213x          if ($at->kind === Kind::Tcp) {
+   101   803x              $options['tcp_nodelay'] = true;
    102
+   103   803x              if (str_contains($at->address, ':')) {
+   104    13x                  $options['ipv6_v6only'] = true;
    105                     }
    106                 }
    107
+   108  1213x          if ($reusePort) {
+   109     2x              $options['so_reuseport'] = true;
    110                 }
    111
+   112  1213x          $uri = $at->uri();
+   113  1213x          $context = stream_context_create(['socket' => $options]);
+   114  1213x          [$stream, $warnings] = Warnings::collect(static fn(): mixed => stream_socket_server($uri, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context));
    115
+   116  1213x          if (!is_resource($stream)) {
+   117     4x              throw new ListenFailed($at->label, self::reason($warnings, 'the address is in use or cannot be bound'));
    118                 }
    119
+   120  1213x          return $this->adopt($stream, $file);
    121             }
    122
    123             #[Override]
+   124   530x      public function bind(Endpoint $at, bool $reusePort): Socket
    125             {
+   126   530x          PollDriver::shed();
    127
+   128   530x          if (!$reusePort && $this->exclusive && !Extensions::missing('sockets')) {
+   129   484x              return $this->own(self::alone($at), null);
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
+   154   381x      public function send(Strand $strand, Socket $socket, string $datagram, ?Endpoint $to, ?int $until): bool
    155             {
    156                 /** @var resource $stream */
+   157   381x          $stream = $socket->stream;
+   158   381x          $address = $to instanceof Endpoint && $socket->remote === null ? $to->label : '';
+   159   381x          $fulls = 0;
    160
    161                 for (;;) {
+   162   381x              Warnings::start();
    163
    164                     try {
+   165   381x                  $sent = stream_socket_sendto($stream, $datagram, 0, $address);
    166                     } finally {
+   167   381x                  $caught = Warnings::stop();
    168                     }
    169
+   170   381x              if (is_int($sent) && $sent >= 0) {
+   171   369x                  return true;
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
+   199   381x              ++$fulls;
    200                 }
    201             }
    202
    203             #[Override]
+   204   415x      public function receive(Strand $strand, Socket $socket, int $limit, ?int $until, ?Queue $or): ?array
    205             {
    206                 /** @var resource $stream */
+   207   415x          $stream = $socket->stream;
    208
+   209   415x          if ($until === null) {
+   210   369x              $ready = $strand->loop->ready($stream, false, null, $or);
    211
+   212   301x              if ($socket->closed) {
+   213     4x                  throw new SocketClosed();
    214                     }
    215
+   216   297x              if (!$ready && $or instanceof Queue) {
+   217     4x                  return null;
    218                     }
+   219   343x          } elseif ($until !== 0 && $until > hrtime(true) && !$this->wait($strand, $socket, false, $until, $or)) {
+   220    28x              return null;
    221                 }
    222
    223                 for (;;) {
+   224   343x              $datagram = @stream_socket_recvfrom($stream, $limit, 0, $from);
    225
+   226   343x              if ($datagram !== false) {
+   227   343x                  return [$datagram, self::address($from)];
    228                     }
    229
+   230    14x              if (!$this->wait($strand, $socket, false, $until, $or, true)) {
+   231   343x                  return null;
    232                     }
    233                 }
    234             }
    235
    236             #[Override]
+   237  1109x      public function accept(Strand $strand, Socket $listener, ?int $until): ?Socket
    238             {
+   239  1109x          if ($until === 0) {
+   240     4x              return $this->take($listener);
    241                 }
    242
    243                 /** @var resource $stream */
+   244  1108x          $stream = $listener->stream;
+   245  1108x          $run = 0;
    246
    247                 for (;;) {
+   248  1108x              if ($run === 0 && !$this->wait($strand, $listener, false, $until)) {
+   249    20x                  return null;
    250                     }
    251
+   252   853x              $accepted = $this->take($listener);
    253
+   254   853x              if ($accepted instanceof Socket) {
+   255   833x                  return $accepted;
    256                     }
    257
+   258    32x              $readable = $strand->loop->ready($stream, false, 0);
+   259    32x              self::ensureOpen($listener);
    260
+   261    32x              $run = $readable ? $run + 1 : 0;
    262
+   263    32x              if ($run > 0 && !self::pause($strand, $listener, $run - self::UNPACED_TRIES, $until)) {
+   264  1108x                  return null;
    265                     }
    266                 }
    267             }
    268
    269             #[Override]
+   270  1365x      public function read(Strand $strand, Socket $socket, int $limit, ?int $until): ?string
    271             {
    272                 /** @var resource $stream */
+   273  1365x          $stream = $socket->stream;
    274
+   275  1365x          $secured = $socket->tls instanceof TlsInfo;
+   276  1365x          $waited = $socket->waitsFirst > 0 && $until !== 0 && ($until === null || $until > hrtime(true));
    277
+   278  1365x          if ($waited) {
+   279   299x              --$socket->waitsFirst;
+   280   299x              $this->wait($strand, $socket, false, $until);
    281                 }
    282
    283                 for (;;) {
+   284  1365x              if ($secured) {
+   285   146x                  Warnings::start();
    286
    287                         try {
+   288   146x                      $bytes = fread($stream, $limit);
    289                         } finally {
+   290   146x                      $caught = Warnings::stop();
    291                         }
    292                     } else {
+   293  1248x                  $caught = [];
+   294  1248x                  $bytes = @fread($stream, $limit);
    295                     }
    296
+   297  1365x              if ($bytes === false || ($bytes === '' && $caught !== [])) {
+   298    22x                  $socket->lost = true;
    299
+   300    22x                  throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    301                     }
    302
+   303  1363x              if ($bytes !== '') {
+   304  1277x                  if (!$waited) {
+   305   801x                      $socket->waitsFirst = 0;
+   306   801x                      $socket->backoff = 0;
+   307  1035x                  } elseif (strlen($bytes) === $limit) {
+   308   126x                      $socket->waitsFirst = 0;
    309                         }
    310
+   311  1277x                  return $bytes;
    312                     }
    313
+   314  1261x              if ((stream_get_meta_data($stream) + ['eof' => true])['eof']) {
+   315   353x                  $socket->ended = true;
    316
+   317   353x                  return '';
    318                     }
    319
+   320  1194x              if (!$this->wait($strand, $socket, false, $until, blocked: true)) {
+   321   377x                  return null;
    322                     }
    323
+   324  1075x              if (!$waited) {
+   325  1075x                  $socket->backoff = min(self::LONGEST_BACKOFF, $socket->backoff * 2 + 1);
+   326  1075x                  $socket->waitsFirst = $socket->backoff;
    327                     }
    328
+   329  1365x              $waited = true;
    330                 }
    331             }
    332
    333             #[Override]
+   334  1382x      public function write(Strand $strand, Socket $socket, string $bytes, int $offset, ?int $until): int
    335             {
    336                 /** @var resource $stream */
+   337  1382x          $stream = $socket->stream;
+   338  1382x          $chunk = $offset === 0 && strlen($bytes) <= Socket::CHUNK ? $bytes : substr($bytes, $offset, Socket::CHUNK);
+   339  1382x          $taken = false;
+   340  1382x          $run = 0;
    341
    342                 try {
    343                     for (;;) {
+   344  1382x                  Warnings::start();
    345
    346                         try {
+   347  1382x                      $written = fwrite($stream, $chunk);
    348                         } finally {
+   349  1382x                      $caught = Warnings::stop();
    350                         }
    351
+   352  1382x                  if ($written === false || ($written === 0 && $caught !== [])) {
+   353    33x                      $socket->gone = true;
    354
+   355    33x                      throw new ConnectionLost((string) $socket->remote, detail: self::line(array_pop($caught) ?? ''));
    356                         }
    357
+   358  1376x                  if ($written > 0) {
+   359  1376x                      $taken = false;
    360
+   361  1376x                      return $written;
    362                         }
    363
+   364   219x                  if ($taken) {
+   365    38x                      $writable = $strand->loop->ready($stream, true, 0);
+   366    38x                      self::ensureOpen($socket);
    367
+   368    38x                      if ($writable) {
+   369    16x                          if (!self::pause($strand, $socket, ++$run - self::UNPACED_TRIES, $until)) {
+   370     4x                              return 0;
    371                                 }
    372
+   373    16x                          continue;
    374                             }
    375
+   376    28x                      $run = 0;
    377                         }
    378
+   379   219x                  $taken = $socket->tls instanceof TlsInfo;
    380
+   381   219x                  if (!$this->wait($strand, $socket, true, $until, blocked: true)) {
+   382    99x                      return 0;
    383                         }
    384
+   385   185x                  if ($taken && $offset === 0 && strlen($chunk) > Socket::RECORD) {
+   386     3x                      $chunk = substr($chunk, 0, Socket::RECORD);
+   387  1382x                      $socket->narrowed = true;
    388                         }
    389                     }
    390                 } finally {
+   391  1382x              if ($taken) {
+   392    60x                  $socket->cut = true;
    393                     }
    394                 }
    395             }
    396
    397             #[Override]
+   398   186x      public function peek(Strand $strand, Socket $socket, int $length, ?int $until): ?string
    399             {
    400                 /** @var resource $stream */
+   401   186x          $stream = $socket->stream;
+   402   186x          $step = 0;
    403
    404                 for (;;) {
+   405   186x              Warnings::start();
    406
    407                     try {
+   408   186x                  $bytes = stream_socket_recvfrom($stream, ClientHello::LONGEST, STREAM_PEEK);
    409                     } finally {
+   410   186x                  Warnings::stop();
    411                     }
    412
+   413   186x              if ($bytes === false) {
+   414    40x                  if (stream_socket_get_name($stream, true) === false) {
+   415     4x                      $socket->lost = true;
    416
+   417     4x                      throw new ConnectionLost((string) $socket->remote);
    418                         }
    419
+   420    36x                  if (!$this->wait($strand, $socket, false, $until)) {
+   421    10x                      return null;
    422                         }
    423
+   424    26x                  continue;
    425                     }
    426
+   427   170x              if ($bytes === '' || strlen($bytes) >= $length) {
+   428   168x                  return $bytes;
    429                     }
    430
+   431    18x              if (!self::pause($strand, $socket, ++$step, $until)) {
+   432   186x                  return null;
    433                     }
    434                 }
    435             }
    436
    437             #[Override]
+   438   446x      public function handshake(Strand $strand, Socket $socket, TlsClient|TlsServer $tls, ?int $until): ?TlsInfo
    439             {
    440                 /** @var resource $stream */
+   441   446x          $stream = $socket->stream;
    442
+   443   446x          if (!str_starts_with(stream_get_meta_data($stream)['stream_type'], 'tcp_socket')) {
+   444     2x              throw new InvalidOption('tls', 'runs over TCP only, and this connection is not a TCP connection; PHP cannot run TLS over a Unix socket');
    445                 }
    446
+   447   444x          if (Extensions::missing('openssl')) {
+   448     2x              throw new MissingExtension('openssl');
    449                 }
    450
+   451   442x          $remote = (string) $socket->remote;
    452
+   453   442x          if ($tls instanceof TlsClient) {
+   454   372x              $host = trim(substr($remote, 0, (int) strrpos($remote, ':')), '[]');
+   455   372x              $address = inet_pton($host) === false ? null : $host;
+   456   372x              $policy = TlsPolicy::client($tls, $address);
+   457   370x              $shared = stream_context_get_options($stream);
+   458   370x              TlsPolicy::refuseInherited($policy, is_array($shared['ssl'] ?? null) ? array_keys($shared['ssl']) : []);
+   459   368x              $methods = TlsPolicy::CLIENT;
+   460   368x              $sealed = null;
+   461   368x              $peer = (string) ($tls->name ?? $address);
+   462   368x              $unread = false;
    463                 } else {
    464                     try {
+   465   176x                  $hello = $this->hello($strand, $socket, $until);
+   466     8x              } catch (ConnectionLost) {
+   467     2x                  throw new TlsFailed($remote, 'the client reset the connection before it sent its hello');
    468                     }
    469
+   470   168x              if ($hello === false) {
+   471    14x                  if ($until !== null && ($until === 0 || hrtime(true) >= $until)) {
+   472     8x                      return null;
    473                         }
    474
+   475     6x                  $hello = null;
    476                     }
    477
+   478   160x              if ($hello instanceof ClientHello && $tls->alpn !== [] && $hello->protocols !== [] && array_intersect($tls->alpn, $hello->protocols) === []) {
+   479     8x                  throw new TlsFailed($remote, sprintf('the client offered only %s and this server speaks only %s, so it closed the connection before the handshake; add a protocol both sides speak', Quote::names($hello->protocols), Quote::names($tls->alpn)));
    480                     }
    481
+   482   154x              $certificate = $tls->choose($hello?->name);
+   483   154x              $policy = TlsPolicy::server($tls, $certificate);
+   484   154x              $methods = TlsPolicy::SERVER;
+   485   154x              $sealed = $certificate->passphrase;
+   486   154x              $peer = '';
+   487   154x              $unread = !$hello instanceof ClientHello && $tls->alpn !== [];
    488                 }
    489
+   490   418x          $again = false;
    491
    492                 for (;;) {
+   493   418x              Warnings::start();
    494
    495                     try {
+   496   418x                  stream_context_set_options($stream, ['ssl' => $sealed instanceof SensitiveParameterValue ? $policy + ['passphrase' => $sealed->getValue() ?? ''] : $policy]);
+   497   418x                  $done = stream_socket_enable_crypto($stream, true, $methods);
    498                     } finally {
+   499   418x                  $warnings = Warnings::stop();
    500                     }
    501
+   502   418x              if ($done === true) {
+   503   312x                  $crypto = self::crypto($stream);
+   504   312x                  $alpn = $crypto['alpn_protocol'] ?? null;
    505
+   506   312x                  if ($unread && $alpn === null) {
+   507     4x                      throw new TlsFailed($remote, sprintf("the client's hello could not be read and no protocol was agreed, so this server closed the connection rather than serve a client that may not speak %s; the client must offer one of them", Quote::names($tls->alpn)));
    508                         }
    509
+   510   312x                  return new TlsInfo((string) ($crypto['protocol'] ?? ''), (string) ($crypto['cipher_name'] ?? ''), $alpn === null ? null : (string) $alpn);
    511                     }
    512
+   513   418x              if ($done === false) {
+   514    98x                  $legacy = $tls instanceof TlsClient && !$tls->legacy && array_any($warnings, Warnings::handshakeFailure(...));
    515
+   516    98x                  throw new TlsFailed($remote, self::refusal($warnings, $tls, $peer, $legacy), $legacy);
    517                     }
    518
+   519   412x              if ($until === 0) {
+   520     4x                  return null;
    521                     }
    522
+   523   408x              $writable = $strand->loop->ready($stream, true, 0);
+   524   402x              self::ensureOpen($socket);
    525
+   526   402x              if ($writable && !$again) {
+   527   402x                  $again = true;
    528
+   529   402x                  continue;
    530                     }
    531
+   532   168x              $again = false;
    533
+   534   168x              if (!$this->wait($strand, $socket, !$writable, $until, blocked: true)) {
+   535   418x                  return null;
    536                     }
    537                 }
    538             }
    539
    540             #[Override]
+   541  2313x      public function close(Socket $socket): void
    542             {
+   543  2313x          $stream = $socket->stream;
+   544  2313x          $file = self::mine($socket);
    545
+   546  2313x          if (is_resource($stream)) {
+   547  2120x              if ($socket->tls instanceof TlsInfo) {
+   548   294x                  Unread::drain($stream);
    549                     }
    550
+   551  2120x              fclose($stream);
    552                 }
    553
+   554  2313x          if ($file !== null) {
+   555   440x              Warnings::collect(static fn(): bool => unlink($file));
    556                 }
    557             }
    558
+   559  2313x      private static function mine(Socket $socket): ?string
    560             {
+   561  2313x          $path = $socket->path;
    562
+   563  2313x          return $path !== null && $socket->made !== null && $socket->maker === getmypid() && self::entry($path) === $socket->made ? $path : null;
    564             }
    565
+   566   444x      private static function file(string $path): string
    567             {
+   568   444x          $here = getcwd();
    569
+   570   444x          return str_starts_with($path, '/') ? $path : ($here === false ? '.' : $here) . '/' . $path;
    571             }
    572
+   573   445x      private static function entry(string $file): ?string
    574             {
+   575   445x          clearstatcache(true, $file);
+   576   445x          Warnings::start();
    577
    578                 try {
+   579   445x              $entry = lstat($file);
    580                 } finally {
+   581   445x              Warnings::stop();
    582                 }
    583
+   584   445x          return $entry === false ? null : sprintf('%d:%d', $entry['dev'], $entry['ino']);
    585             }
    586
    587             /** @return resource */
+   588   484x      private static function alone(Endpoint $at): mixed
    589             {
+   590   484x          Warnings::start();
    591
    592                 try {
+   593   484x              $made = self::made($at);
    594                 } finally {
+   595   484x              Warnings::stop();
    596                 }
    597
+   598   484x          return is_string($made) ? throw new ListenFailed($at->label, $made) : $made;
    599             }
    600
    601             /** @return resource|string */
+   602   484x      private static function made(Endpoint $at): mixed
    603             {
+   604   484x          $six = str_contains($at->address, ':');
+   605   484x          $socket = socket_create($six ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
+   606   484x          $stream = $socket instanceof \Socket
+   607   484x              && (!$six || socket_set_option($socket, IPPROTO_IPV6, IPV6_V6ONLY, 1))
+   608   484x              && socket_bind($socket, $at->address, $at->port ?? 0)
+   609   484x              && socket_set_nonblock($socket)
+   610   480x                  ? socket_export_stream($socket)
+   611     8x                  : false;
    612
+   613   484x          if (is_resource($stream)) {
+   614   480x              return $stream;
    615                 }
    616
+   617     8x          $error = $socket instanceof \Socket ? socket_last_error($socket) : socket_last_error();
    618
+   619     8x          if ($socket instanceof \Socket) {
+   620     8x              socket_close($socket);
    621                 }
    622
+   623     8x          return socket_strerror($error);
    624             }
    625
+   626   343x      private static function address(mixed $from): string
    627             {
+   628   343x          return is_string($from) ? $from : '';
    629             }
    630
    631             /** @param resource $stream */
+   632  2284x      private function own(mixed $stream, ?string $remote): Socket
    633             {
+   634  2284x          stream_set_blocking($stream, false);
+   635  2284x          stream_set_read_buffer($stream, 0);
    636
+   637  2284x          return new Socket($this, $stream, (string) stream_socket_get_name($stream, false), $remote);
    638             }
    639
+   640   855x      private function take(Socket $listener): ?Socket
    641             {
+   642   855x          PollDriver::shed();
    643                 /** @var resource $stream */
+   644   855x          $stream = $listener->stream;
+   645   855x          Warnings::start();
    646
    647                 try {
+   648   855x              $accepted = stream_socket_accept($stream, 0);
    649                 } finally {
+   650   855x              $caught = Warnings::stop();
    651                 }
    652
+   653   855x          if ($accepted !== false) {
+   654   835x              return $this->adopt($accepted);
    655                 }
    656
+   657    37x          $warning = array_pop($caught) ?? '';
    658
+   659    37x          if (Warnings::exhausted($warning)) {
+   660     4x              throw new ListenFailed($listener->local, $warning, accepting: true);
    661                 }
    662
+   663    33x          return null;
    664             }
    665
+   666   176x      private function hello(Strand $strand, Socket $socket, ?int $until): ClientHello|false|null
    667             {
+   668   176x          if ($this->peek($strand, $socket, 1, $until) === null) {
+   669     6x              return false;
    670                 }
    671
+   672   162x          $patience = Loop::after(hrtime(true), $this->patience);
+   673   162x          $looking = $until === null ? $patience : min($until, $patience);
+   674   162x          $length = 5;
    675
    676                 for (;;) {
+   677   162x              $bytes = $this->peek($strand, $socket, $length, $looking);
    678
+   679   162x              if ($bytes === null) {
+   680     8x                  return false;
    681                     }
    682
+   683   162x              $span = ClientHello::span($bytes);
    684
+   685   162x              if ($span === null || strlen($bytes) < $length) {
+   686     8x                  return null;
    687                     }
    688
+   689   158x              if (strlen($bytes) >= $span) {
+   690   150x                  return ClientHello::read(substr($bytes, 0, $span));
    691                     }
    692
+   693   162x              $length = $span;
    694                 }
    695             }
    696
    697             /**
    698              * @param resource $stream
    699              * @return array<string, int|string>
    700              */
+   701   312x      private static function crypto(mixed $stream): array
    702             {
+   703   312x          return stream_get_meta_data($stream)['crypto'] ?? [];
    704             }
    705
    706             /** @param list<string> $warnings */
+   707    98x      private static function refusal(array $warnings, TlsClient|TlsServer $tls, string $peer, bool $legacy): string
    708             {
+   709    98x          $reason = $warnings === [] ? 'the peer ended the connection' : implode('; ', array_map(static fn(string $warning): string => (string) preg_replace(['/\Astream_socket_enable_crypto\(\): /', '/\s+/'], ['', ' '], self::line($warning)), $warnings));
    710
+   711    98x          if ($legacy || $tls instanceof TlsServer || !$tls->verify) {
+   712    29x              return $reason;
    713                 }
    714
+   715    71x          return $tls->name === null
+   716     3x              ? sprintf('%s; with no name given, the certificate had to name the address connected to, %s: pass the host name to TlsClient if the certificate is for a name', $reason, $peer)
+   717    71x              : sprintf('%s; the certificate had to be valid for %s', $reason, $peer);
    718             }
    719
+   720   151x      private static function line(string $warning): string
    721             {
+   722   151x          return Quote::text((string) preg_replace('/\s*\n(?=error:)/', ' ', $warning));
    723             }
    724
    725             /** @param list<string> $warnings */
+   726    31x      private static function reason(array $warnings, string $otherwise): string
    727             {
+   728    31x          return preg_match('/\(([^()]+)\)\z/', (string) array_pop($warnings), $match) === 1 ? $match[1] : $otherwise;
    729             }
    730
    731             /** @param resource $stream */
+   732    65x      private function unanswered(mixed $stream): string
    733             {
+   734    65x          if ($this->family !== 'Linux') {
+   735     1x              return self::UNANSWERED;
    736                 }
    737
+   738    64x          [, $caught] = Warnings::collect(static fn(): int|false => fwrite($stream, "\0"));
    739
+   740    64x          return preg_match('/errno=\d+ (.+)\z/', (string) array_pop($caught), $match) === 1 ? $match[1] : self::UNANSWERED;
    741             }
    742
+   743  2064x      private function wait(Strand $strand, Socket $socket, bool $write, ?int $until, ?Queue $or = null, bool $blocked = false): bool
    744             {
    745                 /** @var resource $stream */
+   746  2064x          $stream = $socket->stream;
    747
+   748  2064x          if ($until === null) {
+   749   944x              $ready = $strand->loop->ready($stream, $write, null, $or, $blocked);
+   750  2006x          } elseif ($until > hrtime(true)) {
+   751  1959x              $ready = $strand->loop->ready($stream, $write, $until - hrtime(true), $or, $blocked);
    752                 } else {
+   753   540x              return false;
    754                 }
    755
+   756  1984x          self::ensureOpen($socket);
    757
+   758  1982x          return $ready || !$or instanceof Queue;
    759             }
    760
+   761    62x      private static function pause(Strand $strand, Socket $socket, int $step, ?int $until): bool
    762             {
+   763    62x          $left = $until === null ? null : $until - hrtime(true);
    764
+   765    62x          if ($left !== null && $left <= 0) {
+   766    34x              return false;
    767                 }
    768
+   769    58x          if ($step < 1) {
+   770    42x              return true;
    771                 }
    772
+   773    32x          $pause = min(self::FIRST_PAUSE << min($step - 1, 16), self::LONGEST_PAUSE);
+   774    32x          $strand->loop->park(null, min($pause, $left ?? $pause));
+   775    32x          self::ensureOpen($socket);
    776
+   777    32x          return true;
    778             }
    779
+   780  2000x      private static function ensureOpen(Socket $socket): void
    781             {
+   782  2000x          if ($socket->closed) {
+   783    18x              throw new SocketClosed();
    784                 }
    785             }
    786         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
