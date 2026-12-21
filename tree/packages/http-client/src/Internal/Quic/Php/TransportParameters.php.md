[psr-components/psr-components](../../../../../../../README.md) / [packages](../../../../../README.md) / [http-client](../../../../README.md) / [src](../../../README.md) / [Internal](../../README.md) / [Quic](../README.md) / [Php](README.md) / `TransportParameters.php`

# `packages/http-client/src/Internal/Quic/Php/TransportParameters.php`

**100.0%** of lines covered: 143 of 143.

[View on GitHub](https://github.com/psr-components/psr-components/blob/999cced9e4574403523e93006c90cf758bb79ce6/packages/http-client/src/Internal/Quic/Php/TransportParameters.php) at `999cced`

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
      7         /**
      8          * @internal
      9          */
     10         final readonly class TransportParameters
     11         {
     12             private const int MAX_STREAMS = 1 << 60;
     13
+    14   204x      public function __construct(
     15                 public ?string $originalDestinationConnectionId = null,
     16                 public int $maxIdleTimeout = 0,
     17                 public ?string $statelessResetToken = null,
     18                 public int $maxUdpPayloadSize = 65_527,
     19                 public int $initialMaxData = 0,
     20                 public int $initialMaxStreamDataBidiLocal = 0,
     21                 public int $initialMaxStreamDataBidiRemote = 0,
     22                 public int $initialMaxStreamDataUni = 0,
     23                 public int $initialMaxStreamsBidi = 0,
     24                 public int $initialMaxStreamsUni = 0,
     25                 public int $ackDelayExponent = 3,
     26                 public int $maxAckDelay = 25,
     27                 public bool $disableActiveMigration = false,
     28                 public ?string $preferredAddress = null,
     29                 public int $activeConnectionIdLimit = 2,
     30                 public ?string $initialSourceConnectionId = null,
     31                 public ?string $retrySourceConnectionId = null,
+    32   204x      ) {}
     33
+    34   170x      public static function client(string $sourceConnectionId): self
     35             {
+    36   170x          return new self(
+    37   170x              maxIdleTimeout: 30_000,
+    38   170x              initialMaxData: 16_777_216,
+    39   170x              initialMaxStreamDataBidiLocal: 4_194_304,
+    40   170x              initialMaxStreamDataBidiRemote: 0,
+    41   170x              initialMaxStreamDataUni: 1_048_576,
+    42   170x              initialMaxStreamsBidi: 0,
+    43   170x              initialMaxStreamsUni: 16,
+    44   170x              ackDelayExponent: 3,
+    45   170x              maxAckDelay: 25,
+    46   170x              activeConnectionIdLimit: 4,
+    47   170x              initialSourceConnectionId: $sourceConnectionId,
+    48   170x          );
     49             }
     50
+    51   189x      public static function parseFromServer(string $bytes): self
     52             {
+    53   189x          $buffer = new Buffer($bytes, TransportError::TransportParameterError);
+    54   189x          $originalDestinationConnectionId = null;
+    55   189x          $maxIdleTimeout = 0;
+    56   189x          $statelessResetToken = null;
+    57   189x          $maxUdpPayloadSize = 65_527;
+    58   189x          $initialMaxData = 0;
+    59   189x          $initialMaxStreamDataBidiLocal = 0;
+    60   189x          $initialMaxStreamDataBidiRemote = 0;
+    61   189x          $initialMaxStreamDataUni = 0;
+    62   189x          $initialMaxStreamsBidi = 0;
+    63   189x          $initialMaxStreamsUni = 0;
+    64   189x          $ackDelayExponent = 3;
+    65   189x          $maxAckDelay = 25;
+    66   189x          $disableActiveMigration = false;
+    67   189x          $preferredAddress = null;
+    68   189x          $activeConnectionIdLimit = 2;
+    69   189x          $initialSourceConnectionId = null;
+    70   189x          $retrySourceConnectionId = null;
+    71   189x          $seen = [];
     72
+    73   189x          while (!$buffer->done()) {
+    74   188x              $id = $buffer->varint();
+    75   188x              $value = $buffer->bytes($buffer->varint());
     76
+    77   186x              if (isset($seen[$id])) {
+    78     4x                  throw self::invalid(sprintf('Transport parameter 0x%x appears twice; close the connection.', $id));
     79                     }
     80
+    81   186x              $seen[$id] = true;
     82
     83                     switch ($id) {
+    84   186x                  case 0x00:
+    85   153x                      $originalDestinationConnectionId = self::connectionId($id, $value);
     86
+    87   152x                      break;
     88
+    89   183x                  case 0x01:
+    90   152x                      $maxIdleTimeout = self::integer($id, $value);
     91
+    92   152x                      break;
     93
+    94   183x                  case 0x02:
+    95   147x                      if (strlen($value) !== 16) {
+    96     4x                          throw self::invalid(sprintf('stateless_reset_token is %d bytes, not 16; close the connection.', strlen($value)));
     97                             }
     98
+    99   145x                      $statelessResetToken = $value;
    100
+   101   145x                      break;
    102
+   103   181x                  case 0x03:
+   104     6x                      $maxUdpPayloadSize = self::bounded($id, $value, 1_200, Wire::MAX_VARINT, 'max_udp_payload_size');
    105
+   106     5x                      break;
    107
+   108   179x                  case 0x04:
+   109   157x                      $initialMaxData = self::integer($id, $value);
    110
+   111   155x                      break;
    112
+   113   176x                  case 0x05:
+   114   153x                      $initialMaxStreamDataBidiLocal = self::integer($id, $value);
    115
+   116   153x                      break;
    117
+   118   176x                  case 0x06:
+   119   145x                      $initialMaxStreamDataBidiRemote = self::integer($id, $value);
    120
+   121   145x                      break;
    122
+   123   176x                  case 0x07:
+   124   153x                      $initialMaxStreamDataUni = self::integer($id, $value);
    125
+   126   153x                      break;
    127
+   128   176x                  case 0x08:
+   129   147x                      $initialMaxStreamsBidi = self::bounded($id, $value, 0, self::MAX_STREAMS, 'initial_max_streams_bidi');
    130
+   131   146x                      break;
    132
+   133   174x                  case 0x09:
+   134   155x                      $initialMaxStreamsUni = self::bounded($id, $value, 0, self::MAX_STREAMS, 'initial_max_streams_uni');
    135
+   136   154x                      break;
    137
+   138   172x                  case 0x0a:
+   139     6x                      $ackDelayExponent = self::bounded($id, $value, 0, 20, 'ack_delay_exponent');
    140
+   141     5x                      break;
    142
+   143   170x                  case 0x0b:
+   144   147x                      $maxAckDelay = self::bounded($id, $value, 0, 16_383, 'max_ack_delay');
    145
+   146   146x                      break;
    147
+   148   168x                  case 0x0c:
+   149     5x                      if ($value !== '') {
+   150     3x                          throw self::invalid('disable_active_migration carries a value; close the connection.');
    151                             }
    152
+   153     4x                      $disableActiveMigration = true;
    154
+   155     4x                      break;
    156
+   157   167x                  case 0x0d:
+   158     5x                      $preferredAddress = $value;
    159
+   160     5x                      break;
    161
+   162   167x                  case 0x0e:
+   163   155x                      $activeConnectionIdLimit = self::bounded($id, $value, 2, Wire::MAX_VARINT, 'active_connection_id_limit');
    164
+   165   154x                      break;
    166
+   167   165x                  case 0x0f:
+   168   162x                      $initialSourceConnectionId = self::connectionId($id, $value);
    169
+   170   161x                      break;
    171
+   172    15x                  case 0x10:
+   173    13x                      $retrySourceConnectionId = self::connectionId($id, $value);
    174
+   175    12x                      break;
    176
    177                         default:
+   178     4x                      break;
    179                     }
    180                 }
    181
+   182   171x          return new self(originalDestinationConnectionId: $originalDestinationConnectionId, maxIdleTimeout: $maxIdleTimeout, statelessResetToken: $statelessResetToken, maxUdpPayloadSize: $maxUdpPayloadSize, initialMaxData: $initialMaxData, initialMaxStreamDataBidiLocal: $initialMaxStreamDataBidiLocal, initialMaxStreamDataBidiRemote: $initialMaxStreamDataBidiRemote, initialMaxStreamDataUni: $initialMaxStreamDataUni, initialMaxStreamsBidi: $initialMaxStreamsBidi, initialMaxStreamsUni: $initialMaxStreamsUni, ackDelayExponent: $ackDelayExponent, maxAckDelay: $maxAckDelay, disableActiveMigration: $disableActiveMigration, preferredAddress: $preferredAddress, activeConnectionIdLimit: $activeConnectionIdLimit, initialSourceConnectionId: $initialSourceConnectionId, retrySourceConnectionId: $retrySourceConnectionId);
    183             }
    184
+   185   159x      public function encode(): string
    186             {
+   187   159x          $defaults = new self();
+   188   159x          $out = '';
    189
+   190   159x          if ($this->originalDestinationConnectionId !== null) {
+   191   150x              $out .= self::entry(0x00, $this->originalDestinationConnectionId);
    192                 }
    193
+   194   159x          $out .= self::integerEntry(0x01, $this->maxIdleTimeout, $defaults->maxIdleTimeout);
    195
+   196   159x          if ($this->statelessResetToken !== null) {
+   197   151x              $out .= self::entry(0x02, $this->statelessResetToken);
    198                 }
    199
+   200   159x          $out .= self::integerEntry(0x03, $this->maxUdpPayloadSize, $defaults->maxUdpPayloadSize);
+   201   159x          $out .= self::integerEntry(0x04, $this->initialMaxData, $defaults->initialMaxData);
+   202   159x          $out .= self::integerEntry(0x05, $this->initialMaxStreamDataBidiLocal, $defaults->initialMaxStreamDataBidiLocal);
+   203   159x          $out .= self::integerEntry(0x06, $this->initialMaxStreamDataBidiRemote, $defaults->initialMaxStreamDataBidiRemote);
+   204   159x          $out .= self::integerEntry(0x07, $this->initialMaxStreamDataUni, $defaults->initialMaxStreamDataUni);
+   205   159x          $out .= self::integerEntry(0x08, $this->initialMaxStreamsBidi, $defaults->initialMaxStreamsBidi);
+   206   159x          $out .= self::integerEntry(0x09, $this->initialMaxStreamsUni, $defaults->initialMaxStreamsUni);
+   207   159x          $out .= self::integerEntry(0x0a, $this->ackDelayExponent, $defaults->ackDelayExponent);
+   208   159x          $out .= self::integerEntry(0x0b, $this->maxAckDelay, $defaults->maxAckDelay);
    209
+   210   159x          if ($this->disableActiveMigration) {
+   211     3x              $out .= self::entry(0x0c, '');
    212                 }
    213
+   214   159x          if ($this->preferredAddress !== null) {
+   215     3x              $out .= self::entry(0x0d, $this->preferredAddress);
    216                 }
    217
+   218   159x          $out .= self::integerEntry(0x0e, $this->activeConnectionIdLimit, $defaults->activeConnectionIdLimit);
    219
+   220   159x          if ($this->initialSourceConnectionId !== null) {
+   221   159x              $out .= self::entry(0x0f, $this->initialSourceConnectionId);
    222                 }
    223
+   224   159x          if ($this->retrySourceConnectionId !== null) {
+   225     8x              $out .= self::entry(0x10, $this->retrySourceConnectionId);
    226                 }
    227
+   228   159x          return $out;
    229             }
    230
+   231   149x      public function validateServer(string $originalDcid, string $serverScid, ?string $retryScid): void
    232             {
+   233   149x          if ($this->originalDestinationConnectionId !== $originalDcid) {
+   234     4x              throw self::invalid("The server's original_destination_connection_id is missing or differs from the destination connection ID of our first Initial; close the connection.");
    235                 }
    236
+   237   145x          if ($this->initialSourceConnectionId !== $serverScid) {
+   238     3x              throw self::invalid("The server's initial_source_connection_id is missing or differs from the source connection ID of its first Initial; close the connection.");
    239                 }
    240
+   241   142x          if ($this->retrySourceConnectionId !== $retryScid) {
+   242     6x              throw self::invalid("The server's retry_source_connection_id is missing, unexpected or differs from the source connection ID of its Retry; close the connection.");
    243                 }
    244             }
    245
+   246   159x      private static function entry(int $id, string $value): string
    247             {
+   248   159x          return Wire::varint($id) . Wire::vector($value);
    249             }
    250
+   251   159x      private static function integerEntry(int $id, int $value, int $default): string
    252             {
+   253   159x          return $value === $default ? '' : self::entry($id, Wire::varint($value));
    254             }
    255
+   256   169x      private static function integer(int $id, string $value): int
    257             {
+   258   169x          $buffer = new Buffer($value, TransportError::TransportParameterError);
+   259   169x          $number = $buffer->varint();
    260
+   261   168x          if (!$buffer->done()) {
+   262     1x              throw self::invalid(sprintf('Transport parameter 0x%x has bytes after its integer; close the connection.', $id));
    263                 }
    264
+   265   167x          return $number;
    266             }
    267
+   268   165x      private static function bounded(int $id, string $value, int $min, int $max, string $name): int
    269             {
+   270   165x          $number = self::integer($id, $value);
    271
+   272   165x          if ($number < $min || $number > $max) {
+   273     6x              throw self::invalid(sprintf('%s is %d, outside %d to %d; close the connection.', $name, $number, $min, $max));
    274                 }
    275
+   276   159x          return $number;
    277             }
    278
+   279   166x      private static function connectionId(int $id, string $value): string
    280             {
+   281   166x          if (strlen($value) > 20) {
+   282     3x              throw self::invalid(sprintf('Transport parameter 0x%x is a %d-byte connection ID, over 20; close the connection.', $id, strlen($value)));
    283                 }
    284
+   285   163x          return $value;
    286             }
    287
+   288    30x      private static function invalid(string $reason): ProtocolError
    289             {
+   290    30x          return new ProtocolError(TransportError::TransportParameterError, $reason);
    291             }
    292         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
