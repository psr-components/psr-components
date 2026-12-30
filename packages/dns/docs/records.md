# Records

`query()` returns a list of `RecordInterface`, and each record is an instance of a `final` and `readonly` class in `PsrComponents\Dns\Record`. This page lists the classes and their properties, what `ttl` means from each source, and how to build a record, which a test of code that queries needs.

## What every record has

The four properties of `RecordInterface`:

- `name`: the owner name, as text without the trailing dot, the root as `.`. A dot inside a label is written `\.`, a backslash `\\`, and a byte outside `!` to `~` as `\` and three decimal digits.
- `type`: the IANA number of the type, which `Type` names for the types in use.
- `ttl`: the seconds the record may still be used, as [the next section](#what-ttl-means) says for each source.
- `data`: the RDATA as bytes, with any compressed name written out in full.

Names in the other properties, such as an `Mx`'s `exchange`, are text of the same form.

## The classes

| Class            | Types                 | Its own properties                                                                                                              |
| ---------------- | --------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| `A`, `Aaaa`      | 1, 28                 | `address`, in its canonical text                                                                                                |
| `Cname`, `Dname` | 5, 39                 | `target`                                                                                                                        |
| `Ns`, `Ptr`      | 2, 12                 | `host`                                                                                                                          |
| `Mx`             | 15                    | `preference`, `exchange`                                                                                                        |
| `Txt`            | 16                    | `strings`, the list of strings, and `text`, the strings joined                                                                  |
| `Soa`            | 6                     | `primary`, `mailbox`, `serial`, `refresh`, `retry`, `expire`, `minimum`                                                         |
| `Srv`            | 33                    | `priority`, `weight`, `port`, `target`                                                                                          |
| `Naptr`          | 35                    | `order`, `preference`, `flags`, `services`, `regexp`, `replacement`                                                             |
| `Caa`            | 257                   | `tag`, `value`, `critical`                                                                                                      |
| `Svcb`           | 64 (SVCB), 65 (HTTPS) | `priority`, `target`, `alpn` (a list), `defaultAlpn`, `port` (or `null`), `ipv4Hints`, `ipv6Hints`, `ech` (or `null`), `params` |
| `Tlsa`           | 52                    | `usage`, `selector`, `matching`, `certificate`                                                                                  |
| `Sshfp`          | 44                    | `algorithm`, `fingerprintType`, `fingerprint`                                                                                   |
| `Raw`            | any other             | none                                                                                                                            |

An `Aaaa` from a system service carries a zone on a link-local address, as `fe80::1%4`. A `Svcb`'s `params` maps every key the record has to its bytes, the keys of the named properties included, and `defaultAlpn` is `false` when the record has key 2, `no-default-alpn`. A `Svcb` with priority 0 is in alias form, and its `target` names where the service is; a target of `.` in alias form says there is no service.

`Raw` holds a record of any type that has no class of its own, such as `Type::Ds` or `Type::Dnskey`, with only the four common properties. Match on `$record->type`, not on `instanceof Raw`: a later release may give a type a class of its own. A record whose data cannot be read as its type says is never handed over: from a name server, the reply that carried it is a malformed reply and the next server is asked, and from a system service the lookup is `LookupFailed`.

## What `ttl` means

| Source                                           | `ttl`                                                                                                                                                                                      |
| ------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| A name server, through the package's own client  | the TTL in the reply, at most the lifetime of the answer it came in, which is the least TTL on its alias chain and at most 86,400 seconds; one with its top bit set counts as 0 (RFC 2181) |
| The memory cache                                 | what is left of it, at most what is left of its answer                                                                                                                                     |
| A shared PSR-16 cache                            | what is left of it, counted from the second the entry was written, at most what is left before the entry expires                                                                           |
| mDNSResponder                                    | the TTL it reports; one with its top bit set counts as 0                                                                                                                                   |
| systemd-resolved                                 | from `query()`, the TTL in the record it hands over; the addresses and names it gives for `resolve()` and `reverse()` have 0, because its methods give none                                |
| The hosts file, and `localhost` answered by rule | 0                                                                                                                                                                                          |
| `of()`                                           | what it was given, 300 by default                                                                                                                                                          |

The records of `resolve()` and `reverse()` are not returned, only their addresses and names, but they reach `QuestionAnswered::$records`.

## Building a record

Every class has `of()`, which takes the name and the type's own fields, in the order of the table, and the TTL last, 300 by default; `Svcb::https()` makes the HTTPS record that `Svcb::of()` makes for SVCB. The fields with defaults:

- `Soa::of($name, $primary, $mailbox, serial: 1, refresh: 7_200, retry: 3_600, expire: 1_209_600, minimum: 3_600)`
- `Naptr::of($name, $order, $preference, $flags, $services, regexp: '', replacement: '.')`
- `Caa::of($name, $tag, $value, critical: false)`
- `Svcb::of($name, $priority, target: '.', alpn: [], defaultAlpn: true, port: null, ipv4Hints: [], ipv6Hints: [], ech: null, params: [])`, and `Svcb::https()` with the same arguments
- `Raw::of($name, $type, $data)`, where `$type` is a `Type` or a number

`of()` checks what it is given and throws `InvalidOption` naming the argument at fault: a name that `resolve()` would refuse, an address that is not of the record's family, a number outside its field (16 bits, 32 bits for `Soa`'s, 8 for `Sshfp`'s and `Tlsa`'s), a string over 255 bytes, a TTL below 0 or over 2,147,483,647, or data over 65,535 bytes. Some types check more:

- `Txt::of()` takes a string, cut into strings of 255 bytes, or a list of strings of at most 255 bytes each. `Txt::of($name, '')` writes one empty string, and an empty list is refused.
- `Caa::of()` refuses an empty tag.
- `Svcb`'s `params` takes keys from 0 to 65,535 and refuses keys 1 to 6, which have arguments of their own (`alpn`, `defaultAlpn`, `port`, `ipv4Hints`, `ech`, `ipv6Hints`). Key 0, `mandatory`, must list keys the record has, each once and in increasing order, and a record in service form (a priority other than 0) with `defaultAlpn: false` needs an `alpn` beside it. `Svcb::of($name, 0)`, with the default target `.`, is the alias form that says there is no service.
- `Raw::of()` refuses a type that has a class of its own, naming the class.

```php
use PsrComponents\Dns\Record\{Mx, Svcb, Txt};
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Dns\Type;

$resolver = new FakeResolver();
$resolver->records('example.com', Type::Mx, [Mx::of('example.com', 10, 'mail.example.com', ttl: 3_600)]);
$resolver->records('example.com', Type::Txt, [Txt::of('example.com', 'v=spf1 -all')]);
$resolver->records('example.com', Type::Https, [Svcb::https('example.com', 1, alpn: ['h3', 'h2'], ipv4Hints: ['192.0.2.1'])]);

$protocols = [];

foreach ($resolver->query('example.com', Type::Https) as $record) {
    if ($record instanceof Svcb && $record->priority > 0) {
        $protocols = [...$protocols, ...$record->alpn];
    }
}

expect($protocols)->toBe(['h3', 'h2']);
```
