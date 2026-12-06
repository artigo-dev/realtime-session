# Configuration, services and commands

[← Back to the README](../README.md)

## Configuration

```yaml
realtime_session:
    # The Redis server: redis://[[user:]password@]host[:port][/database],
    # or the seeds of a cluster: redis://host:port,host:port?cluster=1
    dsn: ~
    # The id of a \Redis or \RedisCluster service without a key prefix, in place of "dsn"
    client: ~
    # The server a waiter listens on for a lock's release, on a connection of its own;
    # by default the server of "dsn", the first seed of a cluster;
    # with "client" and none, waiters poll the lock
    subscriber_dsn: ~
    # The prefix of every key, without braces
    prefix: session
    # Seconds a session lives after its last write or touch; left unset, as
    # here, framework.session.gc_maxlifetime, else 1440. A null is refused.
    # lifetime: 1440
    lock:
        # Milliseconds a value lock lives when its holder never gives it back
        lifetime: 5000
        # Milliseconds a call waits at most while another request holds a lock
        # in its way; then a read or a write goes ahead, and getLocked() and
        # update() throw
        wait: 10000
    # The Monolog channel the store and the storage log to; by default the "logger" service
    logger_channel: ~
    # A RediSearch index of the sessions (see docs/search.md); none without it
    index:
        # What the index's name begins with, unique on the server; by default "<prefix>:index"
        name: ~
        # The fields a query reads, by the names it calls them
        fields:
            # an attribute's value
            user_id:
                # an attribute's name, or a list of keys that leads into one
                path: user_id
                # tag, text or numeric
                type: tag
                sortable: false
            # the session's creation and last use, without a path
            last_used: { sortable: true }
```

Exactly one of `dsn` and `client` is set. A DSN takes the options `timeout` and `read_timeout`, in seconds, and `cluster`, `0` or `1`. `timeout` bounds the connect and is 2 by default; `read_timeout` bounds the wait for each reply and is `timeout` by default, on a single server as on a cluster, so a server that stops answering fails the call instead of holding the request; `0` leaves it to PHP's `default_socket_timeout`. A user name or password with a reserved character is percent-encoded, an IPv6 address is written in brackets. As in Symfony's own Redis DSNs, `redis://app:@host` signs in as the user `app` with an empty password, which the server refuses unless `app` takes none; a password without a user, or with the user `default`, signs in as the default user. TLS and anything else a DSN cannot say take a client service of the application's own, named by `client`.

`index` is on once it is set, with at least one field, and `enabled: false` under it turns it off. `name` is unique on the server: an index whose name begins with it over another application's sessions is not this one's to drop ([Making the index](search.md#making-the-index)). A field takes `path`, `type` (`tag` by default) and `sortable`; `created` and `last_used` take no path and read the session's times ([Finding sessions](search.md#fields)). Without `index` there is neither the index service nor its commands, and nothing of the store changes.

From `framework.session` the bundle reads the cookie: `name`, `cookie_lifetime`, `cookie_path`, `cookie_domain`, `cookie_secure` (`auto` follows the request's scheme), `cookie_httponly` and `cookie_samesite`, and `gc_maxlifetime` when `lifetime` is not set. `handler_id` and `save_path` set up PHP's session handler, and `storage_factory_id` another storage: with one of them set, the container build stops with an `InvalidConfigurationException`. Symfony's own storages are the exception: in place of the native one and of the file-based test storage, `session.storage.factory.mock_file`, the bundle puts its own (see [Tests and the profiler](#tests-and-the-profiler)). Without `framework.session`, the store and the commands stay and the session layer is left out.

## Services

| Service | |
|---|---|
| `realtime_session.store`, also `Artigo\Session\Store\SessionStoreInterface` | the store; not shared, every session gets one of its own |
| `realtime_session.client` | the connection of `dsn`, or an alias of `client` |
| `realtime_session.subscriber_factory` | opens the connection a waiter listens on, a new one for each wait |
| `realtime_session.storage_factory` | `session.storage.factory` names it |
| `realtime_session.session_factory` | `session.factory` names it |
| `realtime_session.session_listener` | `session_listener` names it |
| `realtime_session.converter.authentication_exception` | stores the error of a failed login (see [Values and objects](values.md)); there when symfony/security-core is installed |
| `realtime_session.index`, also `Artigo\Session\Search\SessionIndex` | searches the sessions (see [Finding sessions](search.md)); there when `index` is on |

The store is given every service tagged `realtime_session.converter` (`RealtimeSessionBundle::CONVERTER_TAG`), highest priority first. A service that implements `Artigo\Session\ConverterInterface` gets the tag by autoconfiguration; without autoconfiguration, tag it by hand. The bundle's own converter has the priority -100, so a converter of the application for the same classes comes before it.

A store is one holder of locks, so no two sessions share one. The listener gives back, when the request terminates, every lock a session took after it was saved, by a listener of `kernel.terminate` say. A long-running worker never hands the locks of one request to the next: the listener carries the `kernel.reset` tag and gives back, between two requests, every lock the request left, and the store forgets what it learnt of the request's ids. Symfony's test session listener and the `session:clear` command, which clears PHP's session handler, are removed.

## Tests and the profiler

`KernelBrowser::getSession()` answers the application's session, and `loginUser()` signs the browser in through it. Symfony's file-based test storage, which Symfony's recipe sets for the test environment (`storage_factory_id: session.storage.factory.mock_file` under `when@test`), is replaced by this package's storage: the setting may stay, and nothing is written to the cache directory. An application's tests that use the session therefore run on Redis: the test environment needs a server, named by `dsn` or `client` as in the other environments, and its sessions are real ones there, which expire as any other.

In debug, the profiler's request panel shows where the session was used, and from Symfony 8.3 on its values, without making a page that did not use it private. Symfony 8.2 reads the session for the panel only after the response listener saved it, and shows no values then.

## Commands

```
bin/console realtime-session:functions:load [--dsn=...]
bin/console realtime-session:functions:prune [--dsn=...]
```

`load` loads this version's function library (see [Server](server.md)) on the server, every master of a cluster, and prints its name. `prune` deletes every other library of this package on the server, those of the other applications on it too, and prints each one it deleted: run it only once every application on the server runs this version, or leave the old libraries. `--dsn` names the same server for a user that may load or delete functions, so the application's own user need not.

With `index` on, three more:

```
bin/console realtime-session:index:create [--dsn=...] [--dry-run]
bin/console realtime-session:index:status [--dsn=...]
bin/console realtime-session:index:drop [--dsn=...]
```

A search makes the session index itself when it is missing, where the application's Redis user may run `FT.CREATE` ([The index made by a search](server.md#the-index-made-by-a-search)); elsewhere `create` makes it, at deploy and whenever the server has lost it. While the server builds it, a search waits five seconds at most and then throws ([Making the index](search.md#making-the-index)). `create` builds it at deploy, before traffic, where it is missing, made from other fields or stopped before it was built, waits until the server has read every key of database 0 and drops the index of earlier fields; when the server stops reading, out of memory say, it exits with 1 and drops none, and every search throws until `create` has run again. `status` exits with 0 when the index exists as configured, 1 when it is missing, 2 when it was made from other fields and 3 when the server stopped building it; `drop` drops it and keeps the sessions, but not under an index someone else made `TEMPORARY`, which `FT.INFO` does not show ([Making the index](search.md#making-the-index)). `--dsn` names the same server for the user that may make and drop indexes.

## Without the framework

```php
use Artigo\Session\Converter\AuthenticationExceptionConverter;
use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;

$redis = new \Redis();
$redis->connect('127.0.0.1', 6379);

$storageFactory = new RealtimeSessionStorageFactory(
    // a store per session: one store is one holder of locks
    static fn (): RedisJsonSessionStore => new RedisJsonSessionStore(
        $redis,
        prefix: 'app-session',
        lifetime: 1440,
        // the converter of docs/values.md, and the one of a failed login
        converters: [new IntervalConverter(), new AuthenticationExceptionConverter()],
    ),
    name: 'APPSESSID',
);
$sessionFactory = new RealtimeSessionFactory($requestStack, $storageFactory);
```

`RealtimeSessionListener` takes the place of Symfony's session listener: it looks up `session_factory` (and optionally `logger`, `request_stack` and `session_collector`) in the container it is given, takes the cookie options as Symfony's `session.storage.options` names them, and subscribes to the kernel's request, response and terminate events. In a long-running process, call its `reset()` between two requests.

A `SessionIndex` takes a store and its fields: [Finding sessions](search.md#without-the-framework).
