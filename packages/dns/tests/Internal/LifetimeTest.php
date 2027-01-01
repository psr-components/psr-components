<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\LookupFailed;
use PsrComponents\Dns\Exceptions\LookupTimedOut;
use PsrComponents\Dns\Exceptions\ResolverClosed;
use PsrComponents\Dns\Internal\Lifetime;
use PsrComponents\Dns\Internal\Message;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Cname;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\Record\Soa;
use PsrComponents\Dns\RecordInterface;

/**
 * @param list<RecordInterface> $answers
 * @param list<RecordInterface> $authority
 */
function lifetimeReply(int $rcode, array $answers = [], array $authority = [], int $type = 1): Message
{
    return new Message(1, 0x8180 | $rcode, $rcode, 'example.com', $type, $answers, $authority);
}

function lifetimeSoa(int $ttl, int $minimum): Soa
{
    return Soa::of('example.com', 'ns.example.net', 'hostmaster.example.net', minimum: $minimum, ttl: $ttl);
}

it('keeps an outcome for as long as its reply or its failure allows', function (?Message $reply, ?Throwable $failure, array $chain, int $seconds): void {
    expect(Lifetime::of($reply, $failure, $chain))->toBe($seconds);
})->with([
    'TTLs 300 and 60 give 60' => [lifetimeReply(0, $pair = [A::of('example.com', '192.0.2.1', 300), A::of('example.com', '192.0.2.2', 60)]), null, $pair, 60],
    'TTLs 0 and 300 give 0' => [lifetimeReply(0, $zero = [A::of('example.com', '192.0.2.1', 0), A::of('example.com', '192.0.2.2', 300)]), null, $zero, 0],
    'a TTL of 200,000 gives 86,400' => [lifetimeReply(0, $long = [A::of('example.com', '192.0.2.1', 200_000)]), null, $long, 86_400],
    'a CNAME of 30 before an A of 300 gives 30' => [lifetimeReply(0, $alias = [Cname::of('example.com', 'web.example.com', 30), A::of('web.example.com', '192.0.2.1', 300)]), null, $alias, 30],
    'the CNAME of 120 asked for gives 120' => [lifetimeReply(0, $cname = [Cname::of('example.com', 'web.example.com', 120)], type: 5), null, $cname, 120],
    'ANY answered with an MX of 200 and an A of 100 gives 100' => [lifetimeReply(0, $any = [Mx::of('example.com', 10, 'mail.example.com', 200), A::of('example.com', '192.0.2.1', 100)], type: 255), null, $any, 100],
    'code 3 with an SOA of TTL 900 and minimum 300 gives 300' => [lifetimeReply(3, authority: [lifetimeSoa(900, 300)]), null, [], 300],
    'code 3 with an SOA of TTL 120 and minimum 3,600 gives 120' => [lifetimeReply(3, authority: [lifetimeSoa(120, 3_600)]), null, [], 120],
    'code 3 with an SOA of TTL and minimum 7,200 gives 3,600' => [lifetimeReply(3, authority: [lifetimeSoa(7_200, 7_200)]), null, [], 3_600],
    'code 3 with no SOA gives 0' => [lifetimeReply(3), null, [], 0],
    'code 0 with no answer and an SOA of TTL 900 and minimum 300 gives 300' => [lifetimeReply(0, authority: [lifetimeSoa(900, 300)]), null, [], 300],
    'code 0 with no answer and no SOA gives 0' => [lifetimeReply(0), null, [], 0],
    'code 3 reached through a CNAME of 30, with an SOA of TTL 900 and minimum 300, gives 30' => [lifetimeReply(3, $dangling = [Cname::of('example.com', 'web.example.com', 30)], [lifetimeSoa(900, 300)]), null, $dangling, 30],
    'code 2 gives 0' => [lifetimeReply(2, $failed = [A::of('example.com', '192.0.2.1', 300)]), null, $failed, 0],
    'LookupFailed gives 5' => [null, new LookupFailed('example.com', 1, []), [], 5],
    'LookupFailed whose every try could not reach its server gives 0' => [null, new LookupFailed('example.com', 1, [['server' => '127.0.0.1:53', 'outcome' => 'cannot be reached'], ['server' => '127.0.0.1:53', 'outcome' => 'cannot be reached']]), [], 0],
    'LookupFailed with a try refused by the server among those that could not reach theirs gives 5' => [null, new LookupFailed('example.com', 1, [['server' => '127.0.0.1:53', 'outcome' => 'refused'], ['server' => '127.0.0.2:53', 'outcome' => 'cannot be reached']]), [], 5],
    'LookupFailed with a silent try among those that could not reach theirs gives 5' => [null, new LookupFailed('example.com', 1, [['server' => '127.0.0.2:53', 'outcome' => 'cannot be reached'], ['server' => '127.0.0.1:53', 'outcome' => 'no reply']]), [], 5],
    'LookupTimedOut gives 1' => [null, new LookupTimedOut('example.com', 1, 5.0, []), [], 1],
    'LookupFailed after a reply that ended an alias chain gives 5' => [lifetimeReply(0, $loop = [Cname::of('example.com', 'example.com', 300)]), new LookupFailed('example.com', 1, []), $loop, 5],
    'ResolverClosed gives 0' => [null, new ResolverClosed(), [], 0],
]);
