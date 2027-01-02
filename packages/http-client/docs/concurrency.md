# Concurrent requests

## Batches

`Client::concurrently($client, $requests, limit: 10)` sends many requests through any PSR-18 client. It overlaps their network waits when `Client` is at the bottom of the stack. One failure never stops the others: it lands in `$responses->failures` under the request's key.

The batch pulls a request from a generator only while fewer than `limit` are unfinished, and starts it as soon as it is pulled. An exception that is not a client exception stops the pulling.

`Client` writes a request at once on an idle connection. Any other request, such as one whose origin has `connectionsPerOrigin` connections in use, goes out the next time the batch waits:

- when `limit` requests are unfinished;
- when the generator ends, or waits through `psr-components/async`;
- for one turn, once an iterable other than an array has spent more than a millisecond in all handing over requests.

## Tasks

Inside a task of `psr-components/async`, a request suspends only that task, and opening a connection blocks no other task. Canceling the task, or a timeout of a scope around it, ends the request at its next wait and frees its connection.

Outside a task, the call blocks until it returns, in a Fiber of another scheduler too.

## Runtimes

Use one `Client` from one runtime at a time. A request sent under a runtime nested inside a task waits, until its timeout, for a connection that a task of the outer runtime holds.
