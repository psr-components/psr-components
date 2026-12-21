[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ClientHandshake.php`

# `packages/http-client/src/Internal/Tls13/ClientHandshake.php`

**100.0%** of lines covered: 123 of 123.

[View on GitHub](https://github.com/psr-components/psr-components/blob/1223aa41cff2573b5fe70ad33e9039181c7354d0/packages/http-client/src/Internal/Tls13/ClientHandshake.php) at `1223aa4`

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
+    68    62x      public function __construct(
     69                 private readonly string $serverName,
     70                 private readonly array $alpn,
     71                 private readonly string $transportParameters,
     72                 private readonly CertificateValidator $validator,
     73                 Capabilities $capabilities,
     74                 ?Closure $keyShare = null,
     75                 ?Closure $random = null,
     76             ) {
+    77    62x          if ($alpn === []) {
+    78     1x              throw new LogicException('Offer at least one application protocol.');
     79                 }
     80
+    81    61x          $this->suites = $capabilities->suites();
+    82    61x          $this->groups = $capabilities->groups();
+    83    61x          $this->schemes = $capabilities->schemes();
+    84    61x          $this->suite = $this->suites[0] ?? throw new LogicException('This PHP has no TLS 1.3 cipher suite to offer; Capabilities::missing() names what it lacks.');
+    85    60x          $group = \in_array(NamedGroup::X25519, $this->groups, true) ? NamedGroup::X25519 : ($this->groups[0] ?? throw new LogicException('This PHP has no TLS 1.3 key exchange group to offer; Capabilities::missing() names what it lacks.'));
+    86    59x          $this->keyShare = $keyShare ?? KeyShare::generate(...);
+    87    59x          $this->share = ($this->keyShare)($group);
+    88    59x          $this->random = ($random ?? random_bytes(...))(32);
+    89    59x          $this->schedule = new KeySchedule($this->suite);
+    90    59x          $this->sni = strtolower(str_ends_with($serverName, '.') ? substr($serverName, 0, -1) : $serverName);
     91             }
     92
+    93    58x      public function start(): string
     94             {
+    95    58x          if ($this->failure instanceof HandshakeFailure) {
+    96     1x              throw $this->failure;
     97                 }
     98
+    99    57x          if ($this->transcript !== '') {
+   100     1x              throw new LogicException('The handshake has already started.');
    101                 }
    102
+   103    57x          $this->expected = [HandshakeType::ServerHello];
    104
+   105    57x          return $this->hello(null);
    106             }
    107
    108             /** @return list<Completed|SecretsReady|Send> */
+   109    56x      public function receive(Epoch $epoch, string $bytes): array
    110             {
+   111    56x          if ($this->failure instanceof HandshakeFailure) {
+   112     1x              throw $this->failure;
    113                 }
    114
    115                 try {
+   116    56x              return $this->consume($epoch, $bytes);
+   117    42x          } catch (HandshakeFailure $failure) {
+   118    42x              throw $this->failure = $failure;
    119                 }
    120             }
    121
    122             /** @return list<Completed|SecretsReady|Send> */
+   123    56x      private function consume(Epoch $epoch, string $bytes): array
    124             {
+   125    56x          if ($bytes !== '' && self::level($epoch) < self::level($this->epoch)) {
+   126     4x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent bytes at the %s level after the handshake moved to the %s level', $epoch->name, $this->epoch->name));
    127                 }
    128
+   129    56x          $buffer = ($this->buffers[$epoch->name] ?? '') . $bytes;
+   130    56x          $messages = Messages::split($buffer);
+   131    55x          $this->buffers[$epoch->name] = $buffer;
+   132    55x          $events = [];
    133
+   134    55x          foreach ($messages as [$type, $body]) {
+   135    55x              $events = [...$events, ...$this->handle($epoch, $type, $body)];
    136                 }
    137
+   138    47x          if ($buffer !== '' && self::level($epoch) < self::level($this->epoch)) {
+   139     3x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server left %d %s unread at the %s level after the handshake moved to the %s level', \strlen($buffer), \strlen($buffer) === 1 ? 'byte' : 'bytes', $epoch->name, $this->epoch->name));
    140                 }
    141
+   142    45x          return $events;
    143             }
    144
+   145    56x      private static function level(Epoch $epoch): int
    146             {
    147                 return match ($epoch) {
+   148    56x              Epoch::Initial => 0,
+   149    45x              Epoch::Handshake => 1,
+   150    56x              Epoch::Application => 2,
    151                 };
    152             }
    153
    154             /** @return list<Completed|SecretsReady|Send> */
+   155    55x      private function handle(Epoch $epoch, HandshakeType $type, string $body): array
    156             {
+   157    55x          if ($epoch !== $this->epoch || !\in_array($type, $this->expected, true)) {
+   158    12x              $expected = $this->expected === [] ? 'nothing' : implode(' or ', array_map(static fn(HandshakeType $type): string => $type->name, $this->expected));
    159
+   160    12x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent %s at the %s level, where the client expects %s at the %s level', $type->name, $epoch->name, $expected, $this->epoch->name));
    161                 }
    162
+   163    51x          $message = Encoder::message($type, $body);
    164
    165                 return match ($type) {
+   166    51x              HandshakeType::ServerHello => $this->serverHello($body, $message),
+   167    33x              HandshakeType::EncryptedExtensions => $this->encryptedExtensions($body, $message),
+   168    30x              HandshakeType::CertificateRequest => $this->certificateRequest($body, $message),
+   169    25x              HandshakeType::Certificate => $this->certificate($body, $message),
+   170    24x              HandshakeType::CertificateVerify => $this->certificateVerify($body, $message),
+   171    23x              HandshakeType::Finished => $this->finished($body, $message),
+   172    47x              default => self::ticket($body),
    173                 };
    174             }
    175
    176             /** @return list<SecretsReady|Send> */
+   177    51x      private function serverHello(string $body, string $message): array
    178             {
+   179    51x          $hello = ServerHello::parse($body, $this->suites);
    180
+   181    50x          if ($hello->retry) {
+   182     8x              return $this->retry($hello, $message);
    183                 }
    184
+   185    47x          if ($this->retrySuite instanceof CipherSuite && $hello->suite !== $this->retrySuite) {
+   186     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server chose %s in its ServerHello after choosing %s in its HelloRetryRequest', $hello->suite->name, $this->retrySuite->name));
    187                 }
    188
+   189    46x          [$group, $public] = $hello->share ?? [null, ''];
    190
+   191    46x          if ($group !== $this->share->group) {
+   192     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server answered with a key share for %s, but the client sent one only for %s', $group->name ?? 'no group', $this->share->group->name));
    193                 }
    194
+   195    45x          $this->suite = $hello->suite;
+   196    45x          $this->schedule = new KeySchedule($hello->suite);
+   197    45x          $this->transcript .= $message;
+   198    45x          [$this->clientSecret, $this->serverSecret] = $this->schedule->handshakeSecrets($this->share->agree($public), $this->hash());
+   199    45x          $this->epoch = Epoch::Handshake;
+   200    45x          $this->expected = [HandshakeType::EncryptedExtensions];
    201
+   202    45x          return [new SecretsReady(Epoch::Handshake, $hello->suite, $this->clientSecret, $this->serverSecret)];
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
+   233    33x      private function encryptedExtensions(string $body, string $message): array
    234             {
+   235    33x          $extensions = EncryptedExtensions::parse($body, $this->alpn, ClientHello::namesServer($this->sni));
+   236    30x          $this->protocol = $extensions->alpn;
+   237    30x          $this->peerParameters = $extensions->transportParameters;
+   238    30x          $this->transcript .= $message;
+   239    30x          $this->expected = [HandshakeType::CertificateRequest, HandshakeType::Certificate];
    240
+   241    30x          return [];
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
+   256    25x      private function certificate(string $body, string $message): array
    257             {
+   258    25x          $chain = Certificate::parse($body);
+   259    25x          $this->validator->validate($chain, $this->serverName);
+   260    24x          $this->leaf = $chain[0];
+   261    24x          $this->transcript .= $message;
+   262    24x          $this->expected = [HandshakeType::CertificateVerify];
    263
+   264    24x          return [];
    265             }
    266
    267             /** @return list<never> */
+   268    24x      private function certificateVerify(string $body, string $message): array
    269             {
+   270    24x          [$scheme, $signature] = CertificateVerify::parse($body, $this->schemes);
+   271    24x          SignatureVerifier::verify($scheme, $this->leaf, $this->hash(), $signature);
+   272    23x          $this->transcript .= $message;
+   273    23x          $this->expected = [HandshakeType::Finished];
    274
+   275    23x          return [];
    276             }
    277
    278             /** @return list<Completed|SecretsReady|Send> */
+   279    23x      private function finished(string $body, string $message): array
    280             {
+   281    23x          if (!hash_equals($this->schedule->finished($this->serverSecret, $this->hash()), $body)) {
+   282     1x              throw new HandshakeFailure(Alert::DecryptError, 'the server Finished message does not match the handshake transcript');
    283                 }
    284
+   285    22x          $this->transcript .= $message;
+   286    22x          [$client, $server] = $this->schedule->applicationSecrets($this->hash());
+   287    22x          $flight = $this->certificateRequested ? Encoder::message(HandshakeType::Certificate, Encoder::vector(1, '') . Encoder::vector(3, '')) : '';
+   288    22x          $this->transcript .= $flight;
+   289    22x          $flight .= Encoder::message(HandshakeType::Finished, $this->schedule->finished($this->clientSecret, $this->hash()));
+   290    22x          $this->epoch = Epoch::Application;
+   291    22x          $this->expected = [HandshakeType::NewSessionTicket];
    292
+   293    22x          return [
+   294    22x              new SecretsReady(Epoch::Application, $this->suite, $client, $server),
+   295    22x              new Send(Epoch::Handshake, $flight),
+   296    22x              new Completed($this->protocol, $this->peerParameters),
+   297    22x          ];
    298             }
    299
    300             /** @return list<never> */
+   301     5x      private static function ticket(string $body): array
    302             {
+   303     5x          $reader = new Reader($body);
+   304     5x          $reader->bytes(8);
+   305     4x          $reader->vector8();
    306
+   307     4x          if ($reader->vector16() === '') {
+   308     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent a NewSessionTicket with an empty ticket');
    309                 }
    310
+   311     3x          $reader->extensions();
+   312     3x          $reader->end();
    313
+   314     3x          return [];
    315             }
    316
+   317    57x      private function hello(?string $cookie): string
    318             {
+   319    57x          $hello = ClientHello::encode($this->random, $this->sni, $this->suites, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $cookie);
+   320    57x          $this->transcript .= $hello;
    321
+   322    57x          return $hello;
    323             }
    324
+   325    45x      private function hash(): string
    326             {
+   327    45x          return hash($this->suite->hash(), $this->transcript, true);
    328             }
    329         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
