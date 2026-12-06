# Finding sessions

[← Back to the README](../README.md)

A RediSearch index of the session documents answers which sessions hold a value: where a user is signed in, which sessions carry a basket, which were used in the last hour. The server keeps the index up to date with every write, and `SessionIndex` searches it.

Search results carry session ids. Whoever reads an id can take that session over or end it, so a search belongs to the application's operators, behind its admin, and its results go neither to a log nor to anyone else's browser.

[examples/find-sessions.php](../examples/find-sessions.php) runs every type of field and query on this page against a server of your own, and prints what each finds.

## Fields

The configuration names each field a query reads:

```yaml
realtime_session:
    index:
        # what the index's name begins with, unique on the server; "<prefix>:index" by default
        name: ~
        fields:
            # a tag, the attribute "user_id"
            user_id: { path: user_id }
            # a text, the field "name" inside the attribute "profile"
            name: { path: [profile, name], type: text }
            # a number inside a stored object, sorted quickly
            amount: { path: [price, amount], type: numeric, sortable: true }
            # the session's creation and its last write or touch
            created: {}
            last_used: { sortable: true }
```

A field's name is what a query calls it: a letter, then up to 63 letters, digits or underscores.

`path` names the value as `RealtimeSession::update()` does. A string is one attribute's name, dots and all: `_security.last_username` is the attribute of that name, not a key inside `_security`. A list leads into the attribute, one key per level, through the keys of maps and the fields of stored objects (see [Values and objects](values.md)). A position in a list cannot be named: `[cart, 0]` reads the key `0` of a map, never the first entry of a list. Only the attributes are reached, not the flash messages. A key of a path is UTF-8, does not begin with a space and holds no line feed, carriage return or NUL: the server would read such a path otherwise or not at all, so the container build refuses it, as `IndexField` does. The empty key is refused too, though `update()` stores a value under it: no field reads that value.

`type` is one of:

- `tag`, the default: the value is matched whole and in its case. Each string of a list is a tag of its own, so a session with the roles `['ROLE_USER', 'ROLE_ADMIN']` is found by either; `true` and `false` are the tags `true` and `false`.
- `text`: matched by its words in any order and any case. Every word counts as written: no stemming (`run` does not find `running`) and no stop words (`the` is a word like any other).
- `numeric`: matched by range.

What each type takes, measured on Redis 8.10 and 8.12:

| Value | `tag` | `text` | `numeric` |
|---|---|---|---|
| a string | yes | yes | |
| `true` or `false` | yes | | |
| an integer or a float | | | yes |
| a list of strings | yes | yes | |
| a list of numbers | | | yes |
| a list of booleans, a list that mixes types, a list of lists or maps | | | |
| a map with entries, a stored object | | | |

A value that is missing or null, an empty list or map, and a null in a list count as nothing: the field is empty, and the session is still found by its other fields. A value its field does not take, an empty cell above, leaves the whole session out of the index until the value changes; `realtime-session:index:status` counts each write that was left out. `INF`, `-INF` and `NAN`, and a string that is not UTF-8, the store writes as a string of its own form: a `numeric` field leaves such a session out, and as a `tag` or a `text` it is a value no query matches.

`sortable` keeps a copy of the field's values in the index, so sorting by it is quicker on many sessions. A search sorts by any field without it.

`created` and `last_used` take no path: they are the time the session was first written and the time of its last write or touch, in Unix seconds of the server's clock, as numeric fields. Under another name, a field without a path is refused.

Symfony keeps the signed-in user in a serialized string, which no field reads: write the user's identifier at login as an attribute of its own, as the README's [Finding sessions](../README.md#finding-sessions) shows. A session signed in before that code is deployed holds no such attribute, so a search by user does not find it until that user signs in again.

## Making the index

A search answers only from an index the server has built. Each `count()`, `search()` and `ids()` first asks the server with `FT.INFO` whether the index has read every key: one round trip more per call, and per page of a loop; on a Redis Cluster the node it reaches asks every master. While the server is still building the index, whichever request or deploy made it, the search asks again every 50 ms, five seconds at most in all, and then throws an `IndexNotReadyException`, a `StoreException` whose `building` is true and whose `indexed` says how far the build got: try again later. Meanwhile the call holds its PHP worker, and its `FT.INFO` every 50 ms reaches every master of a cluster: during a build, each request that searches keeps a worker busy for up to five seconds. When the server has stopped the build, out of memory say, every search throws it at once, with `building` false and the server's words in `buildFailure`, until `realtime-session:index:create` makes the index anew; `realtime-session:index:status` exits with 3 then, which a monitor can watch. An index of its name made otherwise, over other keys or with other fields as `realtime-session:index:status` compares them, is read by no search: each throws a `StoreException` at once, sends no search, says how the index differs and names `realtime-session:index:create`, which makes it anew.

Where the application's Redis user may run `FT.CREATE`, the index makes itself: a search that finds it missing, when it asks, while it waits or when it searches, makes it and waits as above, within the same five seconds. It makes it twice at most: an index taken away once more meanwhile fails the search with a `StoreException`; try again later. That holds for an unrestricted user, as the default user of a server without users of its own, and for a user given `+ft.create` on a server that holds this one application only. On a server several applications share, `+ft.create` would let a user delete every JSON document and hash of database 0, whatever its key rule, so the application's user there runs `FT.SEARCH` and `FT.INFO` only ([docs/server.md](server.md#searching-sessions)): `realtime-session:index:create` makes the index at deploy and whenever the server has lost it, and until then a search of the missing index throws a `StoreException` that names that command. The server loses it so: a `FLUSHDB` of any database, not only of database 0, drops every search index of the server, while the sessions in database 0 stay; a `FLUSHALL` or a restart of a server without persistence takes the index away with the sessions; on a Redis Cluster, after a flush of one master the other masters still list the index, but `FT.INFO` and `FT.SEARCH` through every node answer that it is missing, until it is made again. Where searches make the index, the first search after any of these makes it again, and the first search of new fields makes their index. A search makes the index of its own fields only, and drops none.

To find the sessions, the server reads every key of database 0, other applications' and a cache's among them, so a build takes longer the more keys there are, whatever they hold. How far it got, as the server reports it, is the sessions read so far over all those keys: beside as many other keys as sessions it climbs to one half, and reaches the whole only when the build ends. Measured on a test machine with three fields, a tag, a text and a number, it read about 20 000 sessions a second on Redis 8.10 and 15 000 on 8.12 when they were all there was: 50 000 sessions took 2.6 and 3.4 seconds. Beside 300 000 short strings of a cache in database 0, 1000 sessions took 8.8 seconds on 8.10 and 9.0 on 8.12, where alone they took a fifth of a second; keys of other databases are not read. Keep the sessions on a server of their own, as [docs/server.md](server.md#memory) asks for anyway, and build the index at deploy, before traffic.

A search thus never answers from an index whose build it is told runs or was stopped. One moment is left in which it can read part of the sessions: the index taken away and made anew between the check and the search, a single round trip. A flush of any database, `realtime-session:index:drop`, a restart of a server without persistence or a flush of one master of a Redis Cluster takes it away, and a deploy, or another request where searches make the index, makes it anew in that same moment. Beside that moment, an index of its name that another Redis user made alike in keys and fields can still differ where `FT.INFO` shows nothing. Measured on Redis 8.10 and 8.12, on a Redis Cluster too, `FT.INFO` shows every option of an index and its fields but these:

- `SKIPINITIALSCAN`: the index holds none of the sessions written before it.
- `PHONETIC` on a text field: the field matches words that sound alike, so a search finds sessions it should not.
- `TEMPORARY`: the index drops itself once it has gone unsearched for the time given, and deletes every session it covers with it; dropped, by `drop` or by `create` making it anew, it deletes them too.
- An option given the value it has anyway, `LANGUAGE english`, `SCORE 1`, `WEIGHT 1` or `UNF` on a sortable field: it changes nothing.

With the first two, searches answer wrongly, and nothing says so, until `drop` and `create` make the index anew. Only a user that may run `FT.CREATE` makes such an index ([docs/server.md](server.md#the-index-made-by-a-search)). A user that may not run `FT.INFO` is not told at all: its searches during a build answer from the sessions read so far, a count too low, and nothing says so; that is the one setup in which this happens as a rule, and each of its searches leaves a refused `FT.INFO` in the server's ACL log. A user that may not run `FT.CREATE` gets a `StoreException` that names `realtime-session:index:create` for a missing index, which only that command makes then.

The deploy command builds the index before traffic, waits as long as the build takes, shows what it did and what went wrong, and drops the indexes of earlier fields, which no search drops:

```
bin/console realtime-session:index:create [--dsn=...] [--dry-run]
bin/console realtime-session:index:status [--dsn=...]
bin/console realtime-session:index:drop [--dsn=...]
```

`--dsn` names the same server for the user that may make and drop indexes, the one that loads the function library, with the rights in [docs/server.md](server.md#searching-sessions).

`create` makes the index where it is missing, and makes it again where an index of its name was made otherwise or the server stopped building it. The server then reads every key of database 0 in the background, and the command waits until it has, with `-v` showing how far it got; meanwhile a search of these fields waits five seconds at most and then throws, so run it before traffic. Then it prints how many sessions the index holds, how often a session was left out, and drops the index of earlier fields. `--dry-run` says what it would do and does nothing. To make an index of its name again, `create` drops it first, without its documents; but one someone else made `TEMPORARY` under this name, which `FT.INFO` does not show, takes every session it covers with it.

When the server stops reading before it has read every key, out of memory say, `create` exits with 1 and drops no other index: the index of earlier fields serves the code of those fields on, while every search of the new fields throws an `IndexNotReadyException`. Give the server room and run `create` again: it makes the index anew. It exits with 1 as well when another deploy drops the index while it is built.

`status` exits with 0 when the index exists as configured, ready or still reading, 1 when it is missing, 2 when the one there was made from other fields, and prints what differs, and 3 when the server stopped building it. A session left out for a value of another type is counted there, with the server's words for the last one; the session's key, which holds its id, is blanked out.

`drop` drops the index, and the indexes of earlier fields, without their documents: the sessions stay, but under an index made `TEMPORARY`, which deletes every key it covers when it is dropped. `FT.INFO` does not show that an index was made so: one someone else made `TEMPORARY` under this name takes the sessions with it when it is dropped, by `drop` or by `create` making it anew, or when it expires by itself. With the rights in [docs/server.md](server.md#at-deploy), only the user that loads the library may make an index on a server several applications share. Where searches make the index, a search of code still running makes its index again, as it makes any missing one: drop once nothing searches with those fields any more.

The index's name is its configured name, a colon and 12 hex digits that mark its fields, `app-session:index:3f2a9c0d1b7e` say. The configured name is unique on the server; the default is, as the prefix is. The index of the very name these fields make is this application's: made otherwise, by hand over other keys say, every search throws a `StoreException` that names `create` until `create` makes it again, and `drop` drops it. Of the other names the configured name and a mark make, those over this store's sessions are of earlier fields; those over other keys, another application's given the same name, and those whose keys the deploy's user may not read, are neither counted nor dropped. Other fields make another name, so:

- after the fields change, the first search of the new code makes the new index and waits for its build as above, or throws a `StoreException` naming the command when its user may not, and the old index keeps serving the old code until `create` drops it once the new one is built; until then the server keeps both up to date with every write, in twice the memory. Each change of the fields that skips `create` leaves one more index, kept up to date with every write until `create` drops it;
- a search of an old worker still running makes the index of the earlier fields again after `create` dropped it, where its user may make it, and the server keeps that one up to date as well until the next `create`;
- two versions with different fields each drop the other's index: run `create` from the version that goes live, not from an older one that still runs. Their searches each make their own and drop none.

## Queries

A query is RediSearch's own, of dialect 2, with each field under its configured name:

```php
use Artigo\Session\Search\SessionIndex;

$query = '@user_id:'.SessionIndex::tag($userId);
$query = '@user_id:'.SessionIndex::tag('alice', 'bob');                      // either
$query = '@name:'.SessionIndex::text($words);                                // every word
$query = '@last_used:'.SessionIndex::range($since, null);                    // from $since on
$query = '@last_used:'.SessionIndex::range($since, null).' -@user_id:'.SessionIndex::tag($userId);
$query = '*';                                                                // every session
```

Parts side by side must all match, `|` lets either side match, and `-` before a part turns that one part round. Parts side by side bind tighter than `|`: `A B | C` finds the sessions that match both A and B, and those that match C; parentheses group otherwise. Dialect 2 holds whatever the server's default is. Build every part that takes a value with a helper, whether the value comes from a request or not: each one escapes every character a query reads as more than itself, so a value cannot change the query. The server's message for a query it cannot read quotes part of it, and the `StoreException` carries that message, so a part written by hand with a value in it can take the value to a log: one more reason to use the helpers.

- `SessionIndex::tag(...$values)` matches a tag field that holds one of the values, whole and in its case. An empty value, a value that is not UTF-8 and one with a control character other than tab, line feed, vertical tab, form feed and carriage return are refused with an `InvalidArgumentException`: no query matches them.
- `SessionIndex::text($value)` matches a text field that holds every word of the value, in any order and case. It splits the value into words as the server splits a stored text; a value without a word, only spaces or punctuation, is refused.
- `SessionIndex::range($min, $max)` matches a numeric field from `$min` to `$max`, both included; `null` leaves an end open. `INF` and `NAN` are refused.

The helpers write values only. A prefix or fuzzy match (`smi*`, `%smth%`) is RediSearch syntax a query may hold for words of its own; in a value given to `text()`, `*` and `%` split words, as they do in a stored text.

## Results

```php
$index->count($query);                                      // how many sessions the query finds
$page = $index->search($query, limit: 20, offset: 40, sortBy: 'last_used', ascending: false);
$page->total;                                               // every session the query finds
\count($page);                                              // the hits on this page
foreach ($page as $hit) {
    $hit->id;                                               // the session's id
    $hit->attributes;                                       // as RealtimeSession::all() reads them
    $hit->created;                                          // Unix seconds, or null
    $hit->lastUsed;
    $hit->moving;                                           // true under the old id of an id change
}
$ids = $index->ids($query, limit: 100);                     // the ids alone
while ([] !== $ids = $index->ids($query, limit: 100)) {     // every session the query finds, ended
    array_map($store->end(...), $ids);
}
```

`search()` and `ids()` answer one page, 10 hits by default: `limit` sets its size and `offset` where it starts. `ids()` answers the same page as `search()` without the values. An entry the index still holds for a key that is gone takes its place on a page and is left out, so a page can hold fewer hits than `limit`, even none, while later pages hold more; `count()` counts such an entry. Redis 8.10 keeps one when a key is renamed onto another key the index holds, which the store never does. To end every session a query finds, ask for the ids again until none is left, as the loop does with `SessionStoreInterface::end()`: an ended session is no hit, so each round ends the next page. A hit's attributes are what the session reads, objects rebuilt by the store's converters. A session whose id is being changed is a hit under its old id, with `moving` true (see [What a search sees](#what-a-search-sees)). `sortBy` names a field; without it the order is the server's. `limit` is at least 1, and `offset` is not negative.

A search of an index that is missing makes it first ([Making the index](#making-the-index)). It throws a `StoreException` that names `realtime-session:index:create` when its Redis user may not make the index or the index of its name was made otherwise, one that says Redis is out of memory when a full server does not make it, one that says the index went missing again when it is taken away after two makings, and an `IndexNotReadyException` when the server is still building the index after five seconds in all, or has stopped building it. An empty query throws an `InvalidArgumentException`; `*` finds every session.

## What a search sees

- A write is found at once: the server indexes it in the same step. An ended session leaves the index at once, an expired one as Redis removes it.
- A session whose id is being changed, at a login say, is found under its old id, for a moment under both; ending either id ends it. The change keeps the session's document aside under the old id until the new id has it ([How it works](../README.md#how-it-works)): that copy is a hit under the old id, with `moving` true, and for a moment within the request that changes the id the new id is a hit too, and the session is counted twice. Ending the old id ends the new one as well. Ending the new one leaves the copy a hit under the old id, though the old id is ended: until the change's last step, a moment later, when the session has arrived under the new id; when it had not yet, the change stops there, and the copy is found until the next request on the old id settles it, or it expires, four minutes at most. When the request that changes the id dies between the steps, the copy is found as long.
- A session left out for a value of another type than its field is not found by any query, `*` included.
- Ending a session signs its browser out, but a remember-me cookie signs it in again on a new session; Symfony ends those itself, on a changed password say.

## The server

- The search module comes with Redis 8 and its official images. It indexes database 0 only: on a store that uses another database, every call of the index throws a `StoreException`.
- On a Redis Cluster, the index is made through one node and covers the sessions of every master; any node answers for all of them.
- The application's user searches with `+ft.search` and waits for a build with `+ft.info`; with `+ft.create`, which is for a server of this application alone, its searches make a missing index. The deploy's user needs `FT.CREATE`, `FT.DROPINDEX`, `FT.INFO`, `FT._LIST` and read rights on the sessions' keys: [docs/server.md](server.md#searching-sessions).
- The server stops a search after `search-timeout`, 500 ms by default. Under `search-on-timeout return`, its default, it then answers the hits found so far as if they were all, a count too low and a page that misses sessions, and nothing says so. Set `search-on-timeout fail`: a search that runs out of time then throws a `StoreException`. Under `fail`, Redis 8.12 lets some searches run past the limit and answers them in full, where 8.10 throws; under `return`, both cut them short.
- A server past its `maxmemory`, a full one under `noeviction` say, answers a search under `search-on-oom return`, its default on Redis 8.10 and 8.12, with no hits at all: a count of 0 and an empty page, and nothing says so; on a Redis Cluster one full master is enough for a count too low. An operator then reads "0 sessions" for a user who has some, and ends none of them. Set `search-on-oom fail`, as `search-on-timeout fail`: such a search then throws a `StoreException` with the server's `SEARCH_OOM`, on both versions, on a cluster too. A full server does not make a missing index: under either setting, the search throws a `StoreException` that says Redis is out of memory, with the server's OOM error, until the server has room; the first search after that makes it.
- The index lives in the server's memory beside the sessions and counts toward `maxmemory`, so under `noeviction` a full server refuses writes sooner. A server that runs out of memory while it builds an index stops building it for good: `create` fails, every search throws until `create` makes the index anew, and `status` exits with 3. Measured on a test machine with 5000 sessions and three fields, a tag, a text and a number, it took 0.6 to 0.7 KB a session, and an `update()` took about 19 µs more of the server's time on Redis 8.12 and 31 µs more on 8.10, on about 110 µs without the index, whichever value it changed; seen from PHP across a local network, about 2 % more.

## Without the framework

```php
use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;

$fields = [
    'user_id' => IndexField::tag('user_id'),
    'name' => IndexField::text(['profile', 'name']),
    'last_used' => IndexField::lastUsed(sortable: true),
];

// at deploy, through the user that may make the index, on the same prefix
$deploy = new SessionIndex(new RedisJsonSessionStore($functionsRedis, prefix: 'app-session'), $fields);
$deploy->create();
while (($status = $deploy->status())->building) {
    usleep(100_000);
}
if ($status->isReady()) {
    $deploy->dropOthers();
}

// in the admin, through the application's own store
$index = new SessionIndex($store, $fields);
$index->count('@user_id:'.SessionIndex::tag($userId));
```

`IndexField::tag()`, `text()` and `numeric()` take a path and whether the field is sortable; `IndexField::created()` and `lastUsed()` take only the latter. `SessionIndex` takes the store, the fields by name, the name the index's name begins with, and the key the attributes are kept under, `_sf2_attributes` as `RealtimeAttributeBag` keeps them. `status()` answers an `IndexStatus`: whether the index exists, how it differs, whether it is still reading and how far, the server's words for why it stopped reading (`buildFailure`, `OOM failure` say), how many sessions it holds and how often one was left out, and the indexes of the same name made from other fields of this store's sessions; `isReady()` says whether it exists as configured and has read them all. `drop()` drops them all and keeps the sessions, but not under an index someone else made `TEMPORARY` ([Making the index](#making-the-index)). A `SessionHit` carries `moving`, true for the copy an id change keeps aside under the old id.
