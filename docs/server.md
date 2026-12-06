# The Redis server and its users

[← Back to the README](../README.md)

## Server

The store needs Redis 8.10 or later with RedisJSON. Its server functions live in one function library, which refuses to load on an older server, so the first call against one fails with "needs Redis 8.10 or later".

The library is named after its code, `artigo_session_` and 12 hex digits of a hash of `src/Store/Resources/functions.lua`, so each code version calls its own library and two versions run side by side during a deploy:

- `RedisJsonSessionStore::loadLibrary()`, or the `realtime-session:functions:load` command, loads it, on every master of a cluster. A store also loads it by itself when a call finds it missing, if its Redis user may.
- `RedisJsonSessionStore::deleteOtherLibraries()`, or the `realtime-session:functions:prune` command, deletes every other library whose name begins with `artigo_session_`: this application's earlier versions, and the libraries of every other application on the server, whatever version it runs. Run it only once every application on the server runs this version and no process of an earlier one is left; otherwise leave the old libraries, which hold nothing but their code. A process whose library was deleted loads it again only if its Redis user may load functions, which an application's user should not (see below). The store never calls it by itself.

Every key of a session shares the hash tag of its id, so on a Redis Cluster a session lives in one slot:

```
<prefix>:{<id>}                the document
<prefix>:{<id>}:ended          the mark of an ended id
<prefix>:{<id>}:moving         the old document during an id change, kept until the new id has it or the change is undone
<prefix>:{<id>}:lock:<path>    a value lock, while held
```

## Memory

Every key of the package expires by itself: a document after the session's lifetime, a value lock after `lock.lifetime`, the mark of an ended id after five minutes, and the copy an id change keeps aside after four minutes at most. Under any `maxmemory-policy` but `noeviction`, the `volatile-*` ones as well as the `allkeys-*` ones, Redis may evict any of them when memory runs short:

- a document: the session is gone, and its user is signed out;
- a value lock still held: another request may take it meanwhile, and the write of the request that held it is refused with a `LockException`;
- the mark of an ended id: a logout from a request that still ran on the old id when a login moved the session does not reach the session after it, as the mark that named the new id is gone;
- the copy an id change keeps aside, or the old id's mark while the change is at work: a change whose second step fails cannot be put back, and the session is lost.

So give the sessions a server of their own with `noeviction`, Redis's default policy. `maxmemory` and `maxmemory-policy` hold for the whole server, all its databases: a cache in another database fills the same memory, and a cache needs a policy that evicts.

A server that is full under `noeviction` goes on with what frees memory or holds it level: a session starts and is read, a logout ends it, values and flashes are removed and taken, and locks are given back. What adds data is refused, changes nothing and throws a `StoreException` that carries the server's OOM error: a write (`set()`, `increment()`, `append()`, a flash added), taking a lock (`update()`, `getLocked()`), and a login's id change. An id change the server refuses between its two steps is put back on the old id. Either way the login is not signed in: the request stores nothing more in the session but flash messages, sends no cookie, and the visitor signs in again. A flash message the full server refuses in that request is dropped and logged as a warning, not thrown, so the response that tells the visitor still goes out. A search of the session index answers no hits on a full server, unless `search-on-oom` is `fail` ([Searching sessions](#searching-sessions)).

## Replicas and failover

The store takes a write as done once the master has answered it, and waits for no replica. Redis copies writes to its replicas afterwards, so when a master fails and a replica takes its place, what happened in the last moment before the failure may be missing there: a lock taken, a step of an id change, the end of a logout. That holds for any session kept in Redis.

## Ids in errors and logs

The package keeps session ids out of its own exception messages, log lines and stack frames: every parameter of it that takes an id is marked `#[\SensitiveParameter]`. Symfony's `Session::setId()` is not, so while `zend.exception_ignore_args` is off its frame carries the id when the storage refuses it with an `InvalidArgumentException`, and when `setId()` is called after the session started and the storage throws a `LogicException`. A printed stack trace shows the first characters of the id; the frames themselves, read with `getTrace()` or kept by Symfony's `FlattenException` for an error page or a log, hold the whole value. Keep the setting on in production, as `php.ini-production` sets it; PHP's built-in default is off.

## Redis users

Give each application its own Redis user, one that can call the functions but not load, replace or delete them. Functions belong to the whole server: a user allowed `FUNCTION LOAD` can replace a library with `REPLACE`, and every application's calls then run that code with their own rights; `FUNCTION DELETE` and `FUNCTION FLUSH` take the store away from everyone. `-@dangerous` does not take these commands away; only naming them does.

Inside a function, Redis checks each command, key and channel against the user who called it, so the application's user names the commands the functions run as well. For an application whose store uses the prefix `shop-session`, checked on Redis 8.10 and 8.12:

```
ACL SETUSER shop-sessions reset on >app-secret ~shop-session:* &artigo_session:released:shop-session:* +fcall +fcall_ro +pttl +exists +subscribe +time +get +set +del +rename +pexpire +publish +json.get +json.set +json.del +json.type +json.numincrby +json.arrappend +json.arrtrim +json.objlen +json.arrlen
```

- `~shop-session:*` holds every key of its sessions: documents, ended marks, the copies an id change keeps aside, and locks.
- `&artigo_session:released:shop-session:*` holds the channels where the releases of its locks are announced: `artigo_session:released:`, the prefix, a colon and a hash of the lock's key. A channel names the application, but not whose session or which value it was, and the user hears no other application's releases.
- Both rules read the prefix as a pattern, in which `*`, `?`, `[`, `]` and `\` have a meaning of their own: for a prefix holding any of them, put a backslash before each in both rules, or choose a prefix without them.
- A rule also covers every prefix that begins with its own and a colon: `~shop:*` and `&artigo_session:released:shop:*` reach the keys and the channels of the prefix `shop:admin`. So on one server, no application's prefix may be another's followed by `:`.
- `+cluster|slots` is needed too on a Redis Cluster, by this user and by the user that loads the library (below): the cluster client reads the slots' masters with it when it connects, and fails without it.
- `+select` is needed too when the connection selects a database other than 0. A rule holds in every database: applications on one server need different prefixes, whatever database each selects.
- `+subscribe` lets a waiter listen for a release (see [Locks and waiting](locks.md)). A user without it still works: its waiters poll the lock, and each refused subscription is an entry in the ACL log.

The library is loaded and deleted by a user of its own, which needs nothing else, but `+cluster|slots` on a Redis Cluster:

```
ACL SETUSER session-functions reset on >functions-secret +function|load +function|list +function|delete
```

Whoever signs in as this user can change the code that the session calls of every application on the server run. So it belongs to the server's operator: one user for the whole server, which the deploys of all its applications share, not one per application, and an application's own user never gets these rights.

Without `function|load` for the application's user, a library lost from the server, by a restart without persistence say, comes back only when this user loads it again.

### Searching sessions

An application that searches its sessions ([Finding sessions](search.md)) adds one command to its user:

```
ACL SETUSER shop-sessions +ft.search
```

It searches only an index of keys its own key rule covers: a search of another application's index is refused with `NOPERM`. It needs nothing else, and it cannot make, drop or inspect an index.

The index is made and dropped at deploy by the user that loads the library, which gets one more rule for each application whose sessions are searched; checked on Redis 8.10 and 8.12:

```
ACL SETUSER session-functions %R~shop-session:* +ft.create +ft.dropindex +ft.info +ft._list
```

- `+ft.create` and `+ft.dropindex` make and drop the index; `+ft._list` and `+ft.info` show what there is, for `realtime-session:index:create` and `realtime-session:index:status`.
- `%R~shop-session:*` lets it read those keys and never write them: the server asks for it before it shows or drops an index of them. Without it, `FT.INFO` and `FT.DROPINDEX` are refused with `NOPERM`. An index of the same name whose keys this user may not read is taken for another application's: the commands pass it over. A command this user may not run at all, `FT.INFO` without `+ft.info` say, makes the commands fail with a `StoreException` that names it, not pass an index over.
- `FT.SEARCH` is not among them: this user makes the index and does not read the sessions.

A server whose sessions are searched sets `search-on-oom fail` and `search-on-timeout fail`. Under their default, `return`, a full server answers a search with no hits and a slow one with those found in time, and nothing says so: an operator reads "0 sessions" for a user who has some ([The server](search.md#the-server)).
