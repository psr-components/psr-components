[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [dns](../../README.md) / [src](../README.md) / [Internal](README.md) / `Records.php`

# `packages/dns/src/Internal/Records.php`

**100.0%** of lines covered: 154 of 154.

[View on GitHub](https://github.com/psr-components/psr-components/blob/7d2aeea9d0415740082729ba6f8c8c3a41329ea3/packages/dns/src/Internal/Records.php) at `7d2aeea`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-30 | added | 100.0% | [#107 feat\(dns\): add a non-blocking resolver package](https://github.com/psr-components/psr-components/pull/107) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Dns\Internal;
      6
      7         use PsrComponents\Dns\Record\A;
      8         use PsrComponents\Dns\Record\Aaaa;
      9         use PsrComponents\Dns\Record\Caa;
     10         use PsrComponents\Dns\Record\Cname;
     11         use PsrComponents\Dns\Record\Dname;
     12         use PsrComponents\Dns\Record\Mx;
     13         use PsrComponents\Dns\Record\Naptr;
     14         use PsrComponents\Dns\Record\Ns;
     15         use PsrComponents\Dns\Record\Ptr;
     16         use PsrComponents\Dns\Record\Raw;
     17         use PsrComponents\Dns\Record\Soa;
     18         use PsrComponents\Dns\Record\Srv;
     19         use PsrComponents\Dns\Record\Sshfp;
     20         use PsrComponents\Dns\Record\Svcb;
     21         use PsrComponents\Dns\Record\Tlsa;
     22         use PsrComponents\Dns\Record\Txt;
     23         use PsrComponents\Dns\RecordInterface;
     24
     25         /** @internal */
     26         final class Records
     27         {
+    28   396x      public static function from(string $name, int $type, int $ttl, string $rdata): RecordInterface
     29             {
+    30   396x          $record = self::at($name, $type, $ttl, $rdata, 0, \strlen($rdata));
     31
+    32   307x          if ($record->data !== $rdata) {
+    33     6x              throw new Malformed('a name is compressed in data that stands alone');
     34                 }
     35
+    36   301x          return $record;
     37             }
     38
+    39   570x      public static function at(string $name, int $type, int $ttl, string $message, int $offset, int $length): RecordInterface
     40             {
+    41   570x          return match ($type) {
+    42   316x              1 => $length === 4
+    43   306x                  ? new A($name, 1, $ttl, $data = substr($message, $offset, 4), (string) inet_ntop($data))
+    44   316x                  : throw new Malformed('an A record is not 4 bytes long'),
+    45    10x              2 => new Ns($name, 2, $ttl, ...self::alone($message, $offset, $length, 'an NS')),
+    46    61x              5 => new Cname($name, 5, $ttl, ...self::alone($message, $offset, $length, 'a CNAME')),
+    47    30x              6 => self::soa($name, $ttl, $message, $offset, $length),
+    48    30x              12 => new Ptr($name, 12, $ttl, ...self::alone($message, $offset, $length, 'a PTR')),
+    49    26x              15 => self::mx($name, $ttl, $message, $offset, $length),
+    50    29x              16 => self::txt($name, $ttl, $message, $offset, $length),
+    51    80x              28 => $length === 16
+    52    77x                  ? new Aaaa($name, 28, $ttl, $data = substr($message, $offset, 16), (string) inet_ntop($data))
+    53    80x                  : throw new Malformed('an AAAA record is not 16 bytes long'),
+    54    11x              33 => self::srv($name, $ttl, $message, $offset, $length),
+    55    18x              35 => self::naptr($name, $ttl, $message, $offset, $length),
+    56     8x              39 => new Dname($name, 39, $ttl, ...self::alone($message, $offset, $length, 'a DNAME')),
+    57     8x              44 => $length >= 2
+    58     5x                  ? new Sshfp($name, 44, $ttl, substr($message, $offset, $length), \ord($message[$offset]), \ord($message[$offset + 1]), substr($message, $offset + 2, $length - 2))
+    59     8x                  : throw new Malformed('an SSHFP record is shorter than its two numbers'),
+    60     8x              52 => $length >= 3
+    61     5x                  ? new Tlsa($name, 52, $ttl, substr($message, $offset, $length), \ord($message[$offset]), \ord($message[$offset + 1]), \ord($message[$offset + 2]), substr($message, $offset + 3, $length - 3))
+    62     8x                  : throw new Malformed('a TLSA record is shorter than its three numbers'),
+    63    61x              64 => self::svcb($name, 64, $ttl, $message, $offset, $length, 'an SVCB record'),
+    64    16x              65 => self::svcb($name, 65, $ttl, $message, $offset, $length, 'an HTTPS record'),
+    65    15x              257 => self::caa($name, $ttl, $message, $offset, $length),
+    66   465x              default => new Raw($name, $type, $ttl, substr($message, $offset, $length)),
     67                 };
     68             }
     69
     70             /** @return array{string, string} */
+    71   100x      private static function alone(string $message, int $offset, int $length, string $type): array
     72             {
+    73   100x          [$name, $after] = Names::read($message, $offset);
     74
+    75    92x          if ($after !== $offset + $length) {
+    76     7x              throw new Malformed(\sprintf('the data of %s record is not one name', $type));
     77                 }
     78
+    79    85x          return [Names::wire($name), $name];
     80             }
     81
+    82    30x      private static function soa(string $name, int $ttl, string $message, int $offset, int $length): Soa
     83             {
+    84    30x          [$primary, $after] = Names::read($message, $offset);
+    85    29x          [$mailbox, $after] = Names::read($message, $after);
     86
+    87    28x          if ($after + 20 !== $offset + $length) {
+    88     4x              throw new Malformed('the data of an SOA record is not two names and five numbers');
     89                 }
     90
+    91    24x          return new Soa(
+    92    24x              $name,
+    93    24x              6,
+    94    24x              $ttl,
+    95    24x              Names::wire($primary) . Names::wire($mailbox) . substr($message, $after, 20),
+    96    24x              $primary,
+    97    24x              $mailbox,
+    98    24x              self::long($message, $after),
+    99    24x              self::long($message, $after + 4),
+   100    24x              self::long($message, $after + 8),
+   101    24x              self::long($message, $after + 12),
+   102    24x              self::long($message, $after + 16),
+   103    24x          );
    104             }
    105
+   106    26x      private static function mx(string $name, int $ttl, string $message, int $offset, int $length): Mx
    107             {
+   108    26x          [$exchange, $after] = Names::read($message, $offset + 2);
    109
+   110    22x          if ($after !== $offset + $length) {
+   111     2x              throw new Malformed('the data of an MX record is not a preference and one name');
    112                 }
    113
+   114    20x          return new Mx($name, 15, $ttl, substr($message, $offset, 2) . Names::wire($exchange), self::short($message, $offset), $exchange);
    115             }
    116
+   117    29x      private static function txt(string $name, int $ttl, string $message, int $offset, int $length): Txt
    118             {
+   119    29x          $end = $offset + $length;
+   120    29x          $strings = [];
    121
+   122    29x          for ($at = $offset; $at < $end; $at += 1 + $size) {
+   123    27x              $size = \ord($message[$at]);
    124
+   125    27x              if ($at + 1 + $size > $end) {
+   126     3x                  throw new Malformed('a string of a TXT record runs past its data');
    127                     }
    128
+   129    26x              $strings[] = substr($message, $at + 1, $size);
    130                 }
    131
+   132    26x          if ($strings === []) {
+   133     2x              throw new Malformed('a TXT record has no strings');
    134                 }
    135
+   136    24x          return new Txt($name, 16, $ttl, substr($message, $offset, $length), $strings, implode('', $strings));
    137             }
    138
+   139    11x      private static function srv(string $name, int $ttl, string $message, int $offset, int $length): Srv
    140             {
+   141    11x          [$target, $after] = Names::read($message, $offset + 6);
    142
+   143     8x          if ($after !== $offset + $length) {
+   144     2x              throw new Malformed('the data of an SRV record is not three numbers and one name');
    145                 }
    146
+   147     6x          return new Srv($name, 33, $ttl, substr($message, $offset, 6) . Names::wire($target), self::short($message, $offset), self::short($message, $offset + 2), self::short($message, $offset + 4), $target);
    148             }
    149
+   150    18x      private static function naptr(string $name, int $ttl, string $message, int $offset, int $length): Naptr
    151             {
+   152    18x          $end = $offset + $length;
+   153    18x          $at = $offset + 4;
+   154    18x          $flags = self::string($message, $at, $end);
+   155    14x          $at += 1 + \strlen($flags);
+   156    14x          $services = self::string($message, $at, $end);
+   157    13x          $at += 1 + \strlen($services);
+   158    13x          $regexp = self::string($message, $at, $end);
+   159    11x          $at += 1 + \strlen($regexp);
+   160    11x          [$replacement, $after] = Names::read($message, $at);
    161
+   162     9x          if ($after !== $end) {
+   163     2x              throw new Malformed('the data of a NAPTR record is not two numbers, three strings and one name');
    164                 }
    165
+   166     7x          return new Naptr($name, 35, $ttl, substr($message, $offset, $at - $offset) . Names::wire($replacement), self::short($message, $offset), self::short($message, $offset + 2), $flags, $services, $regexp, $replacement);
    167             }
    168
+   169    15x      private static function caa(string $name, int $ttl, string $message, int $offset, int $length): Caa
    170             {
+   171    15x          $tag = $length < 2 ? 0 : \ord($message[$offset + 1]);
    172
+   173    15x          if ($tag === 0 || 2 + $tag > $length) {
+   174     6x              throw new Malformed('the data of a CAA record is not flags, a tag and a value');
    175                 }
    176
+   177     9x          return new Caa($name, 257, $ttl, substr($message, $offset, $length), (\ord($message[$offset]) & 0x80) !== 0, substr($message, $offset + 2, $tag), substr($message, $offset + 2 + $tag, $length - 2 - $tag));
    178             }
    179
+   180    74x      private static function svcb(string $name, int $type, int $ttl, string $message, int $offset, int $length, string $record): Svcb
    181             {
+   182    74x          $end = $offset + $length;
+   183    74x          [$target, $from] = Names::read($message, $offset + 2);
+   184    70x          $params = [];
+   185    70x          $last = -1;
    186
+   187    70x          if ($from > $end) {
+   188     2x              throw new Malformed(\sprintf('the target of %s runs past its data', $record));
    189                 }
    190
+   191    68x          for ($at = $from; $at < $end; $at += 4 + $size) {
+   192    63x              $size = $at + 4 > $end ? 0 : self::short($message, $at + 2);
    193
+   194    63x              if ($at + 4 + $size > $end) {
+   195     6x                  throw new Malformed(\sprintf('a parameter of %s runs past its data', $record));
    196                     }
    197
+   198    57x              $key = self::short($message, $at);
    199
+   200    57x              if ($key <= $last) {
+   201     8x                  throw new Malformed(\sprintf('the keys of %s do not strictly increase', $record));
    202                     }
    203
+   204    57x              $params[$key] = substr($message, $at + 4, $size);
+   205    57x              $last = $key;
    206                 }
    207
+   208    55x          $priority = self::short($message, $offset);
    209
+   210    55x          if (isset($params[0]) && ($params[0] === '' || \strlen($params[0]) % 2 !== 0)) {
+   211     4x              throw new Malformed(\sprintf('the mandatory keys of %s are not whole keys', $record));
    212                 }
    213
+   214    51x          if ($priority !== 0 && isset($params[0]) && !self::listed($params[0], $params)) {
+   215     8x              throw new Malformed(\sprintf('the mandatory keys of %s are not keys it has, each once and in increasing order', $record));
    216                 }
    217
+   218    47x          if (isset($params[2]) && $params[2] !== '') {
+   219     2x              throw new Malformed(\sprintf('the no-default-alpn of %s has a value', $record));
    220                 }
    221
+   222    45x          if ($priority !== 0 && isset($params[2]) && !isset($params[1])) {
+   223     2x              throw new Malformed(\sprintf('the no-default-alpn of %s has no alpn beside it', $record));
    224                 }
    225
+   226    44x          if (isset($params[3]) && \strlen($params[3]) !== 2) {
+   227     4x              throw new Malformed(\sprintf('the port of %s is not 2 bytes long', $record));
    228                 }
    229
+   230    40x          return new Svcb(
+   231    40x              $name,
+   232    40x              $type,
+   233    40x              $ttl,
+   234    40x              substr($message, $offset, 2) . Names::wire($target) . substr($message, $from, $end - $from),
+   235    40x              $priority,
+   236    40x              $target,
+   237    40x              isset($params[1]) ? self::alpn($params[1], $record) : [],
+   238    40x              !isset($params[2]),
+   239    40x              isset($params[3]) ? self::short($params[3], 0) : null,
+   240    40x              self::hints($params[4] ?? null, 4, 'IPv4', $record),
+   241    40x              self::hints($params[6] ?? null, 16, 'IPv6', $record),
+   242    40x              $params[5] ?? null,
+   243    40x              $params,
+   244    40x          );
    245             }
    246
    247             /** @return list<string> */
+   248    11x      private static function alpn(string $value, string $record): array
    249             {
+   250    11x          $end = \strlen($value);
+   251    11x          $protocols = [];
    252
+   253    11x          for ($at = 0; $at < $end; $at += 1 + $size) {
+   254     9x              $size = \ord($value[$at]);
    255
+   256     9x              if ($size === 0 || $at + 1 + $size > $end) {
+   257     2x                  throw new Malformed(\sprintf('a protocol in the alpn of %s is empty or runs past it', $record));
    258                     }
    259
+   260     8x              $protocols[] = substr($value, $at + 1, $size);
    261                 }
    262
+   263     9x          if ($protocols === []) {
+   264     2x              throw new Malformed(\sprintf('the alpn of %s names no protocol', $record));
    265                 }
    266
+   267     7x          return $protocols;
    268             }
    269
    270             /** @param array<int, string> $params */
+   271    16x      public static function listed(string $mandatory, array $params): bool
    272             {
+   273    16x          $listed = true;
+   274    16x          $last = 0;
    275
+   276    16x          for ($at = 0; $listed && $at < \strlen($mandatory); $at += 2) {
+   277    16x              $key = self::short($mandatory, $at);
+   278    16x              $listed = $key > $last && isset($params[$key]);
+   279    16x              $last = $key;
    280                 }
    281
+   282    16x          return $listed;
    283             }
    284
    285             /**
    286              * @param 4|16 $size
    287              *
    288              * @return list<string>
    289              */
+   290    36x      private static function hints(?string $value, int $size, string $family, string $record): array
    291             {
+   292    36x          if ($value === null) {
+   293    33x              return [];
    294                 }
    295
+   296    15x          if ($value === '' || \strlen($value) % $size !== 0) {
+   297     6x              throw new Malformed(\sprintf('the %s hints of %s are not whole addresses', $family, $record));
    298                 }
    299
+   300     9x          return array_map(static fn(string $address): string => (string) inet_ntop($address), str_split($value, $size));
    301             }
    302
+   303    18x      private static function string(string $message, int $at, int $end): string
    304             {
+   305    18x          $size = $at < $end ? \ord($message[$at]) : 0;
    306
+   307    18x          if ($at + 1 + $size > $end) {
+   308     7x              throw new Malformed('a string of a NAPTR record runs past its data');
    309                 }
    310
+   311    14x          return substr($message, $at + 1, $size);
    312             }
    313
+   314   117x      private static function short(string $bytes, int $offset): int
    315             {
+   316   117x          return (\ord($bytes[$offset]) << 8) | \ord($bytes[$offset + 1]);
    317             }
    318
+   319    24x      private static function long(string $bytes, int $offset): int
    320             {
+   321    24x          return (self::short($bytes, $offset) << 16) | self::short($bytes, $offset + 2);
    322             }
    323         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
