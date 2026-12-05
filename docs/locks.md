# Locks and waiting

[← Back to the README](../README.md)

![A value two requests want: one updates it under its lock, the other reads another value at once and waits for this one until the release wakes it](locks.png)

## What a lock holds up

A value lock covers its path and every level below it: a lock on `basket` holds up the reads and writes of `basket` and of `['basket', 'sku-1']`, and a lock on the empty path holds up the whole session. A lock is taken only when no other request holds one on the path or on a level above it, but it does not wait for the locks below it: `update('basket')` goes ahead while another request holds `['basket', 'sku-1']`. That request then writes its product after the basket's closure has written, and can bring back a product the closure took out. So use `update()` on a value and `update()` on a level above it side by side only when the closure of the level above keeps the values below it that it does not mean to change.

## How long a request waits

A read or a write that another request's lock holds up waits while the value is locked, by the request that held it first or by one that took the lock meanwhile, up to `lock.wait` counted from the start of the call. Then a plain write goes ahead and a plain read answers what is there: `get()`, `set()` and the other plain calls never fail because a value is locked. `getLocked()` and `update()` wait as long to take the lock, and throw an `Artigo\Session\Store\LockException` when it is still held then.

A lock lives at most `lock.lifetime`, so a request that died does not hold up the others for longer. A request that holds a lock past its lifetime has lost it: another request may have taken it and written the value meanwhile. Its write there, `set()` after `getLocked()` or the write of `update()`, is refused with a `LockException`, and nothing is written. The lock is given back by that write, by `release()`, by `save()`, and at the latest when the request ends.

## How a request waits

A request that finds a value locked listens for the lock's release on a second connection to the server (`subscriber_dsn`), and polls the lock when it has none. It opens that connection for the one wait and closes it when the wait ends. It subscribes first and looks at the lock after, so a release just before is not missed. A message on the lock's channel only wakes it: it looks at the lock again and goes on waiting while the lock is held. A wait ends when the lock is gone, given back or expired, or at `lock.wait`.

When the second connection fails, because it cannot be opened, the server refuses the subscription or the connection breaks while it listens, the request polls the lock for the rest of the wait, and every later wait of the same store polls without opening another; the bundle makes one store per request. Opening the connection and every read on it take no longer than the wait has left, and a lost connection is not opened again in the middle of a wait. A factory of your own, without the bundle, opens a new connection on every call and keeps none: it is given the seconds the wait has left.
