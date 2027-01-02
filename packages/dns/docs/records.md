# Records

`query()` returns a list of `RecordInterface`. Each record is an instance of a `final`, `readonly` class in `PsrComponents\Dns\Record`.

## What every record has

The four properties of `RecordInterface`:

- `name`: the owner name, as text without the trailing dot, the root as `.`. A dot inside a label is written `\.`, a backslash `\\`, and a byte outside `!` to `~` as `\` and three decimal digits.
- `type`: the IANA number of the type, which `Type` names for the types in use.
- `ttl`: the seconds the record may still be used. See [What `ttl` means](#what-ttl-means).
- `data`: the RDATA as bytes, with any compressed name written out in full.

Names in the other properties, such as the `exchange` of an `Mx`, have the same form as `name`.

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

- **`Aaaa`.** From a system service, a link-local `address` carries a [zone](system.md#zones).
- **`Svcb`.** `params` maps every key the record has to its bytes, the keys of the named properties included. `defaultAlpn` is `false` when the record has key 2, `no-default-alpn`. A record with priority 0 is in alias form: its `target` names where the service is, and a target of `.` says there is no service.
- **`Raw`.** It holds a record of a type with no class of its own, such as `Type::Ds` or `Type::Dnskey`. Match on `$record->type`, not on `instanceof Raw`: a later release may give a type a class of its own.

The resolver never returns a record whose data does not read as its type. From a name server, it treats the reply as malformed and asks the next server. From a system service, the lookup throws `LookupFailed`.

## What `ttl` means

| Source                                           | `ttl`                                                                                                    |
| ------------------------------------------------ | -------------------------------------------------------------------------------------------------------- |
| A name server                                    | the TTL in the reply, at most [the time its answer is kept](caching.md#how-long-an-answer-is-kept)       |
| The memory cache                                 | what is left of it, at most what is left of its answer                                                   |
| A shared PSR-16 cache                            | what is left of it since the second the entry was written, at most what is left before the entry expires |
| mDNSResponder                                    | the TTL it reports; a TTL with its top bit set counts as 0                                               |
| systemd-resolved                                 | from `query()`, the TTL in the record; from `resolve()` and `reverse()`, 0                               |
| The hosts file, and `localhost` answered by rule | 0                                                                                                        |
| `of()`                                           | the TTL it was given                                                                                     |

`resolve()` and `reverse()` return only addresses and names. Their records reach `QuestionAnswered::$records`.

## Building a record

Every class has `of()`. It takes the name, then the type's own fields in the order of [the table](#the-classes), then the TTL, 300 by default. The fields with defaults:

- `Soa::of($name, $primary, $mailbox, serial: 1, refresh: 7_200, retry: 3_600, expire: 1_209_600, minimum: 3_600)`
- `Naptr::of($name, $order, $preference, $flags, $services, regexp: '', replacement: '.')`
- `Caa::of($name, $tag, $value, critical: false)`
- `Svcb::of($name, $priority, target: '.', alpn: [], defaultAlpn: true, port: null, ipv4Hints: [], ipv6Hints: [], ech: null, params: [])`, for an SVCB record, and `Svcb::https()` with the same arguments, for an HTTPS record
- `Raw::of($name, $type, $data)`, where `$type` is a `Type` or a number

`of()` throws `InvalidOption`, which names the argument at fault, for:

- a name that `resolve()` would refuse
- an address that is not of the record's family
- a number outside its field: 16 bits, 32 bits for the fields of `Soa`, and 8 bits for the fields of `Sshfp` and `Tlsa`
- a string over 255 bytes
- a TTL below 0 or over 2,147,483,647
- data over 65,535 bytes

Some types check more:

- `Txt::of()` takes a string, which it cuts into strings of 255 bytes, or a list of strings of at most 255 bytes each. `Txt::of($name, '')` writes one empty string. An empty list is refused.
- `Caa::of()` refuses an empty tag.
- `Svcb`'s `params` takes keys from 0 to 65,535 and refuses keys 1 to 6, which have arguments of their own (`alpn`, `defaultAlpn`, `port`, `ipv4Hints`, `ech`, `ipv6Hints`). Key 0, `mandatory`, must list keys that the record has, in increasing order, with no key twice. A record in service form (a priority other than 0) with `defaultAlpn: false` needs an `alpn`.
- `Raw::of()` refuses a type that has a class of its own, and names the class.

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
