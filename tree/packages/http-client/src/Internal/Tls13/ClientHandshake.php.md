[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ClientHandshake.php`

# `packages/http-client/src/Internal/Tls13/ClientHandshake.php`

**100.0%** of lines covered: 123 of 123.

[View on GitHub](https://github.com/psr-components/psr-components/blob/9babd60ca222fc7dfa5fb0299a26a8eedfe92053/packages/http-client/src/Internal/Tls13/ClientHandshake.php) at `9babd60`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
     67              */
+    68   509x      public function __construct(
     69                 private readonly string $serverName,
     70                 private readonly array $alpn,
     71                 private readonly string $transportParameters,
     72                 private readonly CertificateValidator $validator,
     73                 Capabilities $capabilities,
     74                 ?Closure $keyShare = null,
     75                 ?Closure $random = null,
     76             ) {
+    77   509x          if ($alpn === []) {
+    78     1x              throw new LogicException('Offer at least one application protocol.');
     79                 }
     80
+    81   508x          $this->suites = $capabilities->suites();
+    82   508x          $this->groups = $capabilities->groups();
+    83   508x          $this->schemes = $capabilities->schemes();
+    84   508x          $this->suite = $this->suites[0] ?? throw new LogicException('This PHP has no TLS 1.3 cipher suite to offer; Capabilities::missing() names what it lacks.');
+    85   507x          $group = \in_array(NamedGroup::X25519, $this->groups, true) ? NamedGroup::X25519 : ($this->groups[0] ?? throw new LogicException('This PHP has no TLS 1.3 key exchange group to offer; Capabilities::missing() names what it lacks.'));
+    86   506x          $this->keyShare = $keyShare ?? KeyShare::generate(...);
+    87   506x          $this->share = ($this->keyShare)($group);
+    88   506x          $this->random = ($random ?? random_bytes(...))(32);
+    89   506x          $this->schedule = new KeySchedule($this->suite);
+    90   506x          $this->sni = strtolower(str_ends_with($serverName, '.') ? substr($serverName, 0, -1) : $serverName);
     91             }
     92
+    93   505x      public function start(): string
     94             {
+    95   505x          if ($this->failure instanceof HandshakeFailure) {
+    96     1x              throw $this->failure;
     97                 }
     98
+    99   504x          if ($this->transcript !== '') {
+   100     1x              throw new LogicException('The handshake has already started.');
    101                 }
    102
+   103   504x          $this->expected = [HandshakeType::ServerHello];
    104
+   105   504x          return $this->hello(null);
    106             }
    107
    108             /** @return list<Completed|SecretsReady|Send> */
+   109   472x      public function receive(Epoch $epoch, string $bytes): array
    110             {
+   111   472x          if ($this->failure instanceof HandshakeFailure) {
+   112     1x              throw $this->failure;
    113                 }
    114
    115                 try {
+   116   472x              return $this->consume($epoch, $bytes);
+   117    54x          } catch (HandshakeFailure $failure) {
+   118    54x              throw $this->failure = $failure;
    119                 }
    120             }
    121
    122             /** @return list<Completed|SecretsReady|Send> */
+   123   472x      private function consume(Epoch $epoch, string $bytes): array
    124             {
+   125   472x          if ($bytes !== '' && self::level($epoch) < self::level($this->epoch)) {
+   126     4x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent bytes at the %s level after the handshake moved to the %s level', $epoch->name, $this->epoch->name));
    127                 }
    128
+   129   472x          $buffer = ($this->buffers[$epoch->name] ?? '') . $bytes;
+   130   472x          $messages = Messages::split($buffer);
+   131   471x          $this->buffers[$epoch->name] = $buffer;
+   132   471x          $events = [];
    133
+   134   471x          foreach ($messages as [$type, $body]) {
+   135   471x              $events = [...$events, ...$this->handle($epoch, $type, $body)];
    136                 }
    137
+   138   463x          if ($buffer !== '' && self::level($epoch) < self::level($this->epoch)) {
+   139     3x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server left %d %s unread at the %s level after the handshake moved to the %s level', \strlen($buffer), \strlen($buffer) === 1 ? 'byte' : 'bytes', $epoch->name, $this->epoch->name));
    140                 }
    141
+   142   461x          return $events;
    143             }
    144
+   145   472x      private static function level(Epoch $epoch): int
    146             {
    147                 return match ($epoch) {
+   148   472x              Epoch::Initial => 0,
+   149   457x              Epoch::Handshake => 1,
+   150   472x              Epoch::Application => 2,
    151                 };
    152             }
    153
    154             /** @return list<Completed|SecretsReady|Send> */
+   155   471x      private function handle(Epoch $epoch, HandshakeType $type, string $body): array
    156             {
+   157   471x          if ($epoch !== $this->epoch || !\in_array($type, $this->expected, true)) {
+   158    12x              $expected = $this->expected === [] ? 'nothing' : implode(' or ', array_map(static fn(HandshakeType $type): string => $type->name, $this->expected));
    159
+   160    12x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent %s at the %s level, where the client expects %s at the %s level', $type->name, $epoch->name, $expected, $this->epoch->name));
    161                 }
    162
+   163   467x          $message = Encoder::message($type, $body);
    164
    165                 return match ($type) {
+   166   467x              HandshakeType::ServerHello => $this->serverHello($body, $message),
+   167   445x              HandshakeType::EncryptedExtensions => $this->encryptedExtensions($body, $message),
+   168   440x              HandshakeType::CertificateRequest => $this->certificateRequest($body, $message),
+   169   435x              HandshakeType::Certificate => $this->certificate($body, $message),
+   170   424x              HandshakeType::CertificateVerify => $this->certificateVerify($body, $message),
+   171   423x              HandshakeType::Finished => $this->finished($body, $message),
+   172   463x              default => self::ticket($body),
    173                 };
    174             }
    175
    176             /** @return list<SecretsReady|Send> */
+   177   467x      private function serverHello(string $body, string $message): array
    178             {
+   179   467x          $hello = ServerHello::parse($body, $this->suites);
    180
+   181   466x          if ($hello->retry) {
+   182     8x              return $this->retry($hello, $message);
    183                 }
    184
+   185   463x          if ($this->retrySuite instanceof CipherSuite && $hello->suite !== $this->retrySuite) {
+   186     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server chose %s in its ServerHello after choosing %s in its HelloRetryRequest', $hello->suite->name, $this->retrySuite->name));
    187                 }
    188
+   189   462x          [$group, $public] = $hello->share ?? [null, ''];
    190
+   191   462x          if ($group !== $this->share->group) {
+   192     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server answered with a key share for %s, but the client sent one only for %s', $group->name ?? 'no group', $this->share->group->name));
    193                 }
    194
+   195   461x          $this->suite = $hello->suite;
+   196   461x          $this->schedule = new KeySchedule($hello->suite);
+   197   461x          $this->transcript .= $message;
+   198   461x          [$this->clientSecret, $this->serverSecret] = $this->schedule->handshakeSecrets($this->share->agree($public), $this->hash());
+   199   461x          $this->epoch = Epoch::Handshake;
+   200   461x          $this->expected = [HandshakeType::EncryptedExtensions];
    201
+   202   461x          return [new SecretsReady(Epoch::Handshake, $hello->suite, $this->clientSecret, $this->serverSecret)];
    203             }
    204
    205             /** @return list<Send> */
+   206     8x      private function retry(ServerHello $retry, string $message): array
    207             {
+   208     8x          if ($this->retrySuite instanceof CipherSuite) {
+   209     1x              throw new HandshakeFailure(Alert::UnexpectedMessage, 'the server sent a second HelloRetryRequest; TLS 1.3 allows one per handshake');
    210                 }
    211
+   212     8x          $group = $retry->selectedGroup;
    213
+   214     8x          if ($group === $this->share->group) {
+   215     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client already sent one', $group->name));
    216                 }
    217
+   218     7x          if ($group instanceof NamedGroup && !\in_array($group, $this->groups, true)) {
+   219     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client did not offer that group', $group->name));
    220                 }
    221
+   222     6x          $this->retrySuite = $retry->suite;
+   223     6x          $this->transcript = Encoder::message(HandshakeType::MessageHash, hash($retry->suite->hash(), $this->transcript, true)) . $message;
    224
+   225     6x          if ($group instanceof NamedGroup) {
+   226     5x              $this->share = ($this->keyShare)($group);
    227                 }
    228
+   229     6x          return [new Send(Epoch::Initial, $this->hello($retry->cookie))];
    230             }
    231
    232             /** @return list<never> */
+   233   445x      private function encryptedExtensions(string $body, string $message): array
    234             {
+   235   445x          $extensions = EncryptedExtensions::parse($body, $this->alpn, ClientHello::namesServer($this->sni));
+   236   440x          $this->protocol = $extensions->alpn;
+   237   440x          $this->peerParameters = $extensions->transportParameters;
+   238   440x          $this->transcript .= $message;
+   239   440x          $this->expected = [HandshakeType::CertificateRequest, HandshakeType::Certificate];
    240
+   241   440x          return [];
    242             }
    243
    244             /** @return list<never> */
+   245     8x      private function certificateRequest(string $body, string $message): array
    246             {
+   247     8x          CertificateRequest::parse($body);
+   248     3x          $this->certificateRequested = true;
+   249     3x          $this->transcript .= $message;
+   250     3x          $this->expected = [HandshakeType::Certificate];
    251
+   252     3x          return [];
    253             }
    254
    255             /** @return list<never> */
+   256   435x      private function certificate(string $body, string $message): array
    257             {
+   258   435x          $chain = Certificate::parse($body);
+   259   435x          $this->validator->validate($chain, $this->serverName);
+   260   424x          $this->leaf = $chain[0];
+   261   424x          $this->transcript .= $message;
+   262   424x          $this->expected = [HandshakeType::CertificateVerify];
    263
+   264   424x          return [];
    265             }
    266
    267             /** @return list<never> */
+   268   424x      private function certificateVerify(string $body, string $message): array
    269             {
+   270   424x          [$scheme, $signature] = CertificateVerify::parse($body, $this->schemes);
+   271   424x          SignatureVerifier::verify($scheme, $this->leaf, $this->hash(), $signature);
+   272   423x          $this->transcript .= $message;
+   273   423x          $this->expected = [HandshakeType::Finished];
    274
+   275   423x          return [];
    276             }
    277
    278             /** @return list<Completed|SecretsReady|Send> */
+   279   423x      private function finished(string $body, string $message): array
    280             {
+   281   423x          if (!hash_equals($this->schedule->finished($this->serverSecret, $this->hash()), $body)) {
+   282     1x              throw new HandshakeFailure(Alert::DecryptError, 'the server Finished message does not match the handshake transcript');
    283                 }
    284
+   285   422x          $this->transcript .= $message;
+   286   422x          [$client, $server] = $this->schedule->applicationSecrets($this->hash());
+   287   422x          $flight = $this->certificateRequested ? Encoder::message(HandshakeType::Certificate, Encoder::vector(1, '') . Encoder::vector(3, '')) : '';
+   288   422x          $this->transcript .= $flight;
+   289   422x          $flight .= Encoder::message(HandshakeType::Finished, $this->schedule->finished($this->clientSecret, $this->hash()));
+   290   422x          $this->epoch = Epoch::Application;
+   291   422x          $this->expected = [HandshakeType::NewSessionTicket];
    292
+   293   422x          return [
+   294   422x              new SecretsReady(Epoch::Application, $this->suite, $client, $server),
+   295   422x              new Send(Epoch::Handshake, $flight),
+   296   422x              new Completed($this->protocol, $this->peerParameters),
+   297   422x          ];
    298             }
    299
    300             /** @return list<never> */
+   301   355x      private static function ticket(string $body): array
    302             {
+   303   355x          $reader = new Reader($body);
+   304   355x          $reader->bytes(8);
+   305   354x          $reader->vector8();
    306
+   307   354x          if ($reader->vector16() === '') {
+   308     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent a NewSessionTicket with an empty ticket');
    309                 }
    310
+   311   353x          $reader->extensions();
+   312   353x          $reader->end();
    313
+   314   353x          return [];
    315             }
    316
+   317   504x      private function hello(?string $cookie): string
    318             {
+   319   504x          $hello = ClientHello::encode($this->random, $this->sni, $this->suites, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $cookie);
+   320   504x          $this->transcript .= $hello;
    321
+   322   504x          return $hello;
    323             }
    324
+   325   461x      private function hash(): string
    326             {
+   327   461x          return hash($this->suite->hash(), $this->transcript, true);
    328             }
    329         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
