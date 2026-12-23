[psr-components/psr-components](../../../../../../README.md) / [packages](../../../../README.md) / [http-client](../../../README.md) / [src](../../README.md) / [Internal](../README.md) / [Tls13](README.md) / `ClientHandshake.php`

# `packages/http-client/src/Internal/Tls13/ClientHandshake.php`

**100.0%** of lines covered: 136 of 136.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/packages/http-client/src/Internal/Tls13/ClientHandshake.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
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
+    70   609x      public function __construct(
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
+    81   609x          if ($alpn === []) {
+    82     1x              throw new LogicException('Offer at least one application protocol.');
     83                 }
     84
+    85   608x          $available = $capabilities->suites();
+    86   608x          $offered = [];
     87
+    88   608x          foreach ($suites ?? $available as $suite) {
+    89   607x              if (\in_array($suite, $available, true) && !\in_array($suite, $offered, true)) {
+    90   606x                  $offered[] = $suite;
     91                     }
     92                 }
     93
+    94   608x          $this->suites = $offered;
     95
+    96   608x          if ($suites !== null && $this->suites === []) {
+    97     1x              throw new LogicException(\sprintf('None of the requested cipher suites (%s) is available in this PHP; Capabilities::missing() names what it lacks.', implode(', ', array_map(static fn(CipherSuite $suite): string => $suite->name, $suites))));
     98                 }
     99
+   100   607x          $this->groups = $capabilities->groups();
+   101   607x          $this->schemes = $capabilities->schemes();
+   102   607x          $this->suite = $this->suites[0] ?? throw new LogicException('This PHP has no TLS 1.3 cipher suite to offer; Capabilities::missing() names what it lacks.');
+   103   606x          $group = \in_array(NamedGroup::X25519, $this->groups, true) ? NamedGroup::X25519 : ($this->groups[0] ?? throw new LogicException('This PHP has no TLS 1.3 key exchange group to offer; Capabilities::missing() names what it lacks.'));
+   104   605x          $this->keyShare = $keyShare ?? KeyShare::generate(...);
+   105   605x          $this->share = ($this->keyShare)($group);
+   106   605x          $this->random = ($random ?? random_bytes(...))(32);
+   107   605x          $this->schedule = new KeySchedule($this->suite);
+   108   605x          $this->sni = strtolower(str_ends_with($serverName, '.') ? substr($serverName, 0, -1) : $serverName);
    109             }
    110
+   111   604x      public function start(): string
    112             {
+   113   604x          if ($this->failure instanceof HandshakeFailure) {
+   114     1x              throw $this->failure;
    115                 }
    116
+   117   603x          if ($this->transcript !== '') {
+   118     1x              throw new LogicException('The handshake has already started.');
    119                 }
    120
+   121   603x          $this->expected = [HandshakeType::ServerHello];
    122
+   123   603x          return $this->hello(null);
    124             }
    125
    126             /** @return list<Completed|SecretsReady|Send> */
+   127   555x      public function receive(Epoch $epoch, string $bytes): array
    128             {
+   129   555x          if ($this->failure instanceof HandshakeFailure) {
+   130     1x              throw $this->failure;
    131                 }
    132
    133                 try {
+   134   555x              return $this->consume($epoch, $bytes);
+   135    57x          } catch (HandshakeFailure $failure) {
+   136    57x              throw $this->failure = $failure;
    137                 }
    138             }
    139
    140             /** @return list<Completed|SecretsReady|Send> */
+   141   555x      private function consume(Epoch $epoch, string $bytes): array
    142             {
+   143   555x          if ($bytes !== '' && self::level($epoch) < self::level($this->epoch)) {
+   144     4x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent bytes at the %s level after the handshake moved to the %s level', $epoch->name, $this->epoch->name));
    145                 }
    146
+   147   555x          $buffer = ($this->buffers[$epoch->name] ?? '') . $bytes;
+   148   555x          $messages = Messages::split($buffer);
+   149   554x          $this->buffers[$epoch->name] = $buffer;
+   150   554x          $events = [];
    151
+   152   554x          foreach ($messages as [$type, $body]) {
+   153   554x              $events = [...$events, ...$this->handle($epoch, $type, $body)];
    154                 }
    155
+   156   546x          if ($buffer !== '' && self::level($epoch) < self::level($this->epoch)) {
+   157     3x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server left %d %s unread at the %s level after the handshake moved to the %s level', \strlen($buffer), \strlen($buffer) === 1 ? 'byte' : 'bytes', $epoch->name, $this->epoch->name));
    158                 }
    159
+   160   544x          return $events;
    161             }
    162
+   163   555x      private static function level(Epoch $epoch): int
    164             {
    165                 return match ($epoch) {
+   166   555x              Epoch::Initial => 0,
+   167   540x              Epoch::Handshake => 1,
+   168   555x              Epoch::Application => 2,
    169                 };
    170             }
    171
    172             /** @return list<Completed|SecretsReady|Send> */
+   173   554x      private function handle(Epoch $epoch, HandshakeType $type, string $body): array
    174             {
+   175   554x          if ($epoch !== $this->epoch || !\in_array($type, $this->expected, true)) {
+   176    12x              $expected = $this->expected === [] ? 'nothing' : implode(' or ', array_map(static fn(HandshakeType $type): string => $type->name, $this->expected));
    177
+   178    12x              throw new HandshakeFailure(Alert::UnexpectedMessage, \sprintf('the server sent %s at the %s level, where the client expects %s at the %s level', $type->name, $epoch->name, $expected, $this->epoch->name));
    179                 }
    180
+   181   550x          $message = Encoder::message($type, $body);
    182
    183                 return match ($type) {
+   184   550x              HandshakeType::ServerHello => $this->serverHello($body, $message),
+   185   528x              HandshakeType::EncryptedExtensions => $this->encryptedExtensions($body, $message),
+   186   521x              HandshakeType::CertificateRequest => $this->certificateRequest($body, $message),
+   187   516x              HandshakeType::Certificate => $this->certificate($body, $message),
+   188   504x              HandshakeType::CertificateVerify => $this->certificateVerify($body, $message),
+   189   503x              HandshakeType::Finished => $this->finished($body, $message),
+   190   546x              default => self::ticket($body),
    191                 };
    192             }
    193
    194             /** @return list<SecretsReady|Send> */
+   195   550x      private function serverHello(string $body, string $message): array
    196             {
+   197   550x          $hello = ServerHello::parse($body, $this->suites);
    198
+   199   549x          if ($hello->retry) {
+   200     8x              return $this->retry($hello, $message);
    201                 }
    202
+   203   546x          if ($this->retrySuite instanceof CipherSuite && $hello->suite !== $this->retrySuite) {
+   204     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server chose %s in its ServerHello after choosing %s in its HelloRetryRequest', $hello->suite->name, $this->retrySuite->name));
    205                 }
    206
+   207   545x          [$group, $public] = $hello->share ?? [null, ''];
    208
+   209   545x          if ($group !== $this->share->group) {
+   210     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server answered with a key share for %s, but the client sent one only for %s', $group->name ?? 'no group', $this->share->group->name));
    211                 }
    212
+   213   544x          $this->suite = $hello->suite;
+   214   544x          $this->schedule = new KeySchedule($hello->suite);
+   215   544x          $this->transcript .= $message;
+   216   544x          [$this->clientSecret, $this->serverSecret] = $this->schedule->handshakeSecrets($this->share->agree($public), $this->hash());
+   217   544x          $this->epoch = Epoch::Handshake;
+   218   544x          $this->expected = [HandshakeType::EncryptedExtensions];
    219
+   220   544x          $this->log('CLIENT_HANDSHAKE_TRAFFIC_SECRET', $this->clientSecret);
+   221   544x          $this->log('SERVER_HANDSHAKE_TRAFFIC_SECRET', $this->serverSecret);
    222
+   223   544x          return [new SecretsReady(Epoch::Handshake, $hello->suite, $this->clientSecret, $this->serverSecret)];
    224             }
    225
    226             /** @return list<Send> */
+   227     8x      private function retry(ServerHello $retry, string $message): array
    228             {
+   229     8x          if ($this->retrySuite instanceof CipherSuite) {
+   230     1x              throw new HandshakeFailure(Alert::UnexpectedMessage, 'the server sent a second HelloRetryRequest; TLS 1.3 allows one per handshake');
    231                 }
    232
+   233     8x          $group = $retry->selectedGroup;
    234
+   235     8x          if ($group === $this->share->group) {
+   236     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client already sent one', $group->name));
    237                 }
    238
+   239     7x          if ($group instanceof NamedGroup && !\in_array($group, $this->groups, true)) {
+   240     1x              throw new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server asked for a key share for %s in its HelloRetryRequest, but the client did not offer that group', $group->name));
    241                 }
    242
+   243     6x          $this->retrySuite = $retry->suite;
+   244     6x          $this->transcript = Encoder::message(HandshakeType::MessageHash, hash($retry->suite->hash(), $this->transcript, true)) . $message;
    245
+   246     6x          if ($group instanceof NamedGroup) {
+   247     5x              $this->share = ($this->keyShare)($group);
    248                 }
    249
+   250     6x          return [new Send(Epoch::Initial, $this->hello($retry->cookie))];
    251             }
    252
    253             /** @return list<never> */
+   254   528x      private function encryptedExtensions(string $body, string $message): array
    255             {
+   256   528x          $extensions = EncryptedExtensions::parse($body, $this->alpn, ClientHello::namesServer($this->sni));
+   257   521x          $this->protocol = $extensions->alpn;
+   258   521x          $this->peerParameters = $extensions->transportParameters;
+   259   521x          $this->transcript .= $message;
+   260   521x          $this->expected = [HandshakeType::CertificateRequest, HandshakeType::Certificate];
    261
+   262   521x          return [];
    263             }
    264
    265             /** @return list<never> */
+   266     8x      private function certificateRequest(string $body, string $message): array
    267             {
+   268     8x          CertificateRequest::parse($body);
+   269     3x          $this->certificateRequested = true;
+   270     3x          $this->transcript .= $message;
+   271     3x          $this->expected = [HandshakeType::Certificate];
    272
+   273     3x          return [];
    274             }
    275
    276             /** @return list<never> */
+   277   516x      private function certificate(string $body, string $message): array
    278             {
+   279   516x          $chain = Certificate::parse($body);
+   280   516x          $this->validator->validate($chain, $this->serverName);
+   281   504x          $this->leaf = $chain[0];
+   282   504x          $this->transcript .= $message;
+   283   504x          $this->expected = [HandshakeType::CertificateVerify];
    284
+   285   504x          return [];
    286             }
    287
    288             /** @return list<never> */
+   289   504x      private function certificateVerify(string $body, string $message): array
    290             {
+   291   504x          [$scheme, $signature] = CertificateVerify::parse($body, $this->schemes);
+   292   504x          SignatureVerifier::verify($scheme, $this->leaf, $this->hash(), $signature);
+   293   503x          $this->transcript .= $message;
+   294   503x          $this->expected = [HandshakeType::Finished];
    295
+   296   503x          return [];
    297             }
    298
    299             /** @return list<Completed|SecretsReady|Send> */
+   300   503x      private function finished(string $body, string $message): array
    301             {
+   302   503x          if (!hash_equals($this->schedule->finished($this->serverSecret, $this->hash()), $body)) {
+   303     1x              throw new HandshakeFailure(Alert::DecryptError, 'the server Finished message does not match the handshake transcript');
    304                 }
    305
+   306   502x          $this->transcript .= $message;
+   307   502x          [$client, $server] = $this->schedule->applicationSecrets($this->hash());
+   308   502x          $flight = $this->certificateRequested ? Encoder::message(HandshakeType::Certificate, Encoder::vector(1, '') . Encoder::vector(3, '')) : '';
+   309   502x          $this->transcript .= $flight;
+   310   502x          $flight .= Encoder::message(HandshakeType::Finished, $this->schedule->finished($this->clientSecret, $this->hash()));
+   311   502x          $this->epoch = Epoch::Application;
+   312   502x          $this->expected = [HandshakeType::NewSessionTicket];
    313
+   314   502x          $this->log('CLIENT_TRAFFIC_SECRET_0', $client);
+   315   502x          $this->log('SERVER_TRAFFIC_SECRET_0', $server);
    316
+   317   502x          return [
+   318   502x              new SecretsReady(Epoch::Application, $this->suite, $client, $server),
+   319   502x              new Send(Epoch::Handshake, $flight),
+   320   502x              new Completed($this->protocol, $this->peerParameters),
+   321   502x          ];
    322             }
    323
    324             /** @return list<never> */
+   325   425x      private static function ticket(string $body): array
    326             {
+   327   425x          $reader = new Reader($body);
+   328   425x          $reader->bytes(8);
+   329   424x          $reader->vector8();
    330
+   331   424x          if ($reader->vector16() === '') {
+   332     1x              throw new HandshakeFailure(Alert::DecodeError, 'the server sent a NewSessionTicket with an empty ticket');
    333                 }
    334
+   335   423x          $reader->extensions();
+   336   423x          $reader->end();
    337
+   338   423x          return [];
    339             }
    340
+   341   603x      private function hello(?string $cookie): string
    342             {
+   343   603x          $hello = ClientHello::encode($this->random, $this->sni, $this->suites, $this->groups, [[$this->share->group, $this->share->public]], $this->schemes, $this->alpn, $this->transportParameters, $cookie);
+   344   603x          $this->transcript .= $hello;
    345
+   346   603x          return $hello;
    347             }
    348
+   349   544x      private function hash(): string
    350             {
+   351   544x          return hash($this->suite->hash(), $this->transcript, true);
    352             }
    353
+   354   544x      private function log(string $label, string $secret): void
    355             {
+   356   544x          if ($this->keyLog instanceof Closure) {
+   357     3x              ($this->keyLog)($label . ' ' . bin2hex($this->random) . ' ' . bin2hex($secret) . "\n");
    358                 }
    359             }
    360         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
