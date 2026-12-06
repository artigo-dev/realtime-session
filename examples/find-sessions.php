<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/*
 * Finds sessions by the values they hold, through a RediSearch index of the
 * session documents. Five sessions are written as requests write them, the
 * index is made and reads them, and then an admin page asks its questions:
 * each query is printed with what it found.
 *
 *   docker run -d --name example-redis -p 127.0.0.1:6390:6379 redis:8.12
 *   REDIS_DSN=redis://127.0.0.1:6390 php examples/find-sessions.php
 *
 * REDIS_DSN names a Redis 8.10 or later server with RedisJSON and the search
 * module, as the official images have them, on database 0, the only one
 * RediSearch indexes. The example writes keys under "example-session:" only
 * and deletes them and its index at the end; the package's function library,
 * which the store loads when it is missing, stays on the server.
 */

use Artigo\Session\RealtimeSession;
use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\SessionHit;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\StorableInterface;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\RedisJsonSessionStore;

require __DIR__.'/../vendor/autoload.php';

// a class of the application, which the session stores as its fields
final class Money implements StorableInterface
{
    public function __construct(
        public readonly int $amount,
        public readonly string $currency,
    ) {
    }

    public function toSession(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency];
    }

    public static function fromSession(array $data): static
    {
        if (!is_int($data['amount'] ?? null) || !is_string($data['currency'] ?? null)) {
            throw new InvalidArgumentException('That is no sum of money.');
        }

        return new self($data['amount'], $data['currency']);
    }
}

$dsn = getenv('REDIS_DSN');
$parts = is_string($dsn) ? parse_url($dsn) : false;

if (!is_array($parts) || 'redis' !== ($parts['scheme'] ?? null) || !isset($parts['host'])) {
    fwrite(\STDERR, <<<'TEXT'
        Set REDIS_DSN to redis://[[user:]password@]host[:port], a Redis 8.10 or later server of your own, say:

          docker run -d --name example-redis -p 127.0.0.1:6390:6379 redis:8.12
          REDIS_DSN=redis://127.0.0.1:6390 php examples/find-sessions.php

        TEXT);

    exit(1);
}

$redis = new Redis();

try {
    $redis->connect($parts['host'], $parts['port'] ?? 6379, 2.0);

    if (isset($parts['pass'])) {
        $password = rawurldecode($parts['pass']);
        $redis->auth('' !== ($parts['user'] ?? '') ? [rawurldecode($parts['user']), $password] : $password);
    }

    $modules = strtolower((string) json_encode($redis->rawCommand('MODULE', 'LIST')));
} catch (RedisException $e) {
    // the DSN stays out: it may hold a password
    fwrite(\STDERR, sprintf("The server of REDIS_DSN cannot be used: %s\n", $e->getMessage()));

    exit(1);
}

if (!str_contains($modules, 'search') || !in_array(trim($parts['path'] ?? '', '/'), ['', '0'], true)) {
    fwrite(\STDERR, "REDIS_DSN must name database 0 of a server with the search module, as Redis 8's official images have it.\n");

    exit(1);
}

$prefix = 'example-session';
// a store per session, as a request has one
$store = static fn (): RedisJsonSessionStore => new RedisJsonSessionStore($redis, prefix: $prefix, lifetime: 600);
$open = static function (string $id = '') use ($store): RealtimeSession {
    $storage = new RealtimeSessionStorage($store());
    $storage->setId($id);

    return new RealtimeSession($storage);
};
$index = new SessionIndex($store(), [
    'user_id' => IndexField::tag('user_id'),
    'roles' => IndexField::tag('roles'),
    // a key inside the attribute "profile"
    'name' => IndexField::text(['profile', 'name']),
    // a field of the stored Money
    'amount' => IndexField::numeric(['price', 'amount']),
    'visits' => IndexField::numeric('visits', sortable: true),
    'last_used' => IndexField::lastUsed(),
]);
$sweep = static function () use ($redis, $prefix): void {
    $cursor = null;

    do {
        foreach ($redis->scan($cursor, $prefix.':*', 100) ?: [] as $key) {
            $redis->del($key);
        }
    } while ($cursor > 0);
};

try {
    $index->drop();
    $sweep();
    // the name the example gives each session, by its id
    $names = [];

    // name => [user, roles, full name, price, visits]
    foreach ([
        'alice at work' => ['alice', ['ROLE_USER', 'ROLE_ADMIN'], 'Alice Smith', new Money(1999, 'EUR'), 12],
        'alice at home' => ['alice', ['ROLE_USER'], 'Alice Smith', null, 3],
        'bob' => ['bob', ['ROLE_USER'], 'Bob Stone', new Money(500, 'EUR'), 7],
        'carol' => ['carol', ['ROLE_USER'], 'Carol Smith-Jones', null, 1],
        'a guest' => [null, [], null, null, 0],
    ] as $name => [$user, $roles, $fullName, $price, $visits]) {
        $session = $open();
        $session->set('visits', $visits);

        if (null !== $user) {
            $session->set('user_id', $user);
            $session->set('roles', $roles);
            // a value inside an attribute, by its path
            $session->update(['profile', 'name'], static fn (): ?string => $fullName);
        }

        if (null !== $price) {
            $session->set('price', $price);
        }

        $session->save();
        $names[$session->getId()] = $name;
    }

    // at deploy: the server reads every key of database 0 in the background
    $index->create();

    while (($status = $index->status())->building) {
        usleep(10_000);
    }

    printf("the index has read %d sessions\n", $status->sessions);

    // the names of the sessions found, in their order
    $named = static function (string ...$ids) use ($names): string {
        $found = array_map(static fn (string $id): string => $names[$id] ?? 'another session', $ids);
        sort($found);

        return implode(', ', $found);
    };

    $alice = '@user_id:'.SessionIndex::tag('alice');
    printf("alice: %d sessions\n", $index->count($alice));
    printf("bob or carol: %s\n", $named(...$index->ids('@user_id:'.SessionIndex::tag('bob', 'carol'))));
    printf("admins: %s\n", $named(...$index->ids('@roles:'.SessionIndex::tag('ROLE_ADMIN'))));
    printf("\"smith\" in the name: %s\n", $named(...$index->ids('@name:'.SessionIndex::text('smith'))));
    printf("5 visits or more: %s\n", $named(...$index->ids('@visits:'.SessionIndex::range(5, null))));
    printf("a price of 10.00 or more: %s\n", $named(...$index->ids('@amount:'.SessionIndex::range(1000, null))));
    printf("used in the last hour: %d sessions\n", $index->count('@last_used:'.SessionIndex::range(time() - 3600, null)));
    // side by side both match, "-" turns one part round, "|" lets either side match
    printf("\"smith\" but not alice, or bob: %s\n", $named(...$index->ids('@name:'.SessionIndex::text('smith').' -'.$alice.' | @user_id:'.SessionIndex::tag('bob'))));

    echo "by visits, most first, two a page:\n";

    for ($offset = 0; [] !== ($page = $index->search('*', limit: 2, offset: $offset, sortBy: 'visits', ascending: false))->hits; $offset += 2) {
        printf("  %s\n", implode(', ', array_map(static fn (SessionHit $hit): string => sprintf('%s (%s)', $names[$hit->id] ?? 'another session', json_encode($hit->attributes['visits'] ?? null)), $page->hits)));
    }

    printf("  %d sessions in all\n", $page->total);

    // a hit's attributes are what the session reads: the Money comes back
    foreach ($index->search('@amount:'.SessionIndex::range(1000, null))->hits as $hit) {
        $price = $hit->attributes['price'] ?? null;
        printf("the price of %s: %s\n", $names[$hit->id] ?? 'another session', $price instanceof Money ? sprintf('%s %.2f', $price->currency, $price->amount / 100) : 'none');
    }

    // a write is found at once
    $bob = (string) array_search('bob', $names, true);
    $open($bob)->update(['price', 'amount'], static fn (mixed $amount): int => (is_int($amount) ? $amount : 0) + 1000);
    printf("after bob's price went up, a price of 10.00 or more: %s\n", $named(...$index->ids('@amount:'.SessionIndex::range(1000, null))));

    // a value from a request: tag() escapes it, so it cannot change the query
    $hostile = 'nobody} | @user_id:{alice';
    printf("a hostile user id through tag(): %d sessions\n", $index->count('@user_id:'.SessionIndex::tag($hostile)));
    printf("the same, written into the query by hand: %d sessions\n", $index->count('@user_id:{'.$hostile.'}'));

    // where alice is signed in, ended: ids() answers a page, so it is asked
    // again until no session is left
    $ended = 0;

    while ([] !== $ids = $index->ids($alice, limit: 100)) {
        array_map($store()->end(...), $ids);
        $ended += count($ids);
    }

    printf("ended alice's %d sessions; alice now: %d sessions\n", $ended, $index->count($alice));
} finally {
    $index->drop();
    $sweep();
}

echo "the index and the sessions are gone\n";
