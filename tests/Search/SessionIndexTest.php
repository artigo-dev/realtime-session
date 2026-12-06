<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Search;

use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\IndexNotReadyException;
use Artigo\Session\Search\SearchResult;
use Artigo\Session\Search\SessionHit;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\Money;
use Artigo\Session\Tests\Store\SpyRedis;
use Artigo\Session\Tests\Store\Suit;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The index on a real server: which value each field reads, what a query
 * finds, what it answers, and the index's own life.
 */
final class SessionIndexTest extends IndexTestCase
{
    /**
     * Sessions enough that a search right after the index is made finds part
     * of them.
     */
    private const SESSIONS = 3_000;

    /**
     * Sessions enough that the server takes a second or so to build the index.
     */
    private const BUILD_SESSIONS = 20_000;

    public function testAFieldReadsTheAttributeItNames(): void
    {
        $alice = $this->liveId(['user_id' => 'alice']);
        $this->liveId(['user_id' => 'bob']);
        // the same name beside the attributes, at the document's top
        $this->store()->set(self::unusedId(), ['user_id'], 'alice');
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        self::assertSame([$alice], $index->ids('@user_id:'.SessionIndex::tag('alice')));
    }

    public function testANameWithDotsIsTheNameOfOneAttribute(): void
    {
        $id = $this->liveId(['_security.last_username' => 'alice', '_security' => ['last_username' => 'bob']]);
        $index = $this->index(['last' => IndexField::tag('_security.last_username')]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@last:'.SessionIndex::tag('alice')));
        self::assertSame(0, $index->count('@last:'.SessionIndex::tag('bob')));
    }

    public function testAListOfKeysLeadsIntoTheAttribute(): void
    {
        $id = $this->liveId(['account' => ['profile' => ['name' => 'Alice Smith']], 'name' => 'Bob Smith']);
        $index = $this->index(['name' => IndexField::text(['account', 'profile', 'name'])]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@name:'.SessionIndex::text('smith')));
    }

    public function testAFieldOfAStoredObjectIsReadAsAnyMapsKey(): void
    {
        $cheap = $this->liveId(['price' => new Money(500, 'EUR')]);
        $dear = $this->liveId(['price' => new Money(2_500, 'EUR')]);
        $index = $this->index(['amount' => IndexField::numeric(['price', 'amount']), 'currency' => IndexField::tag(['price', 'currency'])]);
        self::ready($index);

        self::assertSame([$dear], $index->ids('@amount:'.SessionIndex::range(1_000, null)));
        self::assertSame(2, $index->count('@currency:'.SessionIndex::tag('EUR')));
        self::assertSame([$cheap], $index->ids('@amount:'.SessionIndex::range(null, 500)));
    }

    /**
     * Names the store writes escaped or quoted in its paths.
     *
     * @return iterable<string, array{string}>
     */
    public static function awkwardNames(): iterable
    {
        yield 'the class key' => ['__class'];
        yield 'more underscores' => ['____class'];
        yield 'a double quote' => ['say "hi"'];
        yield 'a backslash' => ['back\\slash'];
        yield 'a backslash before a quote' => ['a\\"b'];
        yield 'a dot' => ['a.b'];
        yield 'brackets' => ['x[0]'];
        yield 'a dollar' => ['$'];
        yield 'a space' => ['with space'];
        yield 'a single quote' => ["it's"];
        yield 'unicode' => ['zürich 日本'];
        yield 'digits' => ['0'];
    }

    /**
     * A key the store escapes or quotes is read where the store wrote it, as
     * the attribute's name and as a key below it.
     */
    #[DataProvider('awkwardNames')]
    public function testANameTheStoreQuotesIsReadWhereTheStoreWroteIt(string $name): void
    {
        $id = self::unusedId();
        $store = $this->store();
        $store->set($id, ['_sf2_attributes', $name], 'top');
        // by path, so a key of digits is a map's key and not a list's position
        $store->set($id, ['_sf2_attributes', 'nested', $name], 'inner');
        $index = $this->index(['top' => IndexField::tag($name), 'inner' => IndexField::tag(['nested', $name])]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@top:'.SessionIndex::tag('top')));
        self::assertSame([$id], $index->ids('@inner:'.SessionIndex::tag('inner')));
        self::assertSame('top', $this->session($id)->get($name));
    }

    /**
     * The built-in fields read the times the store keeps: "created" its
     * first write, "last_used" its last write or touch.
     */
    public function testTheBuiltInFieldsReadTheSessionsTimes(): void
    {
        $id = self::unusedId();
        $other = self::unusedId();
        $this->plant($id, ['_meta' => ['c' => 100, 'u' => 200], '_sf2_attributes' => ['a' => 'x']]);
        $this->plant($other, ['_meta' => ['c' => 200, 'u' => 300], '_sf2_attributes' => ['a' => 'y']]);
        $index = $this->index(['created' => IndexField::created(), 'last_used' => IndexField::lastUsed(true)]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@created:'.SessionIndex::range(100, 100)));
        self::assertSame([$id], $index->ids('@last_used:'.SessionIndex::range(200, 200)));
        self::assertSame([$other], $index->ids('@created:'.SessionIndex::range(200, 200)));
        $hits = $index->search('*', sortBy: 'last_used')->hits;
        self::assertSame([[$id, 100, 200], [$other, 200, 300]], array_map(static fn (SessionHit $hit): array => [$hit->id, $hit->created, $hit->lastUsed], $hits));
    }

    /**
     * A session the store wrote carries the server's times, in seconds.
     */
    public function testASessionsTimesAreTheServersSeconds(): void
    {
        $before = $this->serverTime();
        $id = $this->liveId(['a' => 'x']);
        $after = $this->serverTime();
        $index = $this->index(['created' => IndexField::created(), 'last_used' => IndexField::lastUsed()]);
        self::ready($index);

        $hit = $index->search('@created:'.SessionIndex::range($before, $after).' @last_used:'.SessionIndex::range($before, $after))->hits[0] ?? null;

        self::assertNotNull($hit);
        self::assertSame($id, $hit->id);
        self::assertGreaterThanOrEqual($before, $hit->created);
        self::assertLessThanOrEqual($after, $hit->lastUsed);
    }

    public function testATagMatchesTheWholeValueInItsCase(): void
    {
        $lower = $this->liveId(['user_id' => 'alice']);
        $this->liveId(['user_id' => 'Alice']);
        $this->liveId(['user_id' => 'alice smith']);
        $this->liveId(['user_id' => 'alice,bob']);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        self::assertSame([$lower], $index->ids('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame(1, $index->count('@user_id:'.SessionIndex::tag('alice,bob')));
    }

    /**
     * A list of strings holds one tag each; true and false are tags too.
     */
    public function testAListOfStringsAndABooleanAreTags(): void
    {
        $admin = $this->liveId(['roles' => ['ROLE_USER', 'ROLE_ADMIN'], 'beta' => true]);
        $this->liveId(['roles' => ['ROLE_USER'], 'beta' => false]);
        $index = $this->index(['roles' => IndexField::tag('roles'), 'beta' => IndexField::tag('beta')]);
        self::ready($index);

        self::assertSame([$admin], $index->ids('@roles:'.SessionIndex::tag('ROLE_ADMIN')));
        self::assertSame(2, $index->count('@roles:'.SessionIndex::tag('ROLE_USER')));
        self::assertSame([$admin], $index->ids('@beta:'.SessionIndex::tag('true')));
    }

    /**
     * A text matches word for word, in any case, without stemming and
     * without stop words.
     */
    public function testATextMatchesItsWordsAsWritten(): void
    {
        $running = $this->liveId(['note' => 'Running shoes']);
        $band = $this->liveId(['note' => 'The Who']);
        $index = $this->index(['note' => IndexField::text('note')]);
        self::ready($index);

        self::assertSame([$running], $index->ids('@note:'.SessionIndex::text('running')));
        self::assertSame([$running], $index->ids('@note:'.SessionIndex::text('SHOES RUNNING')));
        self::assertSame(0, $index->count('@note:'.SessionIndex::text('run')));
        self::assertSame([$band], $index->ids('@note:'.SessionIndex::text('the')));
    }

    public function testANumericFieldIsMatchedByRange(): void
    {
        $ids = [];

        foreach ([5, 10, 15, 2.5] as $visits) {
            $ids[(string) $visits] = $this->liveId(['visits' => $visits]);
        }

        $index = $this->index(['visits' => IndexField::numeric('visits')]);
        self::ready($index);

        self::assertSame(2, $index->count('@visits:'.SessionIndex::range(10, null)));
        self::assertSame(3, $index->count('@visits:'.SessionIndex::range(null, 10)));
        self::assertSame([$ids['2.5']], $index->ids('@visits:'.SessionIndex::range(2.5, 2.5)));
        self::assertSame(4, $index->count('@visits:'.SessionIndex::range(null, null)));
    }

    /**
     * A query reads as of dialect 2, whatever the server's default: parts
     * side by side bind tighter than "|", and "-" turns round one part.
     */
    public function testAQueryReadsAsOfDialectTwo(): void
    {
        $both = $this->liveId(['a' => 'x', 'b' => 'y']);
        $third = $this->liveId(['c' => 'z']);
        $first = $this->liveId(['a' => 'x', 'c' => 'z']);
        $this->liveId(['b' => 'y']);
        $index = $this->index(['a' => IndexField::tag('a'), 'b' => IndexField::tag('b'), 'c' => IndexField::tag('c')]);
        self::ready($index);
        $a = '@a:'.SessionIndex::tag('x');
        $b = '@b:'.SessionIndex::tag('y');
        $c = '@c:'.SessionIndex::tag('z');
        $expected = [$both, $third, $first];
        sort($expected);
        $found = $index->ids($a.' '.$b.' | '.$c);
        sort($found);

        self::assertSame($expected, $found);
        self::assertSame([$first], $index->ids('-'.$b.' '.$a));
    }

    public function testASearchIsSortedByAFieldEitherWay(): void
    {
        $ids = [];

        foreach (['b' => 20, 'a' => 30, 'c' => 10] as $name => $visits) {
            $ids[$name] = $this->liveId(['name' => $name, 'visits' => $visits]);
        }

        $index = $this->index(['name' => IndexField::tag('name', true), 'visits' => IndexField::numeric('visits', true)]);
        self::ready($index);

        self::assertSame([$ids['c'], $ids['b'], $ids['a']], $index->ids('*', sortBy: 'visits'));
        self::assertSame([$ids['a'], $ids['b'], $ids['c']], $index->ids('*', sortBy: 'visits', ascending: false));
        self::assertSame([$ids['a'], $ids['b'], $ids['c']], $index->ids('*', sortBy: 'name'));
        self::assertSame([$ids['a'], $ids['b'], $ids['c']], array_map(static fn (SessionHit $hit): string => $hit->id, $index->search('*', sortBy: 'visits', ascending: false)->hits));
    }

    public function testAPageHoldsTheHitsFromItsOffsetAndTheTotalOfAll(): void
    {
        $ids = [];

        for ($visits = 1; $visits <= 5; ++$visits) {
            $ids[] = $this->liveId(['visits' => $visits]);
        }

        $index = $this->index(['visits' => IndexField::numeric('visits', true)]);
        self::ready($index);

        $page = $index->search('*', 2, 2, 'visits');

        self::assertSame(5, $page->total);
        self::assertCount(2, $page);
        self::assertSame([$ids[2], $ids[3]], array_map(static fn (SessionHit $hit): string => $hit->id, iterator_to_array($page)));
        self::assertSame([$ids[4]], $index->ids('*', 2, 4, 'visits'));
        self::assertSame([], $index->ids('*', 2, 5, 'visits'));
    }

    /**
     * A hit's attributes are what the session itself reads: objects rebuilt,
     * escaped keys as written, the flashes and the metadata left out.
     */
    public function testAHitHoldsTheAttributesAsTheSessionReadsThem(): void
    {
        $attributes = [
            'user_id' => 'alice',
            'price' => new Money(1_999, 'EUR'),
            'suit' => Suit::Hearts,
            'since' => new \DateTimeImmutable('2026-07-06 12:00:00.123456', new \DateTimeZone('Europe/Vienna')),
            '__class' => 'not a class',
            'binary' => "\xff\xfe",
            'list' => [1, 2.5, null, true],
        ];
        $session = $this->session();

        foreach ($attributes as $name => $value) {
            $session->set($name, $value);
        }

        $session->getFlashBag()->add('notice', 'Saved.');
        $session->save();
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        $result = $index->search('@user_id:'.SessionIndex::tag('alice'));

        self::assertSame(1, $result->total);
        $hit = $result->hits[0] ?? null;
        self::assertNotNull($hit);
        self::assertSame($session->getId(), $hit->id);
        self::assertEquals($attributes, $hit->attributes);
        self::assertEquals($this->session($session->getId())->all(), $hit->attributes);
        self::assertSame(Suit::Hearts, $hit->attributes['suit']);
    }

    /**
     * Attributes that are no map, written past the store, read as none, as
     * RealtimeAttributeBag::all() reads them.
     */
    public function testAHitOfAttributesThatAreNoMapHoldsNone(): void
    {
        $number = self::unusedId();
        $boolean = self::unusedId();
        $this->plant($number, ['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => 42]);
        $this->plant($boolean, ['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => true]);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $found = [];

        foreach ($index->search('*') as $hit) {
            $found[$hit->id] = $hit->attributes;
        }

        ksort($found);
        $expected = [$number => [], $boolean => []];
        ksort($expected);
        self::assertSame($expected, $found);
    }

    /**
     * A JSON key of the prefix whose braces hold no session id, written by
     * hand say, is counted by the server but is no hit.
     */
    public function testAKeyWithoutASessionIdIsNoHit(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);

        foreach (['short', 'twenty-two characters, and more', str_repeat('a', 129)] as $notAnId) {
            $this->plant($notAnId, ['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => ['user_id' => 'alice']]);
        }

        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $query = '@user_id:'.SessionIndex::tag('alice');

        self::assertSame(4, $index->count($query));
        self::assertSame([$id], $index->ids($query));
        self::assertSame([$id], array_map(static fn (SessionHit $hit): string => $hit->id, $index->search($query)->hits));
    }

    /**
     * An entry the index keeps for a key that is gone, which Redis 8.10
     * leaves when a key is renamed onto another key the index holds: ids()
     * does not answer it, so the README's loop that ends a user's sessions
     * ends. A session without the value ids() loads is answered all the same;
     * count() counts the entry.
     */
    public function testAnEntryOfAKeyThatIsGoneIsNoId(): void
    {
        $live = [$this->liveId(['user_id' => 'alice']), $this->liveId(['user_id' => 'alice'])];
        $bare = self::unusedId();
        $this->plant($bare, ['_sf2_attributes' => ['user_id' => 'alice']]);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        // the copy an id change keeps aside, and a document renamed onto it
        // by hand, past the store
        $gone = self::unusedId();
        $moving = $this->prefix.':{'.$gone.'}:moving';
        $this->plant($gone, ['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => ['user_id' => 'alice']]);
        self::assertTrue($this->redis->rawCommand('JSON.SET', $moving, '$', '{"_meta":{"c":1,"u":2},"_sf2_attributes":{"user_id":"alice"}}'));
        self::assertTrue($this->redis->rename($this->prefix.':{'.$gone.'}', $moving));
        self::assertSame(1, $this->redis->del($moving));
        $query = '@user_id:'.SessionIndex::tag('alice');
        $entries = $this->redis->rawCommand('FT.SEARCH', $index->name(), $query, 'NOCONTENT', 'LIMIT', '0', '100', 'DIALECT', '2');
        self::assertIsArray($entries);
        $kept = \in_array($moving, $entries, true);
        $version = $this->redis->info('server')['redis_version'] ?? '';
        self::assertIsString($version);
        self::assertSame(str_starts_with($version, '8.10.'), $kept, 'Redis 8.10 keeps the entry, later versions do not');
        $expected = [...$live, $bare];
        sort($expected);

        $ids = $index->ids($query, limit: 100);
        sort($ids);
        self::assertSame($expected, $ids);

        for ($rounds = 0; [] !== $ids = $index->ids($query, limit: 100); ++$rounds) {
            self::assertLessThan(2, $rounds, 'the loop ends');
            array_map($this->store()->end(...), $ids);
        }

        self::assertSame($kept ? 1 : 0, $index->count($query));
    }

    /**
     * A time of more than 18 digits, written past the store, is read as
     * none: it may not fit an integer. The server answers a number through a
     * float, so the 18 digits here are ones a float holds exactly.
     */
    public function testATimeTooLongForAnIntegerIsNone(): void
    {
        $id = self::unusedId();
        $this->plant($id, ['_meta' => ['c' => 1_000_000_000_000_000_000, 'u' => 100_000_000_000_000_000], '_sf2_attributes' => ['user_id' => 'alice']]);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        $hit = $index->search('*')->hits[0] ?? null;

        self::assertNotNull($hit);
        self::assertSame([$id, null, 100_000_000_000_000_000], [$hit->id, $hit->created, $hit->lastUsed]);
    }

    /**
     * A key of digits in a path, an integer as PHP makes a numeric key of a
     * map, is read as the map's key.
     */
    public function testAnIntegerKeyInAPathIsAKeyOfAMap(): void
    {
        $id = self::unusedId();
        // by path, so the key of digits is a map's key and not a position
        $this->store()->set($id, ['_sf2_attributes', 'cart', '7'], 'shoes');
        $field = IndexField::tag(['cart', 7]);
        self::assertSame(['cart', '7'], $field->path);
        $index = $this->index(['item' => $field]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@item:'.SessionIndex::tag('shoes')));
    }

    /**
     * A built-in field made sortable is sortable on the server, not only in
     * the configuration.
     */
    public function testABuiltInFieldIsMadeSortableOnTheServer(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $index = $this->index(['created' => IndexField::created(true), 'last_used' => IndexField::lastUsed()]);
        self::ready($index);
        $literal = $this->redis->getOption(\Redis::OPT_REPLY_LITERAL);
        $this->redis->setOption(\Redis::OPT_REPLY_LITERAL, true);

        try {
            $info = $this->redis->rawCommand('FT.INFO', $index->name());
        } finally {
            $this->redis->setOption(\Redis::OPT_REPLY_LITERAL, $literal);
        }

        self::assertIsArray($info);
        $at = array_search('attributes', $info, true);
        self::assertIsInt($at);
        $attributes = $info[$at + 1] ?? null;
        self::assertIsArray($attributes);
        $sortable = [];

        foreach ($attributes as $attribute) {
            self::assertIsArray($attribute);
            $name = array_search('attribute', $attribute, true);
            self::assertIsInt($name);
            $alias = $attribute[$name + 1] ?? null;
            self::assertIsString($alias);
            $sortable[$alias] = \in_array('SORTABLE', $attribute, true);
        }

        self::assertSame(['created' => true, 'last_used' => false], $sortable);
    }

    /**
     * ids() answers what search() finds, in its order, and count() its total.
     */
    public function testIdsAndCountAnswerWhatSearchFinds(): void
    {
        for ($visits = 1; $visits <= 4; ++$visits) {
            $this->liveId(['visits' => $visits, 'kind' => 0 === $visits % 2 ? 'even' : 'odd']);
        }

        $index = $this->index(['visits' => IndexField::numeric('visits', true), 'kind' => IndexField::tag('kind')]);
        self::ready($index);
        $query = '@kind:'.SessionIndex::tag('even');

        $result = $index->search($query, sortBy: 'visits');

        self::assertSame(array_map(static fn (SessionHit $hit): string => $hit->id, $result->hits), $index->ids($query, sortBy: 'visits'));
        self::assertSame($result->total, $index->count($query));
        self::assertSame(2, $result->total);
    }

    /**
     * A write is found at once, under its new value, and a removed value is
     * not found.
     */
    public function testAWriteIsFoundAtOnce(): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $session = $this->session();
        $session->set('user_id', 'alice');
        $session->save();
        $id = $session->getId();

        self::assertSame([$id], $index->ids('@user_id:'.SessionIndex::tag('alice')));

        $this->session($id)->set('user_id', 'bob');

        self::assertSame(0, $index->count('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame([$id], $index->ids('@user_id:'.SessionIndex::tag('bob')));

        $this->session($id)->remove('user_id');

        self::assertSame(0, $index->count('@user_id:'.SessionIndex::tag('bob')));
    }

    public function testAnEndedSessionIsNotFound(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        $this->store()->end($id);

        self::assertSame(0, $index->count('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame(0, $index->search('*')->total);
    }

    /**
     * Between the steps of an id change, the session is found under its old
     * id, from the copy kept aside, and between the last two steps under
     * both ids. Once the change is done only the new id is found.
     */
    public function testASessionWhoseIdIsBeingChangedIsFoundUnderItsOldId(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $newId = self::unusedId();
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $query = '@user_id:'.SessionIndex::tag('alice');

        $document = $this->leave($id, $newId);

        self::assertSame(1, $this->redis->exists($this->prefix.':{'.$id.'}:moving'), 'the copy is kept aside');
        self::assertSame([$id], $index->ids($query));
        self::assertSame(1, $index->count($query));
        self::assertSame([$id => [true, 'alice']], self::found($index->search($query)));

        $this->arrive($newId, $document);

        $expected = [$id => [true, 'alice'], $newId => [false, 'alice']];
        ksort($expected);
        self::assertSame($expected, self::found($index->search($query)));
        self::assertSame(2, $index->count($query));
        // a page of one hit each, whichever comes first
        $paged = [...$index->ids($query, 1), ...$index->ids($query, 1, 1)];
        sort($paged);
        $both = [$id, $newId];
        sort($both);
        self::assertSame($both, $paged);

        $this->fcall('moved', [$this->prefix.':{'.$id.'}:moving'], []);

        self::assertSame([$newId], $index->ids($query));
        self::assertSame(1, $index->count($query));
        self::assertSame([$newId => [false, 'alice']], self::found($index->search($query)));
    }

    /**
     * Each id a search finds during an id change, at each step.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function idsFoundDuringAChange(): iterable
    {
        yield 'the old id, while only the copy holds the session' => [false, false];
        yield 'the old id, while the new id holds it too' => [true, false];
        yield 'the new id, while the copy is still aside' => [true, true];
        // known from elsewhere: no search finds it yet
        yield 'the new id, before the session arrives under it' => [false, true];
    }

    /**
     * Ending an id during an id change ends the session under both: neither
     * comes back, and a step of the change still to come finds it ended.
     * Ending the new id leaves the copy found under the old id until the
     * change's last step, or the old id's next request, drops it.
     */
    #[DataProvider('idsFoundDuringAChange')]
    public function testEndingAnIdFoundDuringAChangeEndsTheSession(bool $arrived, bool $endTheNewId): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $newId = self::unusedId();
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $document = $this->leave($id, $newId);

        if ($arrived) {
            $this->arrive($newId, $document);
        }

        $ended = $endTheNewId ? $newId : $id;
        self::assertSame($arrived || !$endTheNewId, \in_array($ended, $index->ids('*'), true), 'found by a search');

        $this->store()->end($ended);

        self::assertSame($endTheNewId ? [$id => [true, 'alice']] : [], self::found($index->search('*')));

        if (!$arrived) {
            self::assertSame(-1, $this->fcall('arrive', [$this->prefix.':{'.$newId.'}', $this->prefix.':{'.$newId.'}:ended'], ['60000', $document, '0']), 'the late step writes nothing');
        }

        // a request on the old id waits for the change as long as a lock
        // lives, then finishes it
        $store = $this->store(200);
        self::assertTrue($store->touch($id)->isEnded(), 'the old id is ended');
        self::assertTrue($store->touch($newId)->isEnded(), 'the new id is ended');
        self::assertSame(0, $index->count('*'));
    }

    /**
     * An id change the store makes, from start to end, leaves the new id
     * found and nothing of the old one.
     */
    public function testAnIdChangeLeavesOnlyTheNewIdFound(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $newId = self::unusedId();

        self::assertTrue($this->store()->rename($id, $newId));

        self::assertSame([$newId], $index->ids('*'));
        self::assertSame(1, $index->count('*'));

        $copy = self::unusedId();
        self::assertTrue($this->store()->copy($newId, $copy));
        $this->store()->end($newId);

        self::assertSame([$copy], $index->ids('*'));
        self::assertSame(1, $index->count('*'));
    }

    /**
     * An id change undone puts the session back under its old id, found as
     * before.
     */
    public function testAnUndoneIdChangeLeavesTheOldIdFound(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $newId = self::unusedId();
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        $this->leave($id, $newId);
        self::assertSame('restored', $this->fcall('restore', [$this->prefix.':{'.$id.'}', $this->prefix.':{'.$id.'}:ended', $this->prefix.':{'.$id.'}:moving'], [$newId, '60000']));

        self::assertSame([$id], $index->ids('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame(1, $index->count('*'));
    }

    /**
     * The sessions of an application whose prefix begins with this one's
     * and a colon are not this index's.
     */
    public function testAnotherPrefixBeginningWithThisOneIsLeftOut(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $other = new RedisJsonSessionStore($this->redis, $this->prefix.':shop', 60);
        $other->set(self::unusedId(), ['_sf2_attributes', 'user_id'], 'alice');
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);

        self::assertSame(1, $index->count('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame([$id], $index->ids('*'));
    }

    /**
     * A value of another type than its field leaves the whole session out,
     * until it is changed; the status counts it, without the session's key.
     */
    public function testAValueOfAnotherTypeLeavesTheSessionOut(): void
    {
        $numeric = $this->liveId(['user_id' => 42, 'note' => 'numeric id']);
        $index = $this->index(['user_id' => IndexField::tag('user_id'), 'note' => IndexField::text('note')]);
        $status = self::ready($index);

        self::assertSame(0, $index->count('@note:'.SessionIndex::text('numeric')));
        self::assertSame(0, $status->sessions);
        self::assertGreaterThan(0, $status->failures);
        self::assertIsString($status->lastFailure);
        self::assertStringNotContainsString($numeric, $status->lastFailure);
        self::assertStringNotContainsString($this->prefix, $status->lastFailure);

        $this->session($numeric)->set('user_id', '42');

        self::assertSame([$numeric], $index->ids('@user_id:'.SessionIndex::tag('42')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function searchMethods(): iterable
    {
        yield 'count' => ['count'];
        yield 'search' => ['search'];
        yield 'ids' => ['ids'];
    }

    /**
     * A search of a missing index makes it, waits until the server has read
     * the sessions written before, and answers for every one of them: the
     * total of all, and the last of them by their visits on the last page.
     * Enough sessions that a search right after the index is made finds part
     * of them.
     */
    #[DataProvider('searchMethods')]
    public function testASearchOfAMissingIndexMakesItAndAnswersForEverySession(string $method): void
    {
        $ids = self::plantSessions($this->redis, $this->prefix, self::SESSIONS);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['visits' => IndexField::numeric('visits', true)], store: new RedisJsonSessionStore($spy, $this->prefix, 60));

        self::assertSame(self::lastOfAll($method, $ids), self::lastPage($index, $method, \count($ids)));

        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands), 'found missing, made, waited for, asked');
        self::assertTrue($index->status()->isReady());
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * A search while another request's build runs waits until the server has
     * read every key, and answers for every session, never for the part read
     * so far. Sessions enough that the build takes a second or so; a server
     * with many other keys in database 0 takes longer than the wait, and the
     * search throws instead.
     */
    #[DataProvider('searchMethods')]
    public function testASearchDuringAnotherRequestsBuildWaitsAndAnswersForEverySession(string $method): void
    {
        $ids = self::plantSessions($this->redis, $this->prefix, self::BUILD_SESSIONS);
        $fields = ['visits' => IndexField::numeric('visits', true)];
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index($fields, store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::assertTrue($this->index($fields)->create(), 'another request made it');
        $started = hrtime(true);

        try {
            self::assertSame(self::lastOfAll($method, $ids), self::lastPage($index, $method, \count($ids)));
            self::assertSame(['FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands), 'neither made nor searched before');
        } catch (IndexNotReadyException $e) {
            self::assertTrue($e->building);
            self::assertGreaterThanOrEqual(self::buildWaitMs(), (hrtime(true) - $started) / 1_000_000);
            self::assertSame(['FT.INFO'], self::searchCommands($spy->commands), 'neither made nor searched');
        }

        self::assertGreaterThan(1, \count(array_keys(array_column($spy->commands, 0), 'FT.INFO')), 'it waited for the build');
        $spy->close();
    }

    /**
     * A search waits for a build that ends while it waits, as faked here,
     * asking the server again every fifty milliseconds or so.
     */
    public function testASearchWaitsForABuildThatEndsMeanwhile(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $reads = 0;
        // the first three reads find it still building
        $spy->answer = static function (string $command, mixed $reply) use (&$reads): mixed {
            return 'FT.INFO' === $command && \is_array($reply) && ++$reads <= 3 ? self::fakeInfo($reply, ['indexing' => 1]) : $reply;
        };
        $spy->commands = [];
        $started = hrtime(true);

        self::assertSame([$id], $index->ids('*'));

        self::assertSame(4, $reads);
        // three pauses of fifty milliseconds
        self::assertLessThan(500, (hrtime(true) - $started) / 1_000_000, 'asked again soon');
        self::assertSame(['FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands));
        $spy->close();
    }

    /**
     * A search of an index another request is still building when five
     * seconds have passed, as faked here, throws an IndexNotReadyException,
     * and neither searches nor makes the index.
     */
    public function testASearchOfAnIndexStillBeingBuiltThrowsPastTheWait(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
            ? self::fakeInfo($reply, ['indexing' => 1, 'percent_indexed' => '0.5'])
            : $reply;
        $spy->commands = [];
        $started = hrtime(true);

        $e = self::notReady(static fn (): mixed => $index->search('*'));

        self::assertGreaterThanOrEqual(self::buildWaitMs(), (hrtime(true) - $started) / 1_000_000);
        self::assertTrue($e->building);
        self::assertSame(0.5, $e->indexed);
        self::assertSame(['FT.INFO'], self::searchCommands($spy->commands));
        $spy->close();
    }

    /**
     * A search of an index that is built asks FT.INFO once, then searches:
     * one round trip more per call, for each page of a loop too.
     */
    public function testASearchOfABuiltIndexAsksAboutItOnceThenSearches(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $spy->commands = [];

        $index->count('*');
        $index->search('*');
        $index->ids('*');

        self::assertSame(['FT.INFO', 'FT.SEARCH', 'FT.INFO', 'FT.SEARCH', 'FT.INFO', 'FT.SEARCH'], array_column($spy->commands, 0));
        $spy->close();
    }

    /**
     * An index another request makes between this search and its making
     * counts as made: this search waits for its build too, and answers.
     */
    public function testAnIndexMadeMeanwhileCountsAsMade(): void
    {
        $ids = self::plantSessions($this->redis, $this->prefix, self::SESSIONS);
        $fields = ['visits' => IndexField::numeric('visits', true)];
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index($fields, store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $elsewhere = $this->index($fields);
        $spy->before = static function (string $command) use ($spy, $elsewhere): void {
            if ('FT.CREATE' === $command) {
                $spy->before = null;
                self::assertTrue($elsewhere->create());
            }
        };

        self::assertSame([$ids[self::SESSIONS - 1]], $index->ids('*', 1, self::SESSIONS - 1, 'visits'));
        self::assertNull($spy->before, 'the index was made meanwhile');
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * A search makes the index twice at most: one whose search answers
     * "missing" again and again, as faked here, is made where FT.INFO finds
     * it missing, once more where the search does, and then the search
     * throws that it went missing again, with the server's answer chained.
     */
    public function testASearchMakesTheIndexTwiceAtMost(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $searches = 0;
        // the first two searches read an index that is never there
        $spy->rewrite = static function (string $command, array $arguments) use (&$searches, $index): array {
            $arguments = array_values($arguments);

            if ('FT.SEARCH' === $command && ++$searches <= 2) {
                $arguments[0] = $index->name().':never';
            }

            return $arguments;
        };

        try {
            $index->count('*');
            self::fail('the search answered');
        } catch (StoreException $e) {
            self::assertSame(\sprintf('The session index "%s" went missing again after the search had made it, by a flush say: try again later.', $index->name()), $e->getMessage());
            self::assertStringContainsString('SEARCH_INDEX_NOT_FOUND', (string) $e->getPrevious()?->getMessage(), 'the search\'s answer');
        }

        self::assertSame(2, $searches);
        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands), 'made twice');

        self::assertSame(0, $index->count('*'), 'the next search reads the index');
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * An index that keeps going missing while the search waits for it, as a
     * drop before every FT.INFO takes it away here, is made twice, and the
     * search then throws, never searching.
     */
    public function testAnIndexThatKeepsGoingMissingFailsTheSearchAfterTwoMakings(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $redis = $this->redis;
        $spy->before = static function (string $command) use ($redis, $index): void {
            if ('FT.INFO' !== $command) {
                return;
            }

            try {
                $redis->rawCommand('FT.DROPINDEX', $index->name());
            } catch (\RedisException) {
                // not made yet
            }
        };

        try {
            $index->count('*');
            self::fail('the search answered');
        } catch (StoreException $e) {
            self::assertStringContainsString('went missing again', $e->getMessage());
        }

        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.CREATE', 'FT.INFO'], array_column($spy->commands, 0), 'made twice, never searched');
        $spy->close();
    }

    /**
     * An index dropped after this search found it built, before its search,
     * as a flush drops it: the search makes it again, waits for its build,
     * and answers for every session.
     */
    public function testAnIndexDroppedAfterItWasFoundBuiltIsMadeAgainAndWaitedFor(): void
    {
        $ids = self::plantSessions($this->redis, $this->prefix, self::SESSIONS);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['visits' => IndexField::numeric('visits', true)], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $redis = $this->redis;
        $spy->before = static function (string $command) use ($spy, $redis, $index): void {
            if ('FT.SEARCH' === $command) {
                $spy->before = null;
                $redis->rawCommand('FT.DROPINDEX', $index->name());
            }
        };
        $spy->commands = [];

        self::assertSame([$ids[self::SESSIONS - 1]], $index->ids('*', 1, self::SESSIONS - 1, 'visits'));

        self::assertSame(['FT.INFO', 'FT.SEARCH', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands));
        $spy->close();
    }

    /**
     * An index dropped right after this search made it, before it asked how
     * far the build got, is made once more, waited for and searched.
     */
    public function testAnIndexDroppedRightAfterItWasMadeIsMadeOnceMore(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $redis = $this->redis;
        $infos = 0;
        // the FT.INFO after the making
        $spy->before = static function (string $command) use (&$infos, $redis, $index): void {
            if ('FT.INFO' === $command && 2 === ++$infos) {
                $redis->rawCommand('FT.DROPINDEX', $index->name());
            }
        };

        self::assertSame([$id], $index->ids('*'));

        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands));
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * An index taken away while the search waits for another request's
     * build, by a flush say, as a drop after the third question does here,
     * is no index to search: the search makes it again, waits for its build,
     * and answers for every session.
     */
    public function testAnIndexTakenAwayDuringTheWaitIsMadeAgain(): void
    {
        $ids = self::plantSessions($this->redis, $this->prefix, self::SESSIONS);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['visits' => IndexField::numeric('visits', true)], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $redis = $this->redis;
        $reads = 0;
        // the first three questions find it building; the fourth, dropped
        $spy->answer = static function (string $command, mixed $reply) use (&$reads): mixed {
            return 'FT.INFO' === $command && \is_array($reply) && ++$reads <= 3 ? self::fakeInfo($reply, ['indexing' => 1]) : $reply;
        };
        $spy->before = static function (string $command) use (&$reads, $redis, $index): void {
            if ('FT.INFO' === $command && 3 === $reads) {
                ++$reads;
                $redis->rawCommand('FT.DROPINDEX', $index->name());
            }
        };
        $spy->commands = [];

        self::assertSame([$ids[self::SESSIONS - 1]], $index->ids('*', 1, self::SESSIONS - 1, 'visits'));

        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], self::searchCommands($spy->commands), 'made again, waited for, searched');
        $spy->close();
    }

    /**
     * The search's wait is one bound for the whole call: a build that ends
     * after three seconds, an index dropped before the search, as faked
     * here, and its build again: the search throws five seconds after it
     * began, not five seconds after it made the index again.
     */
    public function testTheWaitIsOneBoundForTheWholeSearch(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $redis = $this->redis;
        $started = hrtime(true);
        // the first search, which the spy has recorded before it runs a hook,
        // finds the index dropped
        $searched = static fn (): int => \count(array_keys(array_column($spy->commands, 0), 'FT.SEARCH', true));
        // building for three seconds; once dropped and made again, for good
        $spy->answer = static function (string $command, mixed $reply) use ($searched, $started): mixed {
            $building = $searched() > 0 || (hrtime(true) - $started) / 1_000_000 < 3_000;

            return 'FT.INFO' === $command && \is_array($reply) && $building ? self::fakeInfo($reply, ['indexing' => 1]) : $reply;
        };
        $spy->before = static function (string $command) use ($searched, $redis, $index): void {
            if ('FT.SEARCH' === $command && 1 === $searched()) {
                $redis->rawCommand('FT.DROPINDEX', $index->name());
            }
        };
        $spy->commands = [];

        $e = self::notReady(static fn (): int => $index->count('*'));

        $waited = (hrtime(true) - $started) / 1_000_000;
        self::assertTrue($e->building);
        self::assertGreaterThanOrEqual(self::buildWaitMs(), $waited);
        self::assertLessThan(self::buildWaitMs() + 700, $waited, 'one bound');
        self::assertSame(['FT.INFO', 'FT.SEARCH', 'FT.CREATE', 'FT.INFO'], self::searchCommands($spy->commands));
        $spy->close();
    }

    /**
     * An index of this name made otherwise, by hand over other keys here,
     * would answer for them, and nothing would say so: every search throws
     * that it was made otherwise, naming the command that makes it anew, and
     * searches nothing, until create() makes it again.
     */
    public function testEverySearchOfAnIndexOfTheNameMadeOtherwiseThrowsUntilCreate(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::assertTrue($this->redis->rawCommand('FT.CREATE', $index->name(), 'ON', 'HASH', 'PREFIX', '1', $this->prefix.':hand:', 'SCHEMA', 'user_id', 'TAG'));

        foreach (self::searchesOf($index) as $what => $search) {
            try {
                $search();
                self::fail($what.' answered');
            } catch (StoreException $e) {
                self::assertNotInstanceOf(IndexNotReadyException::class, $e, $what);
                self::assertSame(\sprintf('The session index "%s" was made otherwise: it indexes other keys than JSON documents; it indexes other keys than this prefix\'s sessions; it leaves out stop words; its field "user_id" reads another value; its field "user_id" splits its values at a separator; its field "user_id" matches regardless of case. No search reads it until the command %s, or SessionIndex::create(), run as the user that loads the function library, makes it anew.', $index->name(), SessionIndex::CREATE_COMMAND), $e->getMessage(), $what);
            }
        }

        self::assertSame(['FT.INFO', 'FT.INFO', 'FT.INFO'], array_column($spy->commands, 0), 'neither searched nor made');

        self::assertTrue($index->create());
        self::ready($index);
        self::assertSame([$id], $index->ids('*'));
        $spy->close();
    }

    /**
     * The search that made the index waits five seconds at most: when the
     * server is still building it then, as faked here, it throws an
     * IndexNotReadyException that says how far, and answers no part of the
     * sessions. Meanwhile it asks every fifty milliseconds or so. The next
     * search, once the build is done, reads the index.
     */
    public function testABuildNotDoneInTimeThrowsThatTheIndexIsBeingBuilt(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $reads = 0;
        // more reads than the wait takes; past them the build is done
        $spy->answer = static function (string $command, mixed $reply) use (&$reads): mixed {
            return 'FT.INFO' === $command && \is_array($reply) && ++$reads <= 200
                ? self::fakeInfo($reply, ['indexing' => 1, 'percent_indexed' => '0.425'])
                : $reply;
        };
        $started = hrtime(true);

        $e = self::notReady(static fn (): int => $index->count('@user_id:'.SessionIndex::tag('alice')));

        $waited = (hrtime(true) - $started) / 1_000_000;
        self::assertSame(\sprintf('The session index "%s" is still being built: the server reports 42%%, the sessions read so far over all keys of database 0. A search waits for it five seconds at most, then throws; try again later.', $index->name()), $e->getMessage());
        self::assertSame([$index->name(), true, 0.425, 1, null], [$e->name, $e->building, $e->indexed, $e->sessions, $e->buildFailure]);
        self::assertSame(5_000, self::buildWaitMs(), 'the five seconds the docs name');
        self::assertGreaterThanOrEqual(self::buildWaitMs(), $waited, 'it waited the whole time');
        self::assertLessThan(self::buildWaitMs() + 1_000, $waited, 'and not much more');
        self::assertGreaterThan(self::buildWaitMs() / 100, $reads, 'asking every fifty milliseconds or so');
        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO'], self::searchCommands($spy->commands), 'not searched');
        $spy->answer = null;
        self::assertSame([$id], $index->ids('@user_id:'.SessionIndex::tag('alice')));
        $spy->close();
    }

    /**
     * The search that made the index throws at once when the server stops
     * building it, out of memory say, as faked here: an
     * IndexNotReadyException that is not building, with the server's words
     * and the sessions read, naming the command that makes the index anew.
     */
    public function testABuildTheServerStoppedThrowsForTheSearchThatMadeIt(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
            ? self::fakeInfo($reply, ['indexing' => 1, 'percent_indexed' => '0.25', 'num_docs' => 7, 'background indexing status' => 'OOM failure'])
            : $reply;
        $started = hrtime(true);

        $e = self::notReady(static fn (): int => $index->count('*'));

        self::assertSame(\sprintf('The server stopped building the session index "%s" (OOM failure) after 7 sessions, so every search throws until the command %s, or SessionIndex::create(), run as the user that loads the function library, makes it anew.', $index->name(), SessionIndex::CREATE_COMMAND), $e->getMessage());
        self::assertSame([false, 0.25, 7, 'OOM failure'], [$e->building, $e->indexed, $e->sessions, $e->buildFailure]);
        self::assertLessThan(self::buildWaitMs(), (hrtime(true) - $started) / 1_000_000, 'without waiting');
        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO'], self::searchCommands($spy->commands), 'not searched');
        $spy->close();
    }

    /**
     * An index whose build the server stopped, as faked here, finds part of
     * the sessions: every search throws, neither searching nor making it
     * again, until create() makes it anew.
     */
    public function testEverySearchOfAnIndexWhoseBuildStoppedThrowsUntilCreate(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
            ? self::fakeInfo($reply, ['background indexing status' => 'OOM failure'])
            : $reply;
        $spy->commands = [];

        foreach (self::searchesOf($index) as $what => $search) {
            self::assertFalse(self::notReady($search)->building, $what);
        }

        self::assertSame(['FT.INFO', 'FT.INFO', 'FT.INFO'], array_column($spy->commands, 0), 'neither searched nor made');

        // create() drops the index it finds stopped, and makes it anew
        $spy->before = static function (string $command) use ($spy): void {
            if ('FT.DROPINDEX' === $command) {
                $spy->answer = null;
            }
        };
        self::assertTrue($index->create());
        self::ready($index);

        self::assertSame([$id], $index->ids('*'));
        $spy->close();
    }

    /**
     * A user that may make the index but not ask about it, refused for the
     * index's keys as faked here, searches at once: the search finds the
     * index missing, makes it, and searches once more without waiting.
     */
    public function testASearchThatMayNotAskAboutTheIndexMakesItWithoutWaiting(): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $spy->before = static function (string $command): void {
            if ('FT.INFO' === $command) {
                throw new \RedisException('NOPERM User does not have the required permissions to query the index');
            }
        };
        $started = hrtime(true);

        $found = $index->count('*');

        self::assertLessThanOrEqual(1, $found);
        self::assertLessThan(self::buildWaitMs() / 2, (hrtime(true) - $started) / 1_000_000, 'without waiting');
        self::assertSame(['FT.INFO', 'FT.SEARCH', 'FT.CREATE', 'FT.SEARCH'], array_column($spy->commands, 0), 'asked about once');
        $spy->close();
    }

    /**
     * Such a user, refused the command as faked here, searches an index there
     * is without asking how far its build got: the one setup in which a
     * search during a build answers part of the sessions.
     */
    public function testASearchThatMayNotAskAboutTheIndexReadsItAsItIs(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $spy->before = static function (string $command): void {
            if ('FT.INFO' === $command) {
                throw new \RedisException("NOPERM User default has no permissions to run the 'FT.INFO' command");
            }
        };
        $spy->commands = [];

        self::assertSame([$id], $index->ids('*'));

        self::assertSame(['FT.INFO', 'FT.SEARCH'], array_column($spy->commands, 0));
        $spy->close();
    }

    /**
     * @return iterable<string, array{int, list<string>}>
     */
    public static function infoFailures(): iterable
    {
        yield 'asked before the search' => [1, ['FT.INFO']];
        yield 'asked after the making' => [2, ['FT.INFO', 'FT.CREATE', 'FT.INFO']];
    }

    /**
     * A failure of FT.INFO other than a refusal, here one that quotes a
     * refusal, fails the search: it may not answer part of the sessions.
     *
     * @param list<string> $commands
     */
    #[DataProvider('infoFailures')]
    public function testAnotherFailureToAskAboutTheIndexFailsTheSearch(int $failing, array $commands): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $infos = 0;
        $spy->before = static function (string $command) use (&$infos, $failing): void {
            if ('FT.INFO' === $command && $failing === ++$infos) {
                throw new \RedisException('ERR not the refusal, though it quotes it: NOPERM User does not have the required permissions to query the index');
            }
        };

        try {
            $index->count('*');
            self::fail('the search answered');
        } catch (StoreException $e) {
            self::assertStringContainsString('Redis did not run "FT.INFO"', $e->getMessage());
        }

        self::assertSame($commands, array_column($spy->commands, 0), 'not searched');
        $spy->close();
    }

    /**
     * Whether the index is there when the search first asks, and the
     * commands it sends until a later question is refused.
     *
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function laterRefusals(): iterable
    {
        yield 'while it waits for a build' => [true, ['FT.INFO', 'FT.INFO']];
        yield 'after it made the index' => [false, ['FT.INFO', 'FT.CREATE', 'FT.INFO']];
    }

    /**
     * A refusal of FT.INFO after the search's first question, as faked here,
     * fails the search: only a user refused from the start searches without
     * asking, and this one was told of a build or made the index.
     *
     * @param list<string> $commands
     */
    #[DataProvider('laterRefusals')]
    public function testARefusalAfterTheFirstQuestionFailsTheSearch(bool $there, array $commands): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));

        if ($there) {
            self::ready($index);
        }

        $infos = 0;
        $spy->before = static function (string $command) use (&$infos): void {
            if ('FT.INFO' === $command && 2 === ++$infos) {
                throw new \RedisException('NOPERM User does not have the required permissions to query the index');
            }
        };
        // a build that goes on, for the first question
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply) ? self::fakeInfo($reply, ['indexing' => 1]) : $reply;
        $spy->commands = [];

        try {
            $index->count('*');
            self::fail('the search answered');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(IndexNotReadyException::class, $e);
            self::assertStringContainsString('Redis did not run "FT.INFO"', $e->getMessage());
        }

        self::assertSame($commands, array_column($spy->commands, 0), 'not searched');
        $spy->close();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function doneValues(): iterable
    {
        yield 'a number' => [0];
        yield 'a number as text' => ['0'];
    }

    /**
     * A whole 0, as a number or as text as faked here, says the build is
     * done: the search asks once and answers.
     */
    #[DataProvider('doneValues')]
    public function testAWhole0SaysTheBuildIsDone(mixed $indexing): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply) ? self::fakeInfo($reply, ['indexing' => $indexing]) : $reply;
        $spy->commands = [];

        self::assertSame([$id], $index->ids('*'));

        self::assertSame(['FT.INFO', 'FT.SEARCH'], array_column($spy->commands, 0));
        $spy->close();
    }

    /**
     * @return iterable<string, array{\Closure(array<mixed>): mixed, string}>
     */
    public static function unreadableInfos(): iterable
    {
        yield 'no list' => [static fn (array $reply): mixed => 'OK', 'string'];
        yield 'no "indexing"' => [static fn (array $reply): mixed => self::renamed($reply, 'indexing'), 'array'];
        yield '"indexing" not a number' => [static fn (array $reply): mixed => self::fakeInfo($reply, ['indexing' => 'yes']), 'array'];
        yield '"indexing" below 0' => [static fn (array $reply): mixed => self::fakeInfo($reply, ['indexing' => '-1']), 'array'];
        yield '"indexing" 0 but not a whole 0' => [static fn (array $reply): mixed => self::fakeInfo($reply, ['indexing' => '0.0']), 'array'];
        yield '"indexing" a list' => [static fn (array $reply): mixed => self::fakeInfo($reply, ['indexing' => [0]]), 'array'];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function readingValues(): iterable
    {
        yield 'a number' => [1];
        yield 'a number as text' => ['3'];
        yield 'a part above 0' => ['0.5'];
    }

    /**
     * Any "indexing" above 0, as faked here, says the build goes on: the
     * search waits until it reads a whole 0.
     */
    #[DataProvider('readingValues')]
    public function testAnyIndexingAbove0KeepsTheSearchWaiting(mixed $indexing): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $reads = 0;
        $spy->answer = static function (string $command, mixed $reply) use (&$reads, $indexing): mixed {
            return 'FT.INFO' === $command && \is_array($reply) && ++$reads <= 3 ? self::fakeInfo($reply, ['indexing' => $indexing]) : $reply;
        };

        self::assertSame([$id], $index->ids('*'));

        self::assertSame(4, $reads, 'asked until the build was done');
    }

    /**
     * An FT.INFO reply that does not say whether the build is done, as faked
     * here, fails the search, after the making and before a search of the
     * index there is alike: it may not answer part of the sessions.
     *
     * @param \Closure(array<mixed>): mixed $change
     */
    #[DataProvider('unreadableInfos')]
    public function testAnInfoReplyThatCannotBeReadFailsTheSearch(\Closure $change, string $type): void
    {
        $this->liveId(['user_id' => 'alice']);
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply) ? $change($reply) : $reply;

        // made by the first, there for the second
        for ($i = 0; $i < 2; ++$i) {
            try {
                $index->count('*');
                self::fail('the search answered');
            } catch (StoreException $e) {
                self::assertSame('The reply of "FT.INFO" cannot be read: '.$type, $e->getMessage());
            }
        }

        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.INFO'], array_column($spy->commands, 0), 'never searched');
        $spy->close();
    }

    /**
     * The fields mark the index's name: other fields make another index,
     * which the first search of them makes beside the one there is and
     * create() then finds made. The old index stays, and serves on, until
     * dropOthers() drops it.
     */
    public function testOtherFieldsMakeAnotherIndexBesideTheOneThere(): void
    {
        $id = $this->liveId(['user_id' => 'alice', 'visits' => 3]);
        $old = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($old);
        $new = $this->index(['user_id' => IndexField::tag('user_id'), 'visits' => IndexField::numeric('visits')]);

        self::assertNotSame($old->name(), $new->name());
        self::assertStringStartsWith($this->prefix.':index:', $new->name());
        $status = $new->status();
        self::assertFalse($status->exists);
        self::assertSame([$old->name()], $status->others);

        self::assertSame([$id], $new->ids('@visits:'.SessionIndex::range(3, 3)), 'the search made the index of its fields');

        $status = $new->status();
        self::assertTrue($status->isReady());
        self::assertSame([$old->name()], $status->others, 'the old index stays');
        self::assertSame(1, $old->count('*'), 'and serves on');
        self::assertFalse($new->create(), 'create() finds the index made');

        self::assertSame([$old->name()], $new->dropOthers());

        self::assertSame([], $new->status()->others);
        self::assertSame([$new->name()], self::indexesOf($this->redis, $this->prefix));
        self::assertFalse($old->status()->exists);
    }

    public function testCreateMakesTheIndexOnce(): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);

        self::assertTrue($index->create());
        self::assertFalse($index->create());
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $status = self::built($index);
        // the server's "N/A" is no failure
        self::assertSame([0, null], [$status->failures, $status->lastFailure]);
    }

    /**
     * An index of the right name made otherwise, by hand say, is reported,
     * and create() makes it again as configured.
     */
    public function testAnIndexOfTheNameMadeOtherwiseIsMadeAgain(): void
    {
        $id = $this->liveId(['user_id' => 'Alice']);
        $index = $this->index(['user_id' => IndexField::tag('user_id', true)]);
        $this->redis->rawCommand('FT.CREATE', $index->name(), 'ON', 'JSON', 'PREFIX', '1', $this->prefix.':', 'SCHEMA', '$._sf2_attributes.user_id', 'AS', 'user_id', 'TAG', '$._sf2_attributes.other', 'AS', 'other', 'TEXT');

        // once it has read the sessions, so only the differences count
        $status = self::built($index);
        $differences = $status->differences;
        self::assertFalse($status->isReady(), 'an index made otherwise is not ready');

        self::assertSame([
            'it indexes other keys than this prefix\'s sessions',
            'it leaves out stop words',
            'its field "user_id" reads another value',
            'its field "user_id" is not sortable',
            'its field "user_id" matches regardless of case',
            'it has a field "other" not configured',
        ], $differences);

        self::assertTrue($index->create());
        $status = self::built($index);

        self::assertSame([], $status->differences);
        self::assertSame(0, $index->count('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame([$id], $index->ids('@user_id:'.SessionIndex::tag('Alice')));
    }

    /**
     * Each difference status() reports, against an index of the name made
     * as configured but for one part: every option FT.INFO shows that this
     * package does not set. None for an index made as configured, nor for
     * the options FT.INFO shows as it shows the configured index.
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function differences(): iterable
    {
        yield 'as configured' => [['NONE'], []];
        // FT.INFO shows these as it shows the configured index
        yield 'a phonetic text' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'PHONETIC', 'dm:en'], []];
        yield 'a text of weight 1' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'WEIGHT', '1'], []];
        yield 'a sortable tag as stored' => [['FIELD', 'roles', 'TAG', 'CASESENSITIVE', 'SORTABLE', 'UNF'], []];
        yield 'a sortable text as stored' => [['FIELD', 'name', 'TEXT', 'NOSTEM', 'SORTABLE', 'UNF'], []];
        yield 'a sortable number as stored' => [['FIELD', 'visits', 'NUMERIC', 'SORTABLE', 'UNF'], []];
        yield 'no first read of the keys' => [['HEAD', 'SKIPINITIALSCAN'], []];
        yield 'the default language' => [['HEAD', 'LANGUAGE', 'english'], []];
        yield 'the default score' => [['HEAD', 'SCORE', '1'], []];
        yield 'an expiry' => [['HEAD', 'TEMPORARY', '3600'], []];
        // the index
        yield 'a hash index' => [['ON', 'HASH'], [
            'it indexes other keys than JSON documents',
            'its field "user_id" splits its values at a separator',
            'its field "roles" splits its values at a separator',
            // a sortable text of a hash is stored normalised
            'its field "name" lacks the option UNF',
        ]];
        yield 'a second prefix' => [['PREFIX', 'other:'], ['it indexes other keys than this prefix\'s sessions']];
        yield 'a filter on the key' => [['HEAD', 'FILTER', '!contains(@__key, ":moving")'], ['it leaves out keys by a filter']];
        yield 'another language' => [['HEAD', 'LANGUAGE', 'chinese'], ['it has the option LANGUAGE']];
        yield 'another score' => [['HEAD', 'SCORE', '0.5'], ['it has the option SCORE']];
        yield 'a language field' => [['HEAD', 'LANGUAGE_FIELD', '$.lang'], ['it has the option LANGUAGE_FIELD']];
        yield 'a score field' => [['HEAD', 'SCORE_FIELD', '$.score'], ['it has the option SCORE_FIELD']];
        yield 'a payload field' => [['HEAD', 'PAYLOAD_FIELD', '$.payload'], ['it has the option PAYLOAD_FIELD']];
        yield 'every key' => [['HEAD', 'INDEXALL', 'ENABLE'], ['it has the option INDEXALL']];
        yield 'more text fields' => [['HEAD', 'MAXTEXTFIELDS'], ['it has the option MAXTEXTFIELDS']];
        yield 'no offsets' => [['HEAD', 'NOOFFSETS'], ['it has the option NOOFFSETS', 'it has the option NOHL']];
        yield 'no highlights' => [['HEAD', 'NOHL'], ['it has the option NOHL']];
        yield 'no fields' => [['HEAD', 'NOFIELDS'], ['it has the option NOFIELDS']];
        yield 'no frequencies' => [['HEAD', 'NOFREQS'], ['it has the option NOFREQS']];
        yield 'the default stop words' => [['STOPWORDS'], ['it leaves out stop words']];
        yield 'stop words of its own' => [['STOPWORDS', 'STOPWORDS', '1', 'the'], ['it leaves out stop words']];
        // the fields
        yield 'another value' => [['PATH', 'user_id', '$["_sf2_attributes"]["user"]'], ['its field "user_id" reads another value']];
        yield 'a field missing' => [['DROP', 'note'], ['it has no field "note"']];
        yield 'a text in place of a tag' => [['FIELD', 'user_id', 'TEXT'], ['its field "user_id" is no tag field']];
        yield 'sortable where it is not' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'SORTABLE'], ['its field "note" is sortable']];
        yield 'not sortable where it is' => [['FIELD', 'visits', 'NUMERIC'], ['its field "visits" is not sortable']];
        yield 'a tag split at semicolons' => [['FIELD', 'user_id', 'TAG', 'SEPARATOR', ';', 'CASESENSITIVE'], ['its field "user_id" splits its values at a separator']];
        yield 'a tag split at commas' => [['FIELD', 'user_id', 'TAG', 'SEPARATOR', ',', 'CASESENSITIVE'], ['its field "user_id" splits its values at a separator']];
        yield 'a tag of any case' => [['FIELD', 'user_id', 'TAG'], ['its field "user_id" matches regardless of case']];
        yield 'a tag with a suffix trie' => [['FIELD', 'user_id', 'TAG', 'CASESENSITIVE', 'WITHSUFFIXTRIE'], ['its field "user_id" has the option WITHSUFFIXTRIE']];
        yield 'a tag of empty values' => [['FIELD', 'user_id', 'TAG', 'CASESENSITIVE', 'INDEXEMPTY'], ['its field "user_id" has the option INDEXEMPTY']];
        yield 'a tag of missing values' => [['FIELD', 'user_id', 'TAG', 'CASESENSITIVE', 'INDEXMISSING'], ['its field "user_id" has the option INDEXMISSING']];
        yield 'a tag not searchable' => [['FIELD', 'roles', 'TAG', 'CASESENSITIVE', 'SORTABLE', 'NOINDEX'], ['its field "roles" is not searchable']];
        yield 'a stemmed text' => [['FIELD', 'note', 'TEXT'], ['its field "note" matches word stems']];
        yield 'a heavier text' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'WEIGHT', '5'], ['its field "note" weighs its words otherwise']];
        yield 'a text with a suffix trie' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'WITHSUFFIXTRIE'], ['its field "note" has the option WITHSUFFIXTRIE']];
        yield 'a text of empty values' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'INDEXEMPTY'], ['its field "note" has the option INDEXEMPTY']];
        yield 'a text of missing values' => [['FIELD', 'note', 'TEXT', 'NOSTEM', 'INDEXMISSING'], ['its field "note" has the option INDEXMISSING']];
        yield 'a text not searchable' => [['FIELD', 'name', 'TEXT', 'NOSTEM', 'SORTABLE', 'NOINDEX'], ['its field "name" is not searchable']];
        yield 'a number of missing values' => [['FIELD', 'visits', 'NUMERIC', 'INDEXMISSING', 'SORTABLE'], ['its field "visits" has the option INDEXMISSING']];
        yield 'a number not searchable' => [['FIELD', 'visits', 'NUMERIC', 'SORTABLE', 'NOINDEX'], ['its field "visits" is not searchable']];
    }

    /**
     * @param list<string> $change
     * @param list<string> $differences
     */
    #[DataProvider('differences')]
    public function testStatusSaysHowTheIndexOfTheNameDiffers(array $change, array $differences): void
    {
        $index = $this->index([
            'user_id' => IndexField::tag('user_id'),
            'note' => IndexField::text('note'),
            'roles' => IndexField::tag('roles', true),
            'name' => IndexField::text('name', true),
            'visits' => IndexField::numeric('visits', true),
        ]);
        // each field's type and options as FT.CREATE makes it here
        $fields = [
            'user_id' => ['TAG', 'CASESENSITIVE'],
            'note' => ['TEXT', 'NOSTEM'],
            'roles' => ['TAG', 'CASESENSITIVE', 'SORTABLE'],
            'name' => ['TEXT', 'NOSTEM', 'SORTABLE'],
            'visits' => ['NUMERIC', 'SORTABLE'],
        ];
        $paths = [];

        foreach (array_keys($fields) as $alias) {
            $paths[$alias] = '$["_sf2_attributes"]["'.$alias.'"]';
        }

        $on = 'JSON';
        $prefixes = [$this->prefix.':{'];
        $head = [];
        $stopwords = ['STOPWORDS', '0'];

        match ($change[0]) {
            'ON' => $on = $change[1],
            'PREFIX' => $prefixes[] = $this->prefix.':'.$change[1],
            'HEAD' => $head = \array_slice($change, 1),
            'STOPWORDS' => $stopwords = \array_slice($change, 1),
            'PATH' => $paths[$change[1]] = $change[2],
            'FIELD' => $fields[$change[1]] = \array_slice($change, 2),
            'DROP' => $fields = array_diff_key($fields, [$change[1] => true]),
            'NONE' => null,
            default => self::fail('no such change'),
        };

        $schema = [];

        foreach ($fields as $alias => $options) {
            array_push($schema, $paths[$alias], 'AS', $alias, ...$options);
        }

        self::assertTrue($this->redis->rawCommand('FT.CREATE', $index->name(), 'ON', $on, 'PREFIX', (string) \count($prefixes), ...$prefixes, ...$head, ...$stopwords, ...['SCHEMA'], ...$schema));

        self::assertSame($differences, $index->status()->differences);
    }

    /**
     * A setting or an option FT.INFO shows that this package does not know,
     * as a later server may show one, is a difference too, named only when
     * it reads as a name; so is a tag field shown without its separator.
     */
    public function testAnOptionThisPackageDoesNotKnowIsADifference(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $spy->answer = static function (string $command, mixed $reply): mixed {
            if ('FT.INFO' !== $command || !\is_array($reply)) {
                return $reply;
            }

            foreach ($reply as $at => $part) {
                $value = $reply[$at + 1] ?? null;

                if ('index_definition' === $part && \is_array($value)) {
                    $reply[$at + 1] = [...$value, 'new_setting', 'on', 'a setting with spaces', 'on', ['a list'], 'on'];
                } elseif ('index_options' === $part) {
                    $reply[$at + 1] = ['new_flag', 'an option with spaces'];
                } elseif ('attributes' === $part && \is_array($value) && \is_array($value[0] ?? null)) {
                    $attribute = $value[0];
                    $separator = array_search('SEPARATOR', $attribute, true);
                    self::assertIsInt($separator);
                    array_splice($attribute, $separator, 2);
                    $value[0] = [...$attribute, 'NEW_OPTION', ['a list']];
                    $reply[$at + 1] = $value;
                }
            }

            return $reply;
        };

        self::assertSame([
            'it has the option NEW_SETTING',
            'it has an option this package does not set',
            'it has an option this package does not set',
            'it has the option NEW_FLAG',
            'it has an option this package does not set',
            'its field "user_id" splits its values at a separator',
            'its field "user_id" has the option NEW_OPTION',
            'its field "user_id" has an option this package does not set',
        ], $index->status()->differences);
        $spy->close();
    }

    public function testDropDropsEveryIndexOfTheNameAndKeepsTheSessions(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $old = $this->index(['user_id' => IndexField::tag('user_id')]);
        $old->create();
        $index = $this->index(['user_id' => IndexField::tag('user_id', true)]);
        $index->create();
        // names that begin with this one's, one of them with a mark's shape
        $unrelated = $this->index(['user_id' => IndexField::tag('user_id')], $this->prefix.':index:other');
        $unrelated->create();
        $marked = $this->index(['user_id' => IndexField::tag('user_id')], $this->prefix.':index:0123456789ab');
        $marked->create();

        $dropped = $index->drop();

        sort($dropped);
        $expected = [$old->name(), $index->name()];
        sort($expected);
        self::assertSame($expected, $dropped);
        $left = [$unrelated->name(), $marked->name()];
        sort($left);
        $there = self::indexesOf($this->redis, $this->prefix);
        sort($there);
        self::assertSame($left, $there);
        self::assertSame('alice', $this->session($id)->get('user_id'));
        self::assertSame([], $index->drop());
    }

    /**
     * The index of the very name these fields make is this one's, as a
     * search reads it, whatever it was made from: drop() drops it.
     */
    public function testTheIndexOfThisNameIsDroppedWhateverItIndexes(): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        $this->redis->rawCommand('FT.CREATE', $index->name(), 'ON', 'HASH', 'PREFIX', '1', $this->prefix.':blog:', 'SCHEMA', 'title', 'TEXT');

        self::assertTrue($index->status()->exists);
        self::assertSame([$index->name()], $index->drop());
        self::assertSame([], self::indexesOf($this->redis, $this->prefix));
    }

    /**
     * An index of the configured name over other keys is another
     * application's: it is no index of other fields, and nothing drops it.
     */
    public function testAnIndexOfTheNameOverOtherKeysIsLeftAlone(): void
    {
        $name = $this->prefix.':sessions';
        $this->liveId(['user_id' => 'alice']);
        $blogStore = new RedisJsonSessionStore($this->redis, $this->prefix.':blog', 60);
        $blogStore->set(self::unusedId(), ['_sf2_attributes', 'user_id'], 'bob');
        $blog = $this->index(['user_id' => IndexField::tag('user_id')], $name, $blogStore);
        self::ready($blog);
        // names of the same shape over hashes, and over more keys than this
        // store's sessions
        $hash = $name.':'.str_repeat('a', 12);
        $wider = $name.':'.str_repeat('b', 12);
        $this->redis->rawCommand('FT.CREATE', $hash, 'ON', 'HASH', 'PREFIX', '1', $this->prefix.':{', 'SCHEMA', 'user_id', 'TAG');
        $this->redis->rawCommand('FT.CREATE', $wider, 'ON', 'JSON', 'PREFIX', '2', $this->prefix.':{', $this->prefix.':blog:{', 'SCHEMA', '$.a', 'AS', 'a', 'TAG');
        $old = $this->index(['user_id' => IndexField::text('user_id')], $name);
        $old->create();
        $shop = $this->index(['user_id' => IndexField::tag('user_id')], $name);

        self::assertNotSame($blog->name(), $shop->name());
        self::assertSame([$old->name()], $shop->status()->others);
        self::assertTrue($shop->create());
        self::assertSame([$old->name()], self::built($shop)->others);
        self::assertSame([$old->name()], $shop->dropOthers());
        self::assertSame([$shop->name()], $shop->drop());

        $left = [$blog->name(), $hash, $wider];
        sort($left);
        $there = self::indexesOf($this->redis, $this->prefix);
        sort($there);
        self::assertSame($left, $there);
        self::assertSame([], $blog->status()->others);
        self::assertSame(1, $blog->count('@user_id:'.SessionIndex::tag('bob')));
    }

    /**
     * Only a name of the configured one, a colon and 12 hex digits in lower
     * case is one of earlier fields: an index of another such name over this
     * store's sessions is neither counted nor dropped.
     */
    public function testAnIndexOfANameOfAnotherShapeIsLeftAlone(): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        $base = $this->prefix.':index:';
        $names = [$base.'abc', $base.str_repeat('a', 13), $base.str_repeat('A', 12), $base.str_repeat('a', 11)];

        foreach ($names as $name) {
            self::assertTrue($this->redis->rawCommand('FT.CREATE', $name, 'ON', 'JSON', 'PREFIX', '1', $this->prefix.':{', 'SCHEMA', '$.a', 'AS', 'a', 'TAG'));
        }

        self::assertSame([], $index->status()->others);
        self::ready($index);
        self::assertSame([], $index->dropOthers());
        self::assertSame([$index->name()], $index->drop());
        sort($names);
        $there = self::indexesOf($this->redis, $this->prefix);
        sort($there);
        self::assertSame($names, $there);
    }

    /**
     * Only the server's refusal of keys the user may not read passes an
     * index over: another error that quotes its words fails the call.
     */
    public function testAnErrorQuotingTheRefusalOfUnreadableKeysFails(): void
    {
        $old = $this->index(['user_id' => IndexField::text('user_id')]);
        $old->create();
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], null, new RedisJsonSessionStore($spy, $this->prefix, 60));
        $spy->before = static function (string $command, mixed ...$arguments) use ($old): void {
            if ('FT.INFO' === $command && [$old->name()] === $arguments) {
                throw new \RedisException('ERR not the refusal, though it quotes it: User does not have the required permissions to query the index');
            }
        };

        try {
            $index->status();
            self::fail('the index of other fields was passed over');
        } catch (StoreException $e) {
            self::assertStringContainsString('ERR not the refusal', $e->getMessage());
        }
    }

    /**
     * Only the server's answer that there is no index of the name makes the
     * index missing: another error that quotes its words fails the call.
     */
    public function testAnErrorQuotingAMissingIndexFailsStatus(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], null, new RedisJsonSessionStore($spy, $this->prefix, 60));
        $index->create();
        $spy->before = static function (string $command, mixed ...$arguments) use ($index): void {
            if ('FT.INFO' === $command && [$index->name()] === $arguments) {
                throw new \RedisException('ERR not the answer, though it quotes it: SEARCH_INDEX_NOT_FOUND Index not found: '.$index->name());
            }
        };

        try {
            $index->status();
            self::fail('the index was taken to be missing');
        } catch (StoreException $e) {
            self::assertStringContainsString('ERR not the answer', $e->getMessage());
        }
    }

    /**
     * Only the server's answer that the index is there already makes create
     * take it for one made meanwhile: another error that quotes its words
     * fails the call.
     */
    public function testAnErrorQuotingAnIndexThereFailsCreate(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], null, new RedisJsonSessionStore($spy, $this->prefix, 60));
        $spy->before = static function (string $command): void {
            if ('FT.CREATE' === $command) {
                throw new \RedisException('ERR not the answer, though it quotes it: SEARCH_INDEX_EXISTS Index already exists');
            }
        };

        try {
            $index->create();
            self::fail('the index was taken to be there');
        } catch (StoreException $e) {
            self::assertStringContainsString('ERR not the answer', $e->getMessage());
        }
    }

    /**
     * An index another deploy drops between the list of indexes and the
     * read of its own is missing: the status says so, and create() makes it.
     */
    public function testAnIndexDroppedWhileItIsReadIsMissing(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $dropOnRead = function (string $command, mixed ...$arguments) use ($spy, $index): void {
            if ('FT.INFO' === $command && [$index->name()] === $arguments) {
                $spy->before = null;
                $this->redis->rawCommand('FT.DROPINDEX', $index->name());
            }
        };

        $spy->before = $dropOnRead;
        $status = $index->status();

        self::assertNull($spy->before, 'the index was dropped while it was read');
        self::assertFalse($status->exists);
        self::assertFalse($status->isReady());

        self::ready($index);
        $spy->before = $dropOnRead;

        self::assertTrue($index->create());
        self::assertNull($spy->before, 'the index was dropped while it was read');
        self::assertTrue(self::built($index)->isReady());
        $spy->close();
    }

    /**
     * An index of other fields another deploy drops between the list of
     * indexes and the read of its own is passed over.
     */
    public function testAnIndexOfOtherFieldsDroppedWhileItIsReadIsPassedOver(): void
    {
        $old = $this->index(['user_id' => IndexField::text('user_id')]);
        $old->create();
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $dropOnRead = function (string $command, mixed ...$arguments) use ($spy, $old): void {
            if ('FT.INFO' === $command && [$old->name()] === $arguments) {
                $spy->before = null;
                $this->redis->rawCommand('FT.DROPINDEX', $old->name());
            }
        };

        $spy->before = $dropOnRead;

        self::assertSame([], $index->status()->others);
        self::assertNull($spy->before, 'the index was dropped while it was read');

        $old->create();
        $spy->before = $dropOnRead;

        self::assertSame([], $index->dropOthers());
        self::assertNull($spy->before, 'the index was dropped while it was read');
        self::assertSame([], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * An index another deploy makes between the list of indexes and its
     * making here is left as it is.
     */
    public function testCreateLeavesAnIndexMadeMeanwhile(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $elsewhere = $this->index(['user_id' => IndexField::tag('user_id')]);
        $spy->before = static function (string $command) use ($spy, $elsewhere): void {
            if ('FT.CREATE' === $command) {
                $spy->before = null;
                $elsewhere->create();
            }
        };

        self::assertFalse($index->create());
        self::assertNull($spy->before, 'the index was made meanwhile');
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * An index another deploy drops between the list of indexes and its
     * dropping here is not reported as dropped.
     */
    public function testAnIndexDroppedMeanwhileIsNotReportedAsDropped(): void
    {
        $old = $this->index(['user_id' => IndexField::text('user_id')]);
        $old->create();
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        $spy->before = function (string $command, mixed ...$arguments) use ($spy): void {
            if ('FT.DROPINDEX' === $command && \is_string($arguments[0] ?? null)) {
                $spy->before = null;
                $this->redis->rawCommand('FT.DROPINDEX', $arguments[0]);
            }
        };

        self::assertSame([], $index->dropOthers());
        self::assertNull($spy->before, 'the index was dropped meanwhile');
        self::assertSame([], self::indexesOf($this->redis, $this->prefix));
        $spy->close();
    }

    /**
     * A failure that may have left an answer on the connection closes it,
     * so the next command reads its own answer.
     */
    public function testAFailureWithoutTheServersAnswerClosesTheConnection(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $index = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($spy, $this->prefix, 60));
        self::ready($index);
        $id = $this->liveId(['user_id' => 'alice']);
        $spy->before = static function (string $command) use ($spy): void {
            if ('FT.SEARCH' === $command) {
                $spy->before = null;

                throw new \RedisException('read error on connection');
            }
        };

        try {
            $index->count('*');
            self::fail('the search went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('read error on connection', $e->getMessage());
        }

        self::assertFalse($spy->isConnected(), 'the connection is closed');
        self::assertSame([$id], $index->ids('@user_id:'.SessionIndex::tag('alice')));
        $spy->close();
    }

    /**
     * The index reads replies as the server wrote them, and leaves the client
     * reading them as it did before, after a refusal too.
     */
    public function testTheClientKeepsItsWayOfReadingReplies(): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        $other = $this->index(['user_id' => IndexField::text('user_id')]);
        $calls = [
            'create' => static fn (): bool => $index->create(),
            'status' => static fn (): mixed => $index->status(),
            'count' => static fn (): int => $index->count('*'),
            'search' => static fn (): mixed => $index->search('*'),
            'ids' => static fn (): array => $index->ids('*'),
            'a refused query' => static fn (): int => $index->count('@nope:{x}'),
            'a missing index' => static fn (): int => $other->count('*'),
            'drop' => static fn (): array => $index->drop(),
        ];

        foreach ([false, true, false] as $literal) {
            foreach ($calls as $what => $call) {
                $this->redis->setOption(\Redis::OPT_REPLY_LITERAL, $literal);

                try {
                    $call();
                } catch (StoreException) {
                    // the option counts after a refusal too
                }

                self::assertSame($literal, (bool) $this->redis->getOption(\Redis::OPT_REPLY_LITERAL), $what);
            }
        }
    }

    public function testTheNameIsTheConfiguredOneAndTheMarkOfTheFields(): void
    {
        $fields = ['user_id' => IndexField::tag('user_id')];
        $index = $this->index($fields, $this->prefix.':admin');

        self::assertMatchesRegularExpression('/^'.preg_quote($this->prefix, '/').':admin:[0-9a-f]{12}\z/', $index->name());
        self::assertSame($index->name(), $this->index($fields, $this->prefix.':admin')->name(), 'the same fields, the same name');
        self::assertNotSame($index->name(), $this->index(['user_id' => IndexField::text('user_id')], $this->prefix.':admin')->name());
        self::assertNotSame($index->name(), $this->index(['user' => IndexField::tag('user_id')], $this->prefix.':admin')->name());
    }

    /**
     * RediSearch indexes database 0 only, and a search from another one
     * reads database 0's sessions: both are refused.
     */
    public function testADatabaseOtherThanZeroIsRefused(): void
    {
        $id = $this->liveId(['user_id' => 'alice']);
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);
        self::ready($index);
        $other = Connection::connect();
        $other->select(1);
        $elsewhere = $this->index(['user_id' => IndexField::tag('user_id')], store: new RedisJsonSessionStore($other, $this->prefix, 60));
        // missing on the server: a search there makes none either
        $missing = $this->index(['user_id' => IndexField::text('user_id')], store: new RedisJsonSessionStore($other, $this->prefix, 60));

        foreach ([static fn (): int => $elsewhere->count('*'), static fn (): bool => $elsewhere->create(), static fn (): mixed => $elsewhere->status(), static fn (): array => $missing->ids('*')] as $call) {
            try {
                $call();
                self::fail('the call went through on database 1');
            } catch (StoreException $e) {
                self::assertStringContainsString('database 0 only', $e->getMessage());
            }
        }

        self::assertSame([$id], $index->ids('*'));
        self::assertSame([$index->name()], self::indexesOf($this->redis, $this->prefix));
        $other->close();
    }

    /**
     * @return iterable<string, array{\Closure(SessionIndex): mixed, string}>
     */
    public static function refusedCalls(): iterable
    {
        yield 'an empty query' => [static fn (SessionIndex $index): int => $index->count(' '), '"*" finds every session'];
        yield 'no hit on a page' => [static fn (SessionIndex $index): array => $index->ids('*', 0), 'at least one hit'];
        yield 'a negative offset' => [static fn (SessionIndex $index): mixed => $index->search('*', 10, -1), 'must not be negative'];
        yield 'an unknown field to sort by' => [static fn (SessionIndex $index): array => $index->ids('*', sortBy: 'nope'), 'no field "nope"'];
    }

    /**
     * @param \Closure(SessionIndex): mixed $call
     */
    #[DataProvider('refusedCalls')]
    public function testACallOutOfRangeIsRefusedBeforeTheServer(\Closure $call, string $message): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $call($index);
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore): SessionIndex, string}>
     */
    public static function refusedIndexes(): iterable
    {
        yield 'no field' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, []), 'at least one field'];
        yield 'a field name with a dash' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, ['user-id' => IndexField::tag('user_id')]), '"user-id" given'];
        // @phpstan-ignore argument.type
        yield 'a field name of digits' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, [IndexField::tag('user_id')]), '"0" given'];
        yield 'the key field' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, ['__key' => IndexField::tag('user_id')]), '"__key" given'];
        yield 'a name with a space' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, ['a' => IndexField::tag('a')], 'my index'), 'without spaces'];
        yield 'a name that is not UTF-8' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, ['a' => IndexField::tag('a')], "shop\xff"), 'must be a UTF-8 string'];
        yield 'a path into the metadata' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, ['a' => IndexField::tag('a')], null, '_meta'), 'reserved for the metadata'];
        yield 'a path beginning with a space' => [static fn (RedisJsonSessionStore $store): SessionIndex => new SessionIndex($store, ['a' => IndexField::tag(' a')]), 'must not begin with a space'];
    }

    /**
     * @param \Closure(RedisJsonSessionStore): SessionIndex $make
     */
    #[DataProvider('refusedIndexes')]
    public function testAnIndexOfFieldsItCannotServeIsRefused(\Closure $make, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $make($this->store());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function prefixesWithALineBreak(): iterable
    {
        yield 'a line feed' => ["\n"];
        yield 'a carriage return' => ["\r"];
        yield 'a NUL' => ["\0"];
    }

    /**
     * The server describes such a prefix in another form, so the index would
     * never be the configured one; a name of the index's own does not help.
     */
    #[DataProvider('prefixesWithALineBreak')]
    public function testAStoreWhosePrefixHoldsALineBreakIsRefused(string $character): void
    {
        $store = new RedisJsonSessionStore($this->redis, $this->prefix.$character.'shop', 60);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('whose prefix holds a line feed, a carriage return or a NUL');

        new SessionIndex($store, ['a' => IndexField::tag('a')], 'shop');
    }

    /**
     * A path of IndexField that is no attribute's name or list of keys.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function refusedPaths(): iterable
    {
        yield 'an empty name' => ['', 'a non-empty UTF-8 string'];
        yield 'an empty list' => [[], 'an attribute\'s name or a non-empty list of keys'];
        yield 'a map' => [['a' => 'b'], 'an attribute\'s name or a non-empty list of keys'];
        yield 'an empty key' => [['a', ''], 'a non-empty UTF-8 string'];
        yield 'a key that is no string' => [['a', 1.5], 'a non-empty UTF-8 string'];
        yield 'a key that is not UTF-8' => [['a', "\xff"], 'a non-empty UTF-8 string'];
        yield 'a key beginning with a space' => [['a', ' b'], 'must not begin with a space'];
        yield 'a key with a line feed' => ["user\nid", 'must not hold a line feed, a carriage return or a NUL'];
        yield 'a key with a carriage return' => [['a', "b\r"], 'must not hold a line feed, a carriage return or a NUL'];
        yield 'a key with a NUL' => [['a', "b\0c"], 'must not hold a line feed, a carriage return or a NUL'];
    }

    #[DataProvider('refusedPaths')]
    public function testAPathOfAnotherShapeIsRefused(mixed $path, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        // @phpstan-ignore argument.type
        IndexField::tag($path);
    }

    /**
     * The characters a key may hold that the server reads where the store
     * wrote them.
     *
     * @return iterable<string, array{string}>
     */
    public static function keptCharacters(): iterable
    {
        yield 'a tab' => ["a\tb"];
        yield 'a space inside' => ['a b'];
        yield 'a space at the end' => ['a '];
    }

    #[DataProvider('keptCharacters')]
    public function testAKeyWithOtherCharactersIsRead(string $name): void
    {
        $id = self::unusedId();
        $this->store()->set($id, ['_sf2_attributes', $name], 'x');
        $index = $this->index(['value' => IndexField::tag($name)]);
        self::ready($index);

        self::assertSame([$id], $index->ids('@value:'.SessionIndex::tag('x')));
    }

    /**
     * A document planted past the store, in the layout it documents.
     *
     * @param array<string, mixed> $document
     */
    private function plant(string $id, array $document): void
    {
        self::assertTrue($this->redis->rawCommand('JSON.SET', $this->prefix.':{'.$id.'}', '$', json_encode($document, \JSON_THROW_ON_ERROR)));
        self::assertTrue($this->redis->expire($this->prefix.':{'.$id.'}', 60));
    }

    /**
     * Each hit's id with whether it is the copy an id change keeps aside and
     * the user it holds, in the order of the ids.
     *
     * @return array<string, array{bool, mixed}>
     */
    private static function found(SearchResult $result): array
    {
        $found = [];

        foreach ($result as $hit) {
            $found[$hit->id] = [$hit->moving, $hit->attributes['user_id'] ?? null];
        }

        ksort($found);

        return $found;
    }

    /**
     * A page's total and the ids of its hits.
     *
     * @return array{int, list<string>}
     */
    private static function totalAndIds(SearchResult $page): array
    {
        return [$page->total, array_map(static fn (SessionHit $hit): string => $hit->id, $page->hits)];
    }

    /**
     * What the call of this name answers when it finds every session planted:
     * the total, and the last of them by their visits.
     *
     * @param list<string> $ids
     */
    private static function lastOfAll(string $method, array $ids): mixed
    {
        $last = $ids[\count($ids) - 1];

        return match ($method) {
            'count' => \count($ids),
            'search' => [\count($ids), [$last]],
            default => [$last],
        };
    }

    /**
     * The call of this name for the last of so many sessions by their visits.
     */
    private static function lastPage(SessionIndex $index, string $method, int $total): mixed
    {
        return match ($method) {
            'count' => $index->count('*'),
            'search' => self::totalAndIds($index->search('*', 1, $total - 1, 'visits')),
            default => $index->ids('*', 1, $total - 1, 'visits'),
        };
    }

    /**
     * Each search of every session, by its name.
     *
     * @return array<string, \Closure(): mixed>
     */
    private static function searchesOf(SessionIndex $index): array
    {
        return [
            'count' => static fn (): mixed => $index->count('*'),
            'search' => static fn (): mixed => $index->search('*'),
            'ids' => static fn (): mixed => $index->ids('*'),
        ];
    }

    /**
     * FT.INFO's reply with this name changed, so that it holds no value of it.
     *
     * @param array<mixed> $reply
     *
     * @return array<mixed>
     */
    private static function renamed(array $reply, string $name): array
    {
        foreach ($reply as $i => $value) {
            if ($name === $value) {
                $reply[$i] = $name.' renamed';
            }
        }

        self::assertNotContains($name, $reply);

        return $reply;
    }

    private function serverTime(): int
    {
        $time = $this->redis->time();
        self::assertIsArray($time);

        return (int) $time[0];
    }

    /**
     * The first step of an id change, as the store takes it: the document
     * kept aside under the old id. Answers the document.
     */
    private function leave(string $id, string $newId): string
    {
        $reply = $this->fcall('leave', [$this->prefix.':{'.$id.'}', $this->prefix.':{'.$id.'}:ended', $this->prefix.':{'.$id.'}:moving'], [(string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), $newId, '0', '240000']);

        self::assertIsArray($reply);
        self::assertSame('left', $reply[0] ?? null);
        self::assertIsString($reply[1] ?? null);

        return $reply[1];
    }

    /**
     * The second step: the document under the new id.
     */
    private function arrive(string $newId, string $document): void
    {
        self::assertSame(1, $this->fcall('arrive', [$this->prefix.':{'.$newId.'}', $this->prefix.':{'.$newId.'}:ended'], ['60000', $document, '0']));
    }

    /**
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    private function fcall(string $function, array $keys, array $arguments): mixed
    {
        // any call of the store loads the library when it is missing
        $this->store()->touch(self::unusedId());
        $this->redis->clearLastError();
        $reply = $this->redis->rawCommand('FCALL', RedisJsonSessionStore::libraryName().'_'.$function, (string) \count($keys), ...$keys, ...$arguments);
        self::assertNull($this->redis->getLastError(), 'the function ran');

        return $reply;
    }
}
