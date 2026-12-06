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

    public function testASearchOfAMissingIndexNamesTheCommandThatMakesIt(): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id')]);

        foreach ([static fn (): int => $index->count('*'), static fn (): array => $index->ids('*'), static fn (): mixed => $index->search('*')] as $search) {
            try {
                $search();
                self::fail('the search went through');
            } catch (StoreException $e) {
                self::assertStringContainsString('realtime-session:index:create', $e->getMessage());
                self::assertStringContainsString($index->name(), $e->getMessage());
            }
        }

        self::assertSame([], self::indexesOf($this->redis, $this->prefix), 'a search makes no index');
    }

    /**
     * The fields mark the index's name: other fields make another index,
     * which create() makes beside the one there is; a search of the new
     * fields fails until then, and dropOthers() drops the old one.
     */
    public function testOtherFieldsMakeAnotherIndexThatCreateMakes(): void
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

        try {
            $new->count('*');
            self::fail('the search of other fields went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('realtime-session:index:create', $e->getMessage());
        }

        self::assertTrue($new->create());
        $status = self::built($new);
        self::assertTrue($status->isReady());
        self::assertSame([$old->name()], $status->others);
        self::assertSame(1, $old->count('*'), 'the old index stays until dropOthers()');
        self::assertSame([$id], $new->ids('@visits:'.SessionIndex::range(3, 3)));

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
     * as configured but for one part; none for an index made as configured.
     *
     * @return iterable<string, array{list<string>, string|null}>
     */
    public static function differences(): iterable
    {
        yield 'as configured' => [['NONE'], null];
        yield 'a hash index' => [['ON', 'HASH'], 'it indexes other keys than JSON documents'];
        yield 'a filter on the key' => [['FILTER', '!contains(@__key, ":moving")'], 'it leaves out keys by a filter'];
        yield 'a text in place of a tag' => [['TYPE', 'user_id', 'TEXT'], 'its field "user_id" is no tag field'];
        yield 'a stemmed text' => [['TYPE', 'note', 'TEXT'], 'its field "note" matches word stems'];
        yield 'a field missing' => [['DROP', 'note'], 'it has no field "note"'];
        yield 'sortable where it is not' => [['SORTABLE', 'note'], 'its field "note" is sortable'];
    }

    /**
     * @param list<string> $change
     */
    #[DataProvider('differences')]
    public function testStatusSaysHowTheIndexOfTheNameDiffers(array $change, ?string $difference): void
    {
        $index = $this->index(['user_id' => IndexField::tag('user_id'), 'note' => IndexField::text('note')]);
        $fields = [
            'user_id' => ['$["_sf2_attributes"]["user_id"]', 'AS', 'user_id', 'TAG', 'CASESENSITIVE'],
            'note' => ['$["_sf2_attributes"]["note"]', 'AS', 'note', 'TEXT', 'NOSTEM'],
        ];
        $on = 'JSON';
        $filter = [];

        match ($change[0]) {
            'ON' => $on = $change[1],
            'FILTER' => $filter = $change,
            'TYPE' => $fields[$change[1]] = [$fields[$change[1]][0], 'AS', $change[1], $change[2]],
            'DROP' => $fields = array_diff_key($fields, [$change[1] => true]),
            'SORTABLE' => $fields[$change[1]][] = 'SORTABLE',
            'NONE' => null,
            default => self::fail('no such change'),
        };

        $this->redis->rawCommand('FT.CREATE', $index->name(), 'ON', $on, 'PREFIX', '1', $this->prefix.':{', ...$filter, ...['STOPWORDS', '0', 'SCHEMA'], ...array_merge(...array_values($fields)));

        self::assertSame(null === $difference ? [] : [$difference], $index->status()->differences);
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

        foreach ([static fn (): int => $elsewhere->count('*'), static fn (): bool => $elsewhere->create(), static fn (): mixed => $elsewhere->status()] as $call) {
            try {
                $call();
                self::fail('the call went through on database 1');
            } catch (StoreException $e) {
                self::assertStringContainsString('database 0 only', $e->getMessage());
            }
        }

        self::assertSame([$id], $index->ids('*'));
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
