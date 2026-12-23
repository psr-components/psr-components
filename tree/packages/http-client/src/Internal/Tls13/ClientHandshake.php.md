[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ClientHandshake.php`

# `packages/http-client/src/Internal/Tls13/ClientHandshake.php`

**100.0%** of lines covered: 132 of 132.

[View on GitHub](https://github.com/psr-components/psr-components/blob/76e303ad3c690744d43aa118b004a7f7ef60522a/packages/http-client/src/Internal/Tls13/ClientHandshake.php) at `76e303a`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
      9
     10         /**
     11          * @internal
     12          */
     13         final class ClientHandshake
     14         {
     15             /** @var list<CipherSuite> */
     16             private readonly array $suites;
     17
     18             /** @var list<NamedGroup> */
     19             private readonly array $groups;
     20
     21             /** @var list<SignatureScheme> */
     22             private readonly array $schemes;
     23
     24             /** @var Closure(NamedGroup): KeyShare */
     25             private readonly Closure $keyShare;
     26
     27             private readonly string $random;
     28
     29             private readonly string $sni;
     30
     31             private KeyShare $share;
     32
     33             private CipherSuite $suite;
     34
     35             private KeySchedule $schedule;
     36
     37             private ?CipherSuite $retrySuite = null;
     38
     39             private Epoch $epoch = Epoch::Initial;
     40
     41             /** @var list<HandshakeType> */
     42             private array $expected = [];
     43
     44             /** @var array<string, string> */
     45             private array $buffers = [];
     46
     47             private string $transcript = '';
     48
     49             private string $clientSecret = '';
     50
     51             private string $serverSecret = '';
     52
     53             private string $leaf = '';
     54
     55             private bool $certificateRequested = false;
     56
     57             private string $protocol = '';
     58
     59             private string $peerParameters = '';
     60
     61             private ?HandshakeFailure $failure = null;
     62
     63             /**
     64              * @param list<string> $alpn
     65              * @param (Closure(NamedGroup): KeyShare)|null $keyShare
     66              * @param (Closure(int): string)|null $random
     67              * @param list<CipherSuite>|null $suites
     68              * @param (Closure(string): void)|null $keyLog
     69              */
+    70   563x      public function __construct(
     71                 private readonly string $serverName,
     72                 private readonly array $alpn,
     73                 private readonly string $transportParameters,
     74                 private readonly CertificateValidator $validator,
     75                 Capabilities $capabilities,
     76                 ?Closure $keyShare = null,
     77                 ?Closure $random = null,
     78                 ?array $suites = null,
     79                 private readonly ?Closure $keyLog = null,
     80             ) {
+    81   563x          if ($alpn === []) {
+    82     1x              throw new LogicException('Offer at least one application protocol.');
     83                 }
     84
+    85   562x          $available = $capabilities->suites();
+    86   562x          $this->suites = $suites === null ? $available : array_values(array_filter($suites, static fn(CipherSuite $suite): bool => \in_array($suite, $available, true)));
     87
+    88   562x          if ($suites !== null && $this->suites === []) {
+    89     1x              throw new LogicException(\sprintf('None of the requested cipher suites (%s) is available in this PHP; Capabilities::missing() names what it lacks.', implode(', ', array_map(static fn(CipherSuite $suite): string => $suite->name, $suites))));
     90                 }
     91
+    92   561x          $this->groups = $capabilities->groups();
+    93   561x          $this->schemes = $capabilities->schemes();
+    94   561x          $this->suite = $this->suites[0] ?? throw new LogicException('This PHP has no TLS 1.3 cipher suite to offer; Capabilities::missing() names what it lacks.');
+    95   560x          $group = \in_array(NamedGroup::X25519, $this->groups, true) ? NamedGroup::X25519 : ($this->groups[0] ?? throw new LogicException('This PHP has no TLS 1.3 key exchange group to offer; Capabilities::missing() names what it lacks.'));
+    96   559x          $this->keyShare = $keyShare ?? KeyShare::generate(...);
+    97   559x          $this->share = ($this->keyShare)($group);
+    98   559x          $this->random = ($random ?? random_bytes(...))(32);
+    99   559x          $this->schedule = new KeySchedule($this->suite);
+   100   559x          $this->sni = strtolower(str_ends_with($serverName, '.') ? substr($serverName, 0, -1) : $serverName);
    101             }
    102
+   103   508x      private function log(string $label, string $secret): void
    104             {
+   105   508x          if ($this->keyLog instanceof Closure) {
+   106     3x              ($this->keyLog)($label . ' ' . bin2hex($this->random) . ' ' . bin2hex($secret) . "\n");
    107                 }
    108             }
    109
+   110   558x      public function start(): string
    111             {
+   112   558x          if ($this->failure instanceof HandshakeFailure) {
+   113     1x              throw $this->failure;
    114                 }
    115
+   116   557x          if ($this->transcript !== '') {
+   117     1x              throw new LogicException('The handshake has already started.');
    118                 }
    119
+   120   557x          $this->expected = [HandshakeType::ServerHello];
    121
+   122   557x          return $this->hello(null);
    123             }
    124
    125             /** @return list<Completed|SecretsReady|Send> */
+   126   519x      public function receive(Epoch $epoch, string $bytes): array
    127             {
+   128   519x          if ($this->failure instanceof HandshakeFailure) {
+   129     1x              throw $this->failure;
    130                 }
    131
    132                 try {
+   133   519x              return $this->consume($epoch, $bytes);
+   134    54x          } catch (HandshakeFailure $failure) {
+   135    54x              throw $this->failure = $failure;
    136                 }
    137             }
    138
    139             /** @return list<Completed|SecretsReady|Send> */
+   140   519x      private function consume(Epoch $epoch, string $bytes): array
    141             {
+   142   519x          if ($bytes !== '' && self::level($epoch) < self::level($this->epoch)) {
+   143     4x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent bytes at the %s level after the handshake moved to the %s level', $epoch->name, $this->epoch->name));
    144                 }
    145
+   146   519x          $buffer = ($this->buffers[$epoch->name] ?? '') . $bytes;
+   147   519x          $messages = Messages::split($buffer);
+   148   518x          $this->buffers[$epoch->name] = $buffer;
+   149   518x          $events = [];
    150
+   151   518x          foreach ($messages as [$type, $body]) {
+   152   518x              $events = [...$events, ...$this->handle($epoch, $type, $body)];
    153                 }
    154
+   155   510x          if ($buffer !== '' && self::level($epoch) < self::level($this->epoch)) {
+   156     3x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server left %d %s unread at the %s level after the handshake moved to the %s level', \strlen($buffer), \strlen($buffer) === 1 ? 'byte' : 'bytes', $epoch->name, $this->epoch->name));
    157                 }
    158
+   159   508x          return $events;
    160             }
    161
+   162   519x      private static function level(Epoch $epoch): int
    163             {
    164                 return match ($epoch) {
+   165   519x              Epoch::Initial => 0,
+   166   504x              Epoch::Handshake => 1,
+   167   519x              Epoch::Application => 2,
    168                 };
    169             }
    170
    171             /** @return list<Completed|SecretsReady|Send> */
+   172   518x      private function handle(Epoch $epoch, HandshakeType $type, string $body): array
    173             {
+   174   518x          if ($epoch !== $this->epoch || !\in_array($type, $this->expected, true)) {
+   175    12x              $expected = $this->expected === [] ? 'nothing' : implode(' or ', array_map(static fn(HandshakeType $type): string => $type->name, $this->expected));
    176
+   177    12x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent %s at the %s level, where the client expects %s at the %s level', $type->name, $epoch->name, $expected, $this->epoch->name));
    178                 }
    179
+   180   514x          $message = Encoder::message($type, $body);
    181
    182                 return match ($type) {
+   183   514x              HandshakeType::ServerHello => $this->serverHello($body, $message),
+   184   492x              HandshakeType::EncryptedExtensions => $this->encryptedExtensions($body, $message),
+   185   487x              HandshakeType::CertificateRequest => $this->certificateRequest($body, $message),
+   186   482x              HandshakeType::Certificate => $this->certificate($body, $message),
+   187   471x              HandshakeType::CertificateVerify => $this->certificateVerify($body, $message),
+   188   470x              HandshakeType::Finished => $this->finished($body, $message),
+   189   510x              default => self::ticket($body),
    190                 };
    191             }
    192
    193             /** @return list<SecretsReady|Send> */
+   194   514x      private function serverHello(string $body, string $message): array
    195             {
+   196   514x          $hello = ServerHello::parse($body, $this->suites);
    197
+   198   513x          if ($hello->retry) {
+   199     8x              return $this->retry($hello, $message);
    200                 }
    201
+   202   510x          if ($this->retrySuite instanceof CipherSuite && $hello->suite !== $this->retrySuite) {
+   203     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server chose %s in its ServerHello after choosing %s in its HelloRetryRequest', $hello->suite->name, $this->retrySuite->name));
    204                 }
    205
+   206   509x          [$group, $public] = $hello->share ?? [null, ''];
    207
+   208   509x          if ($group !== $this->share->group) {
+   209     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server answered with a key share for %s, but the client sent one only for %s', $group->name ?? 'no group', $this->share->group->name));
    210                 }
    211
+   212   508x          $this->suite = $hello->suite;
+   213   508x          $this->schedule = new KeySchedule($hello->suite);
+   214   508x          $this->transcript .= $message;
+   215   508x          [$this->clientSecret, $this->serverSecret] = $this->schedule->handshakeSecrets($this->share->agree($public), $this->hash());
+   216   508x          $this->epoch = Epoch::Handshake;
+   217   508x          $this->expected = [HandshakeType::EncryptedExtensions];
    218
+   219   508x          $this->log('CLIENT_HANDSHAKE_TRAFFIC_SECRET', $this->clientSecret);
+   220   508x          $this->log('SERVER_HANDSHAKE_TRAFFIC_SECRET', $this->serverSecret);
    221
+   222   508x          return [new SecretsReady(Epoch::Handshake, $hello->suite, $this->clientSecret, $this->serverSecret)];
    223             }
    224
    225             /** @return list<Send> */
+   226     8x      private function retry(ServerHello $retry, string $message): array
    227             {
+   228     8x          if ($this->retrySuite instanceof CipherSuite) {
+   229     1x              throw new HandshakeFailure(Alert::UnexpectedMessage, 'the server sent a second HelloRetryRequest; TLS 1.3 allows one per handshake');
    230                 }
    231
+   232     8x          $group = $retry->selectedGroup;
    233
+   234     8x          if ($group === $this->share->group) {
+   235     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client already sent one', $group->name));
    236                 }
    237
+   238     7x          if ($group instanceof NamedGroup && !\in_array($group, $this->groups, true)) {
+   239     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client did not offer that group', $group->name));
    240                 }
    241
+   242     6x          $this->retrySuite = $retry->suite;
+   243     6x          $this->transcript = Encoder::message(HandshakeType::MessageHash, hash($retry->suite->hash(), $this->transcript, true)) . $message;
    244
+   245     6x          if ($group instanceof NamedGroup) {
+   246     5x              $this->share = ($this->keyShare)($group);
    247                 }
    248
+   249     6x          return [new Send(Epoch::Initial, $this->hello($retry->cookie))];
    250             }
    251
    252             /** @return list<never> */
+   253   492x      private function encryptedExtensions(string $body, string $message): array
    254             {
+   255   492x          $extensions = EncryptedExtensions::parse($body, $this->alpn, ClientHello::namesServer($this->sni));
+   256   487x          $this->protocol = $extensions->alpn;
+   257   487x          $this->peerParameters = $extensions->transportParameters;
+   258   487x          $this->transcript .= $message;
+   259   487x          $this->expected = [HandshakeType::CertificateRequest, HandshakeType::Certificate];
    260
+   261   487x          return [];
    262             }
    263
    264             /** @return list<never> */
+   265     8x      private function certificateRequest(string $body, string $message): array
    266             {
+   267     8x          CertificateRequest::parse($body);
+   268     3x          $this->certificateRequested = true;
+   269     3x          $this->transcript .= $message;
+   270     3x          $this->expected = [HandshakeType::Certificate];
    271
+   272     3x          return [];
    273             }
    274
    275             /** @return list<never> */
+   276   482x      private function certificate(string $body, string $message): array
    277             {
+   278   482x          $chain = Certificate::parse($body);
+   279   482x          $this->validator->validate($chain, $this->serverName);
+   280   471x          $this->leaf = $chain[0];
+   281   471x          $this->transcript .= $message;
+   282   471x          $this->expected = [HandshakeType::CertificateVerify];
    283
+   284   471x          return [];
    285             }
    286
    287             /** @return list<never> */
+   288   471x      private function certificateVerify(string $body, string $message): array
    289             {
+   290   471x          [$scheme, $signature] = CertificateVerify::parse($body, $this->schemes);
+   291   471x          SignatureVerifier::verify($scheme, $this->leaf, $this->hash(), $signature);
+   292   470x          $this->transcript .= $message;
+   293   470x          $this->expected = [HandshakeType::Finished];
    294
+   295   470x          return [];
    296             }
    297
    298             /** @return list<Completed|SecretsReady|Send> */
+   299   470x      private function finished(string $body, string $message): array
    300             {
+   301   470x          if (!hash_equals($this->schedule->finished($this->serverSecret, $this->hash()), $body)) {
+   302     1x              throw new HandshakeFailure(Alert::DecryptError, 'the server Finished message does not match the handshake transcript');
    303                 }
    304
+   305   469x          $this->transcript .= $message;
+   306   469x          [$client, $server] = $this->schedule->applicationSecrets($this->hash());
+   307   469x          $flight = $this->certificateRequested ? Encoder::message(HandshakeType::Certificate, Encoder::vector(1, '') . Encoder::vector(3, '')) : '';
+   308   469x          $this->transcript .= $flight;
+   309   469x          $flight .= Encoder::message(HandshakeType::Finished, $this->schedule->finished($this->clientSecret, $this->hash()));
+   310   469x          $this->epoch = Epoch::Application;
+   311   469x          $this->expected = [HandshakeType::NewSessionTicket];
    312
+   313   469x          $this->log('CLIENT_TRAFFIC_SECRET_0', $client);
+   314   469x          $this->log('SERVER_TRAFFIC_SECRET_0', $server);
    315
+   316   469x          return [
+   317   469x              new SecretsReady(Epoch::Application, $this->suite, $client, $server),
+   318   469x              new Send(Epoch::Handshake, $flight),
+   319   469x              new Completed($this->protocol, $this->peerParameters),
+   320   469x          ];
    321             }
    322
    323             /** @return list<never> */
+   324   396x      private static function ticket(string $body): array
    325             {
+   326   396x          $reader = new Reader($body);
+   327   396x          $reader->bytes(8);
+   328   395x          $reader->vector8();
    329
+   330   395x          if ($reader->vector16() === '') {
+   331     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent a NewSessionTicket with an empty ticket');
    332                 }
    333
+   334   394x          $reader->extensions();
+   335   394x          $reader->end();
    336
+   337   394x          return [];
    338             }
    339
+   340   557x      private function hello(?string $cookie): string
    341             {
+   342   557x          $hello = ClientHello::encode($this->random, $this->sni, $this->suites, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $cookie);
+   343   557x          $this->transcript .= $hello;
    344
+   345   557x          return $hello;
    346             }
    347
+   348   508x      private function hash(): string
    349             {
+   350   508x          return hash($this->suite->hash(), $this->transcript, true);
    351             }
    352         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
