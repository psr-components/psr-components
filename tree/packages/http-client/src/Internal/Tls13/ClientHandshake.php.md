[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ClientHandshake.php`

# `packages/http-client/src/Internal/Tls13/ClientHandshake.php`

**100.0%** of lines covered: 141 of 141.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/http-client/src/Internal/Tls13/ClientHandshake.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-25 | no change | 100.0% | [#80 fix\(http-client\): fail the handshake, not the caller, on a cookie it cannot echo](https://github.com/psr-components/psr-components/pull/80) |
| 2026-12-23 | no change | 100.0% | [#62 fix\(http-client\): tighten QUIC stream resets, probes and ACKs, and the TLS suite list](https://github.com/psr-components/psr-components/pull/62) |
| 2026-12-22 | no change | 100.0% | [#59 feat: run the PHP QUIC client in the QUIC Interop Runner](https://github.com/psr-components/psr-components/pull/59) |
| 2026-12-21 | added | 100.0% | [#54 feat\(http-client\): TLS 1.3 client handshake engine for HTTP/3](https://github.com/psr-components/psr-components/pull/54) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Tls13;
      6
      7         use Closure;
      8         use LogicException;
      9         use Throwable;
     10
     11         /**
     12          * @internal
     13          */
     14         final class ClientHandshake
     15         {
     16             /** @var list<CipherSuite> */
     17             private readonly array $suites;
     18
     19             /** @var list<NamedGroup> */
     20             private readonly array $groups;
     21
     22             /** @var list<SignatureScheme> */
     23             private readonly array $schemes;
     24
     25             /** @var Closure(NamedGroup): KeyShare */
     26             private readonly Closure $keyShare;
     27
     28             private readonly string $random;
     29
     30             private readonly string $sni;
     31
     32             private KeyShare $share;
     33
     34             private CipherSuite $suite;
     35
     36             private KeySchedule $schedule;
     37
     38             private ?CipherSuite $retrySuite = null;
     39
     40             private Epoch $epoch = Epoch::Initial;
     41
     42             /** @var list<HandshakeType> */
     43             private array $expected = [];
     44
     45             /** @var array<string, string> */
     46             private array $buffers = [];
     47
     48             private string $transcript = '';
     49
     50             private string $clientSecret = '';
     51
     52             private string $serverSecret = '';
     53
     54             private string $leaf = '';
     55
     56             private bool $certificateRequested = false;
     57
     58             private string $protocol = '';
     59
     60             private string $peerParameters = '';
     61
     62             private ?HandshakeFailure $failure = null;
     63
     64             /**
     65              * @param list<string> $alpn
     66              * @param (Closure(NamedGroup): KeyShare)|null $keyShare
     67              * @param (Closure(int): string)|null $random
     68              * @param list<CipherSuite>|null $suites
     69              * @param (Closure(string): void)|null $keyLog
     70              */
+    71   716x      public function __construct(
     72                 private readonly string $serverName,
     73                 private readonly array $alpn,
     74                 private readonly string $transportParameters,
     75                 private readonly CertificateValidator $validator,
     76                 Capabilities $capabilities,
     77                 ?Closure $keyShare = null,
     78                 ?Closure $random = null,
     79                 ?array $suites = null,
     80                 private readonly ?Closure $keyLog = null,
     81             ) {
+    82   716x          if ($alpn === []) {
+    83     1x              throw new LogicException('Offer at least one application protocol.');
     84                 }
     85
+    86   715x          $available = $capabilities->suites();
+    87   715x          $offered = [];
     88
+    89   715x          foreach ($suites ?? $available as $suite) {
+    90   714x              if (\in_array($suite, $available, true) && !\in_array($suite, $offered, true)) {
+    91   713x                  $offered[] = $suite;
     92                     }
     93                 }
     94
+    95   715x          $this->suites = $offered;
     96
+    97   715x          if ($suites !== null && $this->suites === []) {
+    98     1x              throw new LogicException(\sprintf('None of the requested cipher suites (%s) is available in this PHP; Capabilities::missing() names what it lacks.', implode(', ', array_map(static fn(CipherSuite $suite): string => $suite->name, $suites))));
     99                 }
    100
+   101   714x          $this->groups = $capabilities->groups();
+   102   714x          $this->schemes = $capabilities->schemes();
+   103   714x          $this->suite = $this->suites[0] ?? throw new LogicException('This PHP has no TLS 1.3 cipher suite to offer; Capabilities::missing() names what it lacks.');
+   104   713x          $group = \in_array(NamedGroup::X25519, $this->groups, true) ? NamedGroup::X25519 : ($this->groups[0] ?? throw new LogicException('This PHP has no TLS 1.3 key exchange group to offer; Capabilities::missing() names what it lacks.'));
+   105   712x          $this->keyShare = $keyShare ?? KeyShare::generate(...);
+   106   712x          $this->share = ($this->keyShare)($group);
+   107   712x          $this->random = ($random ?? random_bytes(...))(32);
+   108   712x          $this->schedule = new KeySchedule($this->suite);
+   109   712x          $this->sni = strtolower(str_ends_with($serverName, '.') ? substr($serverName, 0, -1) : $serverName);
    110             }
    111
+   112   711x      public function start(): string
    113             {
+   114   711x          if ($this->failure instanceof HandshakeFailure) {
+   115     1x              throw $this->failure;
    116                 }
    117
+   118   710x          if ($this->transcript !== '') {
+   119     1x              throw new LogicException('The handshake has already started.');
    120                 }
    121
+   122   710x          $this->expected = [HandshakeType::ServerHello];
    123
+   124   710x          return $this->hello(null);
    125             }
    126
    127             /** @return list<Completed|SecretsReady|Send> */
+   128   644x      public function receive(Epoch $epoch, string $bytes): array
    129             {
+   130   644x          if ($this->failure instanceof HandshakeFailure) {
+   131     4x              throw $this->failure;
    132                 }
    133
    134                 try {
+   135   644x              return $this->consume($epoch, $bytes);
+   136    69x          } catch (HandshakeFailure $failure) {
+   137    65x              throw $this->failure = $failure;
+   138     4x          } catch (Throwable $error) {
+   139     4x              throw $this->failure = new HandshakeFailure(Alert::InternalError, \sprintf("the TLS handshake stopped on an error of this client's own (%s: %s). This is a defect in psr-components/http-client; please report it", $error::class, $error->getMessage()), $error);
    140                 }
    141             }
    142
    143             /** @return list<Completed|SecretsReady|Send> */
+   144   644x      private function consume(Epoch $epoch, string $bytes): array
    145             {
+   146   644x          if ($bytes !== '' && self::level($epoch) < self::level($this->epoch)) {
+   147     4x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent bytes at the %s level after the handshake moved to the %s level', $epoch->name, $this->epoch->name));
    148                 }
    149
+   150   644x          $buffer = ($this->buffers[$epoch->name] ?? '') . $bytes;
+   151   644x          $messages = Messages::split($buffer);
+   152   643x          $this->buffers[$epoch->name] = $buffer;
+   153   643x          $events = [];
    154
+   155   643x          foreach ($messages as [$type, $body]) {
+   156   643x              $events = [...$events, ...$this->handle($epoch, $type, $body)];
    157                 }
    158
+   159   629x          if ($buffer !== '' && self::level($epoch) < self::level($this->epoch)) {
+   160     3x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server left %d %s unread at the %s level after the handshake moved to the %s level', \strlen($buffer), \strlen($buffer) === 1 ? 'byte' : 'bytes', $epoch->name, $this->epoch->name));
    161                 }
    162
+   163   627x          return $events;
    164             }
    165
+   166   644x      private static function level(Epoch $epoch): int
    167             {
    168                 return match ($epoch) {
+   169   644x              Epoch::Initial => 0,
+   170   614x              Epoch::Handshake => 1,
+   171   644x              Epoch::Application => 2,
    172                 };
    173             }
    174
    175             /** @return list<Completed|SecretsReady|Send> */
+   176   643x      private function handle(Epoch $epoch, HandshakeType $type, string $body): array
    177             {
+   178   643x          if ($epoch !== $this->epoch || !\in_array($type, $this->expected, true)) {
+   179    12x              $expected = $this->expected === [] ? 'nothing' : implode(' or ', array_map(static fn(HandshakeType $type): string => $type->name, $this->expected));
    180
+   181    12x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent %s at the %s level, where the client expects %s at the %s level', $type->name, $epoch->name, $expected, $this->epoch->name));
    182                 }
    183
+   184   639x          $message = Encoder::message($type, $body);
    185
    186                 return match ($type) {
+   187   639x              HandshakeType::ServerHello => $this->serverHello($body, $message),
+   188   602x              HandshakeType::EncryptedExtensions => $this->encryptedExtensions($body, $message),
+   189   595x              HandshakeType::CertificateRequest => $this->certificateRequest($body, $message),
+   190   590x              HandshakeType::Certificate => $this->certificate($body, $message),
+   191   575x              HandshakeType::CertificateVerify => $this->certificateVerify($body, $message),
+   192   574x              HandshakeType::Finished => $this->finished($body, $message),
+   193   626x              default => self::ticket($body),
    194                 };
    195             }
    196
    197             /** @return list<SecretsReady|Send> */
+   198   639x      private function serverHello(string $body, string $message): array
    199             {
+   200   639x          $hello = ServerHello::parse($body, $this->suites);
    201
+   202   638x          if ($hello->retry) {
+   203    15x              return $this->retry($hello, $message);
    204                 }
    205
+   206   628x          if ($this->retrySuite instanceof CipherSuite && $hello->suite !== $this->retrySuite) {
+   207     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server chose %s in its ServerHello after choosing %s in its HelloRetryRequest', $hello->suite->name, $this->retrySuite->name));
    208                 }
    209
+   210   627x          [$group, $public] = $hello->share ?? [null, ''];
    211
+   212   627x          if ($group !== $this->share->group) {
+   213     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server answered with a key share for %s, but the client sent one only for %s', $group->name ?? 'no group', $this->share->group->name));
    214                 }
    215
+   216   626x          $this->suite = $hello->suite;
+   217   626x          $this->schedule = new KeySchedule($hello->suite);
+   218   626x          $this->transcript .= $message;
+   219   626x          [$this->clientSecret, $this->serverSecret] = $this->schedule->handshakeSecrets($this->share->agree($public), $this->hash());
+   220   626x          $this->epoch = Epoch::Handshake;
+   221   626x          $this->expected = [HandshakeType::EncryptedExtensions];
    222
+   223   626x          $this->log('CLIENT_HANDSHAKE_TRAFFIC_SECRET', $this->clientSecret);
+   224   623x          $this->log('SERVER_HANDSHAKE_TRAFFIC_SECRET', $this->serverSecret);
    225
+   226   623x          return [new SecretsReady(Epoch::Handshake, $hello->suite, $this->clientSecret, $this->serverSecret)];
    227             }
    228
    229             /** @return list<Send> */
+   230    15x      private function retry(ServerHello $retry, string $message): array
    231             {
+   232    15x          if ($this->retrySuite instanceof CipherSuite) {
+   233     1x              throw new HandshakeFailure(Alert::UnexpectedMessage, 'the server sent a second HelloRetryRequest; TLS 1.3 allows one per handshake');
    234                 }
    235
+   236    15x          $group = $retry->selectedGroup;
    237
+   238    15x          if ($group === $this->share->group) {
+   239     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client already sent one', $group->name));
    240                 }
    241
+   242    14x          if ($group instanceof NamedGroup && !\in_array($group, $this->groups, true)) {
+   243     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client did not offer that group', $group->name));
    244                 }
    245
+   246    13x          $this->retrySuite = $retry->suite;
+   247    13x          $this->transcript = Encoder::message(HandshakeType::MessageHash, hash($retry->suite->hash(), $this->transcript, true)) . $message;
    248
+   249    13x          if ($group instanceof NamedGroup) {
+   250     6x              $this->share = ($this->keyShare)($group);
    251                 }
    252
+   253    12x          $extensions = \strlen(ClientHello::extensions($this->sni, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $retry->cookie));
    254
+   255    12x          if ($extensions > 0xFFFF) {
+   256     6x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server sent a %d-byte cookie in its HelloRetryRequest; the ClientHello that returns it would carry %d bytes of extensions, and TLS allows 65535', \strlen($retry->cookie ?? ''), $extensions));
    257                 }
    258
+   259     7x          return [new Send(Epoch::Initial, $this->hello($retry->cookie))];
    260             }
    261
    262             /** @return list<never> */
+   263   602x      private function encryptedExtensions(string $body, string $message): array
    264             {
+   265   602x          $extensions = EncryptedExtensions::parse($body, $this->alpn, ClientHello::namesServer($this->sni));
+   266   595x          $this->protocol = $extensions->alpn;
+   267   595x          $this->peerParameters = $extensions->transportParameters;
+   268   595x          $this->transcript .= $message;
+   269   595x          $this->expected = [HandshakeType::CertificateRequest, HandshakeType::Certificate];
    270
+   271   595x          return [];
    272             }
    273
    274             /** @return list<never> */
+   275     8x      private function certificateRequest(string $body, string $message): array
    276             {
+   277     8x          CertificateRequest::parse($body);
+   278     3x          $this->certificateRequested = true;
+   279     3x          $this->transcript .= $message;
+   280     3x          $this->expected = [HandshakeType::Certificate];
    281
+   282     3x          return [];
    283             }
    284
    285             /** @return list<never> */
+   286   590x      private function certificate(string $body, string $message): array
    287             {
+   288   590x          $chain = Certificate::parse($body);
+   289   590x          $this->validator->validate($chain, $this->serverName);
+   290   575x          $this->leaf = $chain[0];
+   291   575x          $this->transcript .= $message;
+   292   575x          $this->expected = [HandshakeType::CertificateVerify];
    293
+   294   575x          return [];
    295             }
    296
    297             /** @return list<never> */
+   298   575x      private function certificateVerify(string $body, string $message): array
    299             {
+   300   575x          [$scheme, $signature] = CertificateVerify::parse($body, $this->schemes);
+   301   575x          SignatureVerifier::verify($scheme, $this->leaf, $this->hash(), $signature);
+   302   574x          $this->transcript .= $message;
+   303   574x          $this->expected = [HandshakeType::Finished];
    304
+   305   574x          return [];
    306             }
    307
    308             /** @return list<Completed|SecretsReady|Send> */
+   309   574x      private function finished(string $body, string $message): array
    310             {
+   311   574x          if (!hash_equals($this->schedule->finished($this->serverSecret, $this->hash()), $body)) {
+   312     1x              throw new HandshakeFailure(Alert::DecryptError, 'the server Finished message does not match the handshake transcript');
    313                 }
    314
+   315   573x          $this->transcript .= $message;
+   316   573x          [$client, $server] = $this->schedule->applicationSecrets($this->hash());
+   317   573x          $flight = $this->certificateRequested ? Encoder::message(HandshakeType::Certificate, Encoder::vector(1, '') . Encoder::vector(3, '')) : '';
+   318   573x          $this->transcript .= $flight;
+   319   573x          $flight .= Encoder::message(HandshakeType::Finished, $this->schedule->finished($this->clientSecret, $this->hash()));
+   320   573x          $this->epoch = Epoch::Application;
+   321   573x          $this->expected = [HandshakeType::NewSessionTicket];
    322
+   323   573x          $this->log('CLIENT_TRAFFIC_SECRET_0', $client);
+   324   573x          $this->log('SERVER_TRAFFIC_SECRET_0', $server);
    325
+   326   573x          return [
+   327   573x              new SecretsReady(Epoch::Application, $this->suite, $client, $server),
+   328   573x              new Send(Epoch::Handshake, $flight),
+   329   573x              new Completed($this->protocol, $this->peerParameters),
+   330   573x          ];
    331             }
    332
    333             /** @return list<never> */
+   334   485x      private static function ticket(string $body): array
    335             {
+   336   485x          $reader = new Reader($body);
+   337   485x          $reader->bytes(8);
+   338   484x          $reader->vector8();
    339
+   340   484x          if ($reader->vector16() === '') {
+   341     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent a NewSessionTicket with an empty ticket');
    342                 }
    343
+   344   483x          $reader->extensions();
+   345   483x          $reader->end();
    346
+   347   483x          return [];
    348             }
    349
+   350   710x      private function hello(?string $cookie): string
    351             {
+   352   710x          $hello = ClientHello::encode($this->random, $this->sni, $this->suites, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $cookie);
+   353   710x          $this->transcript .= $hello;
    354
+   355   710x          return $hello;
    356             }
    357
+   358   626x      private function hash(): string
    359             {
+   360   626x          return hash($this->suite->hash(), $this->transcript, true);
    361             }
    362
+   363   626x      private function log(string $label, string $secret): void
    364             {
+   365   626x          if ($this->keyLog instanceof Closure) {
+   366     6x              ($this->keyLog)($label . ' ' . bin2hex($this->random) . ' ' . bin2hex($secret) . "\n");
    367                 }
    368             }
    369         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
