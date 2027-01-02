[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `TransportParameters.php`

# `packages/http-client/src/Internal/Quic/Php/TransportParameters.php`

**100.0%** of lines covered: 143 of 143.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/http-client/src/Internal/Quic/Php/TransportParameters.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-21 | added | 100.0% | [#55 feat\(http-client\): QUIC v1 transport in PHP for HTTP/3](https://github.com/psr-components/psr-components/pull/55) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal\Quic\Php;
      6
      7         use PsrComponents\Http\Client\Internal\Quic\VarInt;
      8
      9         /**
     10          * @internal
     11          */
     12         final readonly class TransportParameters
     13         {
     14             private const int MAX_STREAMS = 1 << 60;
     15
+    16   779x      public function __construct(
     17                 public ?string $originalDestinationConnectionId = null,
     18                 public int $maxIdleTimeout = 0,
     19                 public ?string $statelessResetToken = null,
     20                 public int $maxUdpPayloadSize = 65_527,
     21                 public int $initialMaxData = 0,
     22                 public int $initialMaxStreamDataBidiLocal = 0,
     23                 public int $initialMaxStreamDataBidiRemote = 0,
     24                 public int $initialMaxStreamDataUni = 0,
     25                 public int $initialMaxStreamsBidi = 0,
     26                 public int $initialMaxStreamsUni = 0,
     27                 public int $ackDelayExponent = 3,
     28                 public int $maxAckDelay = 25,
     29                 public bool $disableActiveMigration = false,
     30                 public ?string $preferredAddress = null,
     31                 public int $activeConnectionIdLimit = 2,
     32                 public ?string $initialSourceConnectionId = null,
     33                 public ?string $retrySourceConnectionId = null,
+    34   779x      ) {}
     35
+    36   744x      public static function client(string $sourceConnectionId): self
     37             {
+    38   744x          return new self(
+    39   744x              maxIdleTimeout: 30_000,
+    40   744x              initialMaxData: 16_777_216,
+    41   744x              initialMaxStreamDataBidiLocal: 4_194_304,
+    42   744x              initialMaxStreamDataBidiRemote: 0,
+    43   744x              initialMaxStreamDataUni: 1_048_576,
+    44   744x              initialMaxStreamsBidi: 0,
+    45   744x              initialMaxStreamsUni: 16,
+    46   744x              ackDelayExponent: 3,
+    47   744x              maxAckDelay: 25,
+    48   744x              activeConnectionIdLimit: 4,
+    49   744x              initialSourceConnectionId: $sourceConnectionId,
+    50   744x          );
     51             }
     52
+    53   629x      public static function parseFromServer(string $bytes): self
     54             {
+    55   629x          $buffer = new Buffer($bytes, TransportError::TransportParameterError);
+    56   629x          $originalDestinationConnectionId = null;
+    57   629x          $maxIdleTimeout = 0;
+    58   629x          $statelessResetToken = null;
+    59   629x          $maxUdpPayloadSize = 65_527;
+    60   629x          $initialMaxData = 0;
+    61   629x          $initialMaxStreamDataBidiLocal = 0;
+    62   629x          $initialMaxStreamDataBidiRemote = 0;
+    63   629x          $initialMaxStreamDataUni = 0;
+    64   629x          $initialMaxStreamsBidi = 0;
+    65   629x          $initialMaxStreamsUni = 0;
+    66   629x          $ackDelayExponent = 3;
+    67   629x          $maxAckDelay = 25;
+    68   629x          $disableActiveMigration = false;
+    69   629x          $preferredAddress = null;
+    70   629x          $activeConnectionIdLimit = 2;
+    71   629x          $initialSourceConnectionId = null;
+    72   629x          $retrySourceConnectionId = null;
+    73   629x          $seen = [];
     74
+    75   629x          while (!$buffer->done()) {
+    76   628x              $id = $buffer->varint();
+    77   628x              $value = $buffer->bytes($buffer->varint());
     78
+    79   626x              if (isset($seen[$id])) {
+    80     4x                  throw self::invalid(sprintf('Transport parameter 0x%x appears twice; close the connection.', $id));
     81                     }
     82
+    83   626x              $seen[$id] = true;
     84
     85                     switch ($id) {
+    86   626x                  case 0x00:
+    87   570x                      $originalDestinationConnectionId = self::connectionId($id, $value);
     88
+    89   569x                      break;
     90
+    91   623x                  case 0x01:
+    92   592x                      $maxIdleTimeout = self::integer($id, $value);
     93
+    94   592x                      break;
     95
+    96   623x                  case 0x02:
+    97   564x                      if (strlen($value) !== 16) {
+    98     4x                          throw self::invalid(sprintf('stateless_reset_token is %d bytes, not 16; close the connection.', strlen($value)));
     99                             }
    100
+   101   562x                      $statelessResetToken = $value;
    102
+   103   562x                      break;
    104
+   105   621x                  case 0x03:
+   106     6x                      $maxUdpPayloadSize = self::bounded($id, $value, 1_200, VarInt::MAX, 'max_udp_payload_size');
    107
+   108     5x                      break;
    109
+   110   619x                  case 0x04:
+   111   597x                      $initialMaxData = self::integer($id, $value);
    112
+   113   595x                      break;
    114
+   115   616x                  case 0x05:
+   116   593x                      $initialMaxStreamDataBidiLocal = self::integer($id, $value);
    117
+   118   593x                      break;
    119
+   120   616x                  case 0x06:
+   121   562x                      $initialMaxStreamDataBidiRemote = self::integer($id, $value);
    122
+   123   562x                      break;
    124
+   125   616x                  case 0x07:
+   126   593x                      $initialMaxStreamDataUni = self::integer($id, $value);
    127
+   128   593x                      break;
    129
+   130   616x                  case 0x08:
+   131   564x                      $initialMaxStreamsBidi = self::bounded($id, $value, 0, self::MAX_STREAMS, 'initial_max_streams_bidi');
    132
+   133   563x                      break;
    134
+   135   614x                  case 0x09:
+   136   595x                      $initialMaxStreamsUni = self::bounded($id, $value, 0, self::MAX_STREAMS, 'initial_max_streams_uni');
    137
+   138   594x                      break;
    139
+   140   612x                  case 0x0a:
+   141     6x                      $ackDelayExponent = self::bounded($id, $value, 0, 20, 'ack_delay_exponent');
    142
+   143     5x                      break;
    144
+   145   610x                  case 0x0b:
+   146   564x                      $maxAckDelay = self::bounded($id, $value, 0, 16_383, 'max_ack_delay');
    147
+   148   563x                      break;
    149
+   150   608x                  case 0x0c:
+   151     5x                      if ($value !== '') {
+   152     3x                          throw self::invalid('disable_active_migration carries a value; close the connection.');
    153                             }
    154
+   155     4x                      $disableActiveMigration = true;
    156
+   157     4x                      break;
    158
+   159   607x                  case 0x0d:
+   160     5x                      $preferredAddress = $value;
    161
+   162     5x                      break;
    163
+   164   607x                  case 0x0e:
+   165   267x                      $activeConnectionIdLimit = self::bounded($id, $value, 2, VarInt::MAX, 'active_connection_id_limit');
    166
+   167   266x                      break;
    168
+   169   605x                  case 0x0f:
+   170   602x                      $initialSourceConnectionId = self::connectionId($id, $value);
    171
+   172   601x                      break;
    173
+   174    15x                  case 0x10:
+   175    13x                      $retrySourceConnectionId = self::connectionId($id, $value);
    176
+   177    12x                      break;
    178
    179                         default:
+   180     4x                      break;
    181                     }
    182                 }
    183
+   184   611x          return new self(originalDestinationConnectionId: $originalDestinationConnectionId, maxIdleTimeout: $maxIdleTimeout, statelessResetToken: $statelessResetToken, maxUdpPayloadSize: $maxUdpPayloadSize, initialMaxData: $initialMaxData, initialMaxStreamDataBidiLocal: $initialMaxStreamDataBidiLocal, initialMaxStreamDataBidiRemote: $initialMaxStreamDataBidiRemote, initialMaxStreamDataUni: $initialMaxStreamDataUni, initialMaxStreamsBidi: $initialMaxStreamsBidi, initialMaxStreamsUni: $initialMaxStreamsUni, ackDelayExponent: $ackDelayExponent, maxAckDelay: $maxAckDelay, disableActiveMigration: $disableActiveMigration, preferredAddress: $preferredAddress, activeConnectionIdLimit: $activeConnectionIdLimit, initialSourceConnectionId: $initialSourceConnectionId, retrySourceConnectionId: $retrySourceConnectionId);
    185             }
    186
+   187   661x      public function encode(): string
    188             {
+   189   661x          $defaults = new self();
+   190   661x          $out = '';
    191
+   192   661x          if ($this->originalDestinationConnectionId !== null) {
+   193   262x              $out .= self::entry(0x00, $this->originalDestinationConnectionId);
    194                 }
    195
+   196   661x          $out .= self::integerEntry(0x01, $this->maxIdleTimeout, $defaults->maxIdleTimeout);
    197
+   198   661x          if ($this->statelessResetToken !== null) {
+   199   263x              $out .= self::entry(0x02, $this->statelessResetToken);
    200                 }
    201
+   202   661x          $out .= self::integerEntry(0x03, $this->maxUdpPayloadSize, $defaults->maxUdpPayloadSize);
+   203   661x          $out .= self::integerEntry(0x04, $this->initialMaxData, $defaults->initialMaxData);
+   204   661x          $out .= self::integerEntry(0x05, $this->initialMaxStreamDataBidiLocal, $defaults->initialMaxStreamDataBidiLocal);
+   205   661x          $out .= self::integerEntry(0x06, $this->initialMaxStreamDataBidiRemote, $defaults->initialMaxStreamDataBidiRemote);
+   206   661x          $out .= self::integerEntry(0x07, $this->initialMaxStreamDataUni, $defaults->initialMaxStreamDataUni);
+   207   661x          $out .= self::integerEntry(0x08, $this->initialMaxStreamsBidi, $defaults->initialMaxStreamsBidi);
+   208   661x          $out .= self::integerEntry(0x09, $this->initialMaxStreamsUni, $defaults->initialMaxStreamsUni);
+   209   661x          $out .= self::integerEntry(0x0a, $this->ackDelayExponent, $defaults->ackDelayExponent);
+   210   661x          $out .= self::integerEntry(0x0b, $this->maxAckDelay, $defaults->maxAckDelay);
    211
+   212   661x          if ($this->disableActiveMigration) {
+   213     3x              $out .= self::entry(0x0c, '');
    214                 }
    215
+   216   661x          if ($this->preferredAddress !== null) {
+   217     3x              $out .= self::entry(0x0d, $this->preferredAddress);
    218                 }
    219
+   220   661x          $out .= self::integerEntry(0x0e, $this->activeConnectionIdLimit, $defaults->activeConnectionIdLimit);
    221
+   222   661x          if ($this->initialSourceConnectionId !== null) {
+   223   661x              $out .= self::entry(0x0f, $this->initialSourceConnectionId);
    224                 }
    225
+   226   661x          if ($this->retrySourceConnectionId !== null) {
+   227     8x              $out .= self::entry(0x10, $this->retrySourceConnectionId);
    228                 }
    229
+   230   661x          return $out;
    231             }
    232
+   233   566x      public function validateServer(string $originalDcid, string $serverScid, ?string $retryScid): void
    234             {
+   235   566x          if ($this->originalDestinationConnectionId !== $originalDcid) {
+   236     4x              throw self::invalid("The server's original_destination_connection_id is missing or differs from the destination connection ID of our first Initial; close the connection.");
    237                 }
    238
+   239   562x          if ($this->initialSourceConnectionId !== $serverScid) {
+   240     3x              throw self::invalid("The server's initial_source_connection_id is missing or differs from the source connection ID of its first Initial; close the connection.");
    241                 }
    242
+   243   559x          if ($this->retrySourceConnectionId !== $retryScid) {
+   244     6x              throw self::invalid("The server's retry_source_connection_id is missing, unexpected or differs from the source connection ID of its Retry; close the connection.");
    245                 }
    246             }
    247
+   248   661x      private static function entry(int $id, string $value): string
    249             {
+   250   661x          return VarInt::encode($id) . Wire::vector($value);
    251             }
    252
+   253   661x      private static function integerEntry(int $id, int $value, int $default): string
    254             {
+   255   661x          return $value === $default ? '' : self::entry($id, VarInt::encode($value));
    256             }
    257
+   258   609x      private static function integer(int $id, string $value): int
    259             {
+   260   609x          $buffer = new Buffer($value, TransportError::TransportParameterError);
+   261   609x          $number = $buffer->varint();
    262
+   263   608x          if (!$buffer->done()) {
+   264     1x              throw self::invalid(sprintf('Transport parameter 0x%x has bytes after its integer; close the connection.', $id));
    265                 }
    266
+   267   607x          return $number;
    268             }
    269
+   270   605x      private static function bounded(int $id, string $value, int $min, int $max, string $name): int
    271             {
+   272   605x          $number = self::integer($id, $value);
    273
+   274   605x          if ($number < $min || $number > $max) {
+   275     6x              throw self::invalid(sprintf('%s is %d, outside %d to %d; close the connection.', $name, $number, $min, $max));
    276                 }
    277
+   278   599x          return $number;
    279             }
    280
+   281   606x      private static function connectionId(int $id, string $value): string
    282             {
+   283   606x          if (strlen($value) > 20) {
+   284     3x              throw self::invalid(sprintf('Transport parameter 0x%x is a %d-byte connection ID, over 20; close the connection.', $id, strlen($value)));
    285                 }
    286
+   287   603x          return $value;
    288             }
    289
+   290    30x      private static function invalid(string $reason): ProtocolError
    291             {
+   292    30x          return new ProtocolError(TransportError::TransportParameterError, $reason);
    293             }
    294         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
