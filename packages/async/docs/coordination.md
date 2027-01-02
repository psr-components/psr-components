# Groups, channels, conditions, and semaphores

Every wait on this page is a place where a canceled task gets `Cancelled` ([cancellation](scopes.md#cancellation)).

## Groups

`Scope::all($work, limit: 10)` runs every closure, at most `limit` at once, and returns their values under the keys of the input. It pulls a generator only as slots free up.

`Scope::race($work)` returns the value of the first closure to finish, or rethrows its throwable, and cancels the rest. A race ignores keys. A generator that waits while `race()` pulls it can replace the winner's value with a throwable ([the failure rule](scopes.md#the-failure-rule)).

Neither takes a timeout: put the call in a scope that has one ([timeouts](scopes.md#timeouts)).

## Channels

With `new Channel(capacity: 10)`, `send()` waits while the channel is full and `receive()` waits while it is empty. With a capacity of 0, the default, every send waits for a receiver.

After `close()`, receivers drain the channel and then get `ChannelClosed`, where `foreach ($channel as $value)` stops. A send to a closed channel throws `ChannelClosed`.

`Channel::select($a, $b)` waits on several channels and returns `[$key, $value]` for exactly one, where `$key` is the argument's position or name. No other channel loses a value.

## Conditions

`$condition->wait()` suspends the task until `wake()` resumes the task that has waited longest, or `wakeAll()` resumes every waiter. A wake with no waiter is not remembered.

`$condition->wait(timeout: 0.5)` returns `false` when half a second passes with no wake, and `true` when woken ([a wait's own timeout](scopes.md#timeouts)).

## Semaphores

`new Semaphore(3)` lets at most three tasks into `hold($body)` at once, in arrival order. `hold()` returns what `$body` returns, and always gives its permit back. [A server's accept loop](scopes.md#a-servers-accept-loop) bounds its connections with one.
