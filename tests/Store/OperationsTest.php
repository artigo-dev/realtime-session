<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Store\PathConflictException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionState;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;

/**
 * The operations of the store contract one by one, on a live id.
 */
final class OperationsTest extends StoreTestCase
{
    public function testTouchOfAnUnknownIdIsEmptyAndCreatesNothing(): void
    {
        $id = self::id();

        $status = $this->store()->touch($id);

        self::assertSame(SessionState::Empty, $status->state);
        self::assertTrue($status->isEmpty());
        self::assertNull($status->created);
        self::assertNull($status->lastUsed);
        self::assertFalse($this->exists($this->documentKey($id)), 'touch creates nothing');
    }

    public function testTouchOfAWrittenSessionIsLiveWithTheTimesOfTheServer(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $serverTime = $this->serverTime();

        $status = $store->touch($id);

        self::assertSame(SessionState::Live, $status->state);
        self::assertTrue($status->isLive());
        self::assertIsInt($status->created);
        self::assertEqualsWithDelta($serverTime, $status->created, 2);
        self::assertSame($status->created, $status->lastUsed, 'the first write stamps both');
    }

    public function testTouchAnswersTheLastUsedTimeFromBeforeItAndStampsANewOne(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $serverTime = $this->serverTime();
        $this->redis->rawCommand('JSON.SET', $this->documentKey($id), '$["_meta"]["u"]', (string) ($serverTime - 100));

        $first = $store->touch($id);
        $second = $store->touch($id);

        self::assertSame($serverTime - 100, $first->lastUsed);
        self::assertIsInt($second->lastUsed);
        self::assertEqualsWithDelta($serverTime, $second->lastUsed, 2, 'the first touch stamped the time it ran');
        self::assertSame($first->created, $second->created);
    }

    public function testTouchSaysWhetherTheIdHasADocument(): void
    {
        $store = $this->store();
        $empty = self::id();
        $store->set($empty, ['a'], []);
        $live = self::id();
        $store->set($live, ['a'], 1);
        $ended = self::id();
        $store->end($ended);

        self::assertFalse($store->touch(self::id())->hasDocument, 'no document');
        self::assertTrue($store->touch($empty)->hasDocument, 'an empty session with its document');
        self::assertSame(SessionState::Empty, $store->touch($empty)->state);
        self::assertTrue($store->touch($live)->hasDocument);
        self::assertFalse($store->touch($ended)->hasDocument);
    }

    /**
     * Some clients misread an integer reply above 2^31 - 1, so the times
     * travel as text.
     */
    public function testTouchAnswersTimesPastTheYear2038(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $this->redis->rawCommand('JSON.SET', $this->documentKey($id), '$["_meta"]', '{"c":4102444800,"u":4102444801}');

        $status = $store->touch($id);

        self::assertSame(4102444800, $status->created);
        self::assertSame(4102444801, $status->lastUsed);
    }

    public function testTouchAnswersNoTimeForMetadataThatHoldsNone(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $this->redis->rawCommand('JSON.SET', $this->documentKey($id), '$["_meta"]', '{"c":"yesterday","u":-5}');

        $status = $store->touch($id);

        self::assertNull($status->created);
        self::assertNull($status->lastUsed);
    }

    public function testTouchRefreshesTheLifetime(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $this->redis->pExpire($this->documentKey($id), 5_000);

        $store->touch($id);

        $ttl = $this->redis->pttl($this->documentKey($id));
        self::assertIsInt($ttl);
        self::assertGreaterThan(55_000, $ttl);
        self::assertLessThanOrEqual(60_000, $ttl);
    }

    public function testASessionThatHoldsOnlyItsMetadataIsEmpty(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $store->remove($id, ['a']);

        $status = $store->touch($id);

        self::assertSame(SessionState::Empty, $status->state);
        self::assertIsInt($status->created, 'the metadata is there');
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore, string): mixed}>
     */
    public static function emptiedSessions(): iterable
    {
        yield 'a map emptied by remove' => [static function (RedisJsonSessionStore $store, string $id): void {
            $store->set($id, ['bag', 'x'], 1);
            $store->remove($id, ['bag', 'x']);
        }];
        yield 'a map emptied by take' => [static function (RedisJsonSessionStore $store, string $id): void {
            $store->set($id, ['flash', 'notice'], ['saved']);
            $store->take($id, ['flash', 'notice']);
        }];
        yield 'a list appended to, then taken out of its map' => [static function (RedisJsonSessionStore $store, string $id): void {
            $store->append($id, ['bag', 'log'], 'entry');
            $store->take($id, ['bag', 'log']);
        }];
        // append keeps at least one entry, so set is the way to an empty list
        yield 'an empty list' => [static fn (RedisJsonSessionStore $store, string $id): bool => $store->set($id, ['list'], [])];
        yield 'empty maps and lists side by side' => [static function (RedisJsonSessionStore $store, string $id): void {
            $store->set($id, ['bag', 'x'], 1);
            $store->set($id, ['list'], [1]);
            $store->set($id, ['other', 'y', 'z'], 'deep');
            $store->remove($id, ['bag', 'x']);
            $store->set($id, ['list'], []);
            $store->take($id, ['other', 'y']);
        }];
    }

    /**
     * @param \Closure(RedisJsonSessionStore, string): mixed $writes
     */
    #[DataProvider('emptiedSessions')]
    public function testASessionWhoseTopLevelValuesAreAllEmptyIsEmpty(\Closure $writes): void
    {
        $store = $this->store();
        $id = self::id();
        $writes($store, $id);

        $status = $store->touch($id);

        self::assertSame(SessionState::Empty, $status->state);
        self::assertIsInt($status->created, 'the document and its metadata are there');
        self::assertNotSame([], $store->all($id), 'the empty values are stored all the same');
    }

    /**
     * @return iterable<string, array{list<string>, mixed}>
     */
    public static function valuesThatMakeASessionLive(): iterable
    {
        yield 'null' => [['v'], null];
        yield 'false' => [['v'], false];
        yield 'zero' => [['v'], 0];
        yield 'empty string' => [['v'], ''];
        yield 'a list with an entry' => [['v'], [0]];
        yield 'a map with an empty list in it' => [['v'], ['a' => []]];
        yield 'an empty list below a map' => [['bag', 'a'], []];
        yield 'an object, a stored map' => [['v'], new Money(0, 'EUR')];
        yield 'a string that is not UTF-8, a stored leaf' => [['v'], "\xff\xfe"];
    }

    /**
     * @param list<string> $path
     */
    #[DataProvider('valuesThatMakeASessionLive')]
    public function testATopLevelValueThatIsNoEmptyMapOrListMakesTheSessionLive(array $path, mixed $value): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['empty', 'x'], 1);
        $store->remove($id, ['empty', 'x']);

        $store->set($id, $path, $value);

        self::assertSame(SessionState::Live, $store->touch($id)->state);
    }

    public function testEmptinessBelowTheTopLevelIsNotLookedInto(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['bag', 'a', 'b'], 1);

        $store->remove($id, ['bag', 'a', 'b']);

        self::assertSame(['bag' => ['a' => []]], $store->all($id));
        self::assertSame(SessionState::Live, $store->touch($id)->state);
    }

    public function testTheStateFollowsTheValues(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['bag', 'x'], 1);
        self::assertSame(SessionState::Live, $store->touch($id)->state);

        $store->remove($id, ['bag', 'x']);
        self::assertSame(SessionState::Empty, $store->touch($id)->state);

        $store->set($id, ['n'], null);
        self::assertSame(SessionState::Live, $store->touch($id)->state);

        $store->take($id, ['n']);
        self::assertSame(SessionState::Empty, $store->touch($id)->state);
    }

    /**
     * A key is never put into a path by touch, so no name can trip it; the
     * metadata key here needs escaping in a path as well.
     */
    #[DataProviderExternal(ValueEncodingTest::class, 'segments')]
    public function testTouchReadsATopLevelKeyOfAnyName(string $key): void
    {
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, metaKey: 'me"ta\\');
        $id = self::id();

        $store->set($id, [$key, 'x'], 1);
        self::assertSame(SessionState::Live, $store->touch($id)->state);

        $store->remove($id, [$key, 'x']);
        self::assertSame(SessionState::Empty, $store->touch($id)->state);
        self::assertSame([$key => []], $store->all($id));

        $store->set($id, [$key], null);
        self::assertSame(SessionState::Live, $store->touch($id)->state);
    }

    /**
     * @return iterable<string, array{string, SessionState}>
     */
    public static function documentsWrittenPastTheStore(): iterable
    {
        yield 'no key' => ['{}', SessionState::Empty];
        yield 'only empty values' => ['{"a":{},"b":[]}', SessionState::Empty];
        yield 'metadata that is no object, and an empty map' => ['{"_meta":"broken","a":{}}', SessionState::Empty];
        yield 'metadata that is an empty object' => ['{"_meta":{}}', SessionState::Empty];
        yield 'a null beside empty values' => ['{"a":{},"b":[],"c":null}', SessionState::Live];
        yield 'an empty map in a map' => ['{"_meta":{"c":1,"u":1},"a":{"b":{}}}', SessionState::Live];
    }

    #[DataProvider('documentsWrittenPastTheStore')]
    public function testTouchJudgesADocumentWrittenPastTheStoreByTheSameRule(string $json, SessionState $state): void
    {
        $id = self::id();
        $this->plantDocument($id, $json);

        self::assertSame($state, $this->store()->touch($id)->state);
        self::assertIsArray($this->document($id)['_meta'] ?? null, 'it has metadata now');
    }

    public function testTouchOfADocumentWithoutMetadataGivesItSomeAndCountsOnlyData(): void
    {
        $id = self::id();
        $this->plantDocument($id, '{"a":1}');

        $status = $this->store()->touch($id);

        self::assertSame(SessionState::Live, $status->state);
        self::assertNull($status->created);
        self::assertNull($status->lastUsed);
        self::assertIsArray($this->document($id)['_meta'] ?? null);
    }

    public function testGetAnswersTheValueAndNullWhereThereIsNone(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['basket', 'products'], ['a' => 1, 'b' => 2]);

        self::assertSame(['a' => 1, 'b' => 2], $store->get($id, ['basket', 'products']));
        self::assertSame(['products' => ['a' => 1, 'b' => 2]], $store->get($id, ['basket']));
        self::assertNull($store->get($id, ['basket', 'missing']));
        self::assertNull($store->get($id, ['basket', 'products', 'a', 'deeper']));
        self::assertNull($store->get(self::id(), ['anything']));
    }

    public function testGetAnswersTheDefaultOnlyWhereNothingIsStored(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['n'], null);
        $store->set($id, ['f'], false);
        $store->set($id, ['list'], []);

        self::assertNull($store->get($id, ['n'], 'default'), 'a stored null is something');
        self::assertFalse($store->get($id, ['f'], 'default'));
        self::assertSame([], $store->get($id, ['list'], 'default'));
        self::assertSame('default', $store->get($id, ['missing'], 'default'));
        self::assertSame('default', $store->get($id, ['n', 'below'], 'default'));
        self::assertSame('default', $store->get(self::id(), ['n'], 'default'), 'no document');
        $store->end($id);
        self::assertSame('default', $store->get($id, ['n'], 'default'), 'an ended id');
    }

    public function testReadsCreateNothing(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->get($id, ['a']);
        $store->has($id, ['a']);
        $store->getMany($id, [['a'], ['b']]);
        $store->all($id);
        $store->take($id, ['a']);
        $store->remove($id, ['a']);

        self::assertFalse($this->exists($this->documentKey($id)));
    }

    public function testHasTellsAStoredNullFromNothing(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a', 'b'], null);

        self::assertTrue($store->has($id, ['a', 'b']));
        self::assertNull($store->get($id, ['a', 'b']));
        self::assertTrue($store->has($id, ['a']));
        self::assertFalse($store->has($id, ['a', 'c']));
        self::assertFalse($store->has(self::id(), ['a']));
    }

    public function testGetManyAnswersTheValuesInThePathsOrderInOneRoundTrip(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy);
        $id = self::id();
        $store->set($id, ['a', 'b'], 1);
        $store->set($id, ['c'], 'two');
        $spy->commands = [];

        $values = $store->getMany($id, [['c'], ['missing'], ['a', 'b'], ['a'], ['c']]);

        self::assertSame(['two', null, 1, ['b' => 1], 'two'], $values);
        self::assertCount(1, $spy->commands, 'one round trip');
        self::assertSame([], $store->getMany($id, []));
        self::assertSame([null, null], $store->getMany(self::id(), [['a'], ['b']]));
    }

    public function testAllAnswersTheDocumentWithoutItsMetadata(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $store->set($id, ['b', 'c'], [1, 2]);

        self::assertSame(['a' => 1, 'b' => ['c' => [1, 2]]], $store->all($id));
        self::assertSame([], $store->all(self::id()));
        self::assertArrayHasKey('_meta', $this->document($id) ?? [], 'the metadata is stored all the same');
    }

    public function testSetCreatesTheDocumentTheParentsAndTheMetadata(): void
    {
        $store = $this->store();
        $id = self::id();

        self::assertTrue($store->set($id, ['a', 'b', 'c'], 1));

        $document = $this->document($id);
        self::assertSame(['b' => ['c' => 1]], $document['a'] ?? null);
        self::assertIsArray($document['_meta'] ?? null);
        self::assertIsInt($document['_meta']['c'] ?? null);
        self::assertIsInt($document['_meta']['u'] ?? null);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function pathsBlocked(): iterable
    {
        yield 'a number' => [['number', 'x'], ['number']];
        yield 'a string' => [['text', 'x'], ['text']];
        yield 'a null' => [['null', 'x'], ['null']];
        yield 'false' => [['false', 'x'], ['false']];
        yield 'a list with entries' => [['list', 'x'], ['list']];
        yield 'a list with entries, two levels up' => [['list', 'x', 'y'], ['list']];
        yield 'a scalar inside a map' => [['map', 'k', 'x'], ['map', 'k']];
        yield 'a leaf' => [['leaf', 'x'], ['leaf']];
    }

    /**
     * A path goes through maps only; a value in its way is never replaced.
     *
     * @param list<string> $path
     * @param list<string> $blocked
     */
    #[DataProvider('pathsBlocked')]
    public function testAWriteThroughAValueInTheWayIsAConflictAndChangesNothing(array $path, array $blocked): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['number'], 5);
        $store->set($id, ['text'], 'value');
        $store->set($id, ['null'], null);
        $store->set($id, ['false'], false);
        $store->set($id, ['list'], [1, 2]);
        $store->set($id, ['map'], ['k' => 1]);
        $store->set($id, ['leaf'], "\xff\xfe");
        $store->lock($id, $path);
        $before = $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$');

        foreach (['set' => static fn () => $store->set($id, $path, 1), 'increment' => static fn () => $store->increment($id, $path), 'append' => static fn () => $store->append($id, $path, 'e')] as $write => $call) {
            try {
                $call();
                self::fail($write.' wrote through '.json_encode($blocked));
            } catch (PathConflictException $e) {
                self::assertSame($blocked, $e->path, $write);
            }
        }

        self::assertSame($before, $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$'), 'nothing changed');
        self::assertTrue($this->exists($this->lockKey($id, $path)), 'the lock on the path is still held');
    }

    public function testAMissingLevelAndAnEmptyListOrMapOnThePathBecomeMaps(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['emptyList'], []);
        $store->set($id, ['emptyMap', 'k'], 1);
        $store->remove($id, ['emptyMap', 'k']);
        self::assertSame('[{}]', $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$["emptyMap"]'), 'an empty map');

        self::assertTrue($store->set($id, ['emptyList', 'a', 'b'], 1));
        self::assertTrue($store->set($id, ['emptyMap', 'a'], 2));
        self::assertTrue($store->set($id, ['missing', 'a', 'b'], 3));

        self::assertSame(['emptyList' => ['a' => ['b' => 1]], 'emptyMap' => ['a' => 2], 'missing' => ['a' => ['b' => 3]]], $store->all($id));
    }

    public function testTheEntriesOfAListAreNotAddressable(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['list'], ['first', 'second']);

        self::assertNull($store->get($id, ['list', '0']));
        self::assertFalse($store->has($id, ['list', '0']));

        $this->expectException(PathConflictException::class);
        $store->set($id, ['list', '0'], 'replaced');
    }

    public function testSetReplacesWhatIsAtThePathItself(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 5);
        $store->set($id, ['list'], [1, 2]);

        self::assertTrue($store->set($id, ['a'], ['b' => 1]));
        self::assertTrue($store->set($id, ['list'], 'text'));

        self::assertSame(['b' => 1], $store->get($id, ['a']));
        self::assertSame('text', $store->get($id, ['list']));
    }

    public function testSetLeavesTheSiblingsAlone(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['ns', 'x'], 1);
        $store->set($id, ['ns', 'y'], 2);
        $store->set($id, ['ns', 'x'], 3);

        self::assertSame(['x' => 3, 'y' => 2], $store->get($id, ['ns']));
    }

    public function testRemoveRemovesTheValueAndNeverCreatesTheDocument(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a', 'b'], 1);
        $store->set($id, ['ns'], ['x' => 1]);

        self::assertTrue($store->remove($id, ['a', 'b']));
        self::assertTrue($store->remove($id, ['ns']));
        self::assertTrue($store->remove($id, ['missing', 'path']), 'nothing to remove is no refusal');

        self::assertSame([], $store->get($id, ['a']));
        self::assertFalse($store->has($id, ['ns']));

        $unwritten = self::id();
        self::assertTrue($store->remove($unwritten, ['x']));
        self::assertFalse($this->exists($this->documentKey($unwritten)));
    }

    public function testTakeReadsAndRemovesInOneStep(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy);
        $id = self::id();
        $store->set($id, ['flash', 'notice'], ['saved']);
        $spy->commands = [];

        self::assertSame(['saved'], $store->take($id, ['flash', 'notice']));
        self::assertCount(1, $spy->commands, 'one round trip');
        self::assertFalse($store->has($id, ['flash', 'notice']));
        self::assertNull($store->take($id, ['flash', 'notice']));
        self::assertNull($store->take(self::id(), ['flash']));
    }

    public function testTakeOfAStoredNullAnswersNullAndRemovesIt(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['n'], null);

        self::assertNull($store->take($id, ['n']));
        self::assertFalse($store->has($id, ['n']));
    }

    public function testIncrementAnswersTheNewNumberStartingFromZero(): void
    {
        $store = $this->store();
        $id = self::id();

        self::assertSame(1, $store->increment($id, ['counter']));
        self::assertSame(3, $store->increment($id, ['counter'], 2));
        self::assertSame(-1, $store->increment($id, ['counter'], -4));
        self::assertSame(0.5, $store->increment($id, ['stats', 'ratio'], 0.5));
        self::assertSame(1.0, $store->increment($id, ['stats', 'ratio'], 0.5));
        self::assertSame(-1, $store->get($id, ['counter']));
    }

    public function testIncrementStartsFromZeroOnAnEmptyListOrMap(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['list'], []);
        $store->set($id, ['map', 'k'], 1);
        $store->remove($id, ['map', 'k']);

        self::assertSame(2, $store->increment($id, ['list'], 2));
        self::assertSame(0.5, $store->increment($id, ['map'], 0.5));
        self::assertSame(['list' => 2, 'map' => 0.5], $store->all($id));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noNumbers(): iterable
    {
        yield 'a string' => ['text'];
        yield 'a numeric string' => ['5'];
        yield 'null' => [null];
        yield 'true' => [true];
        yield 'a list with entries' => [[1]];
        yield 'a map with entries' => [['k' => 1]];
        yield 'a leaf' => ["\xff\xfe"];
        yield 'an object' => [new Money(1, 'EUR')];
    }

    #[DataProvider('noNumbers')]
    public function testIncrementOfAValueThatIsNoNumberIsAConflictAndKeepsIt(mixed $value): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['n'], $value);

        try {
            $store->increment($id, ['n'], 2);
            self::fail('the value was taken over');
        } catch (PathConflictException $e) {
            self::assertSame(['n'], $e->path);
        }

        self::assertEquals($value, $store->get($id, ['n']));
    }

    /**
     * @return iterable<string, array{int|float, int|float}>
     */
    public static function sumsOutOfRange(): iterable
    {
        yield 'above the largest int' => [\PHP_INT_MAX, 1];
        yield 'below the smallest int' => [\PHP_INT_MIN, -1];
        yield 'above the largest float' => [1.7e308, 1.7e308];
        yield 'below the smallest float' => [-1.7e308, -1.7e308];
    }

    #[DataProvider('sumsOutOfRange')]
    public function testASumOutOfRangeThrowsAndLeavesTheNumberAsItWas(int|float $stored, int|float $by): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['n'], $stored);
        $failure = null;

        try {
            $store->increment($id, ['n'], $by);
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure);
        self::assertNotInstanceOf(PathConflictException::class, $failure);
        self::assertStringContainsString('out of range', $failure->getMessage());
        self::assertSame($stored, $store->get($id, ['n']));
    }

    public function testAppendCreatesTheListAndKeepsTheNewestEntries(): void
    {
        $store = $this->store();
        $id = self::id();

        self::assertTrue($store->append($id, ['basket', 'products'], 'a'));
        self::assertTrue($store->append($id, ['basket', 'products'], ['id' => 2]));
        self::assertSame(['a', ['id' => 2]], $store->get($id, ['basket', 'products']));

        for ($entry = 0; $entry < 5; ++$entry) {
            $store->append($id, ['log'], 'e'.$entry, 3);
        }

        self::assertSame(['e2', 'e3', 'e4'], $store->get($id, ['log']));
    }

    public function testAppendMakesAnEmptyMapAList(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['map', 'k'], 1);
        $store->remove($id, ['map', 'k']);
        $store->set($id, ['list'], []);

        self::assertTrue($store->append($id, ['map'], 'a'));
        self::assertTrue($store->append($id, ['list'], 'b'));

        self::assertSame(['map' => ['a'], 'list' => ['b']], $store->all($id));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noLists(): iterable
    {
        yield 'a number' => [5];
        yield 'a string' => ['text'];
        yield 'null' => [null];
        yield 'false' => [false];
        yield 'a map with entries' => [['k' => 1]];
        yield 'a leaf' => ["\xff\xfe"];
        yield 'an object' => [new Money(1, 'EUR')];
    }

    #[DataProvider('noLists')]
    public function testAppendToAValueThatIsNoListIsAConflictAndKeepsIt(mixed $value): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['x'], $value);

        try {
            $store->append($id, ['x'], 'a');
            self::fail('the value was taken over');
        } catch (PathConflictException $e) {
            self::assertSame(['x'], $e->path);
        }

        self::assertEquals($value, $store->get($id, ['x']));
    }

    public function testEveryWriteSlidesTheLifetime(): void
    {
        $store = $this->store();
        $id = self::id();
        $key = $this->documentKey($id);
        $store->set($id, ['a'], 1);

        foreach ([
            'set' => static fn () => $store->set($id, ['b'], 1),
            'remove' => static fn () => $store->remove($id, ['b']),
            'take' => static fn () => $store->take($id, ['a']),
            'increment' => static fn () => $store->increment($id, ['n']),
            'append' => static fn () => $store->append($id, ['l'], 1),
        ] as $operation => $write) {
            $this->redis->pExpire($key, 5_000);
            $write();
            $ttl = $this->redis->pttl($key);
            self::assertIsInt($ttl);
            self::assertGreaterThan(55_000, $ttl, $operation);
        }
    }

    public function testTheKeysFollowTheDocumentedLayout(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);
        $store->lock($id, ['a', 'b']);

        self::assertSame(['object'], $this->redis->rawCommand('JSON.TYPE', $this->documentKey($id), '$'));
        self::assertTrue($this->exists($this->lockKey($id, ['a', 'b'])));

        $store->end($id);

        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($id)));
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore, string): mixed}>
     */
    public static function operationsThatTakeNoEmptyPath(): iterable
    {
        yield 'get' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->get($id, [])];
        yield 'has' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->has($id, [])];
        yield 'getMany' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->getMany($id, [['a'], []])];
        yield 'set' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->set($id, [], ['a' => 1])];
        yield 'remove' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->remove($id, [])];
        yield 'take' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->take($id, [])];
        yield 'increment' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->increment($id, [])];
        yield 'append' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->append($id, [], 1)];
    }

    /**
     * @param \Closure(RedisJsonSessionStore, string): mixed $operation
     */
    #[DataProvider('operationsThatTakeNoEmptyPath')]
    public function testTheEmptyPathIsTakenOnlyByAllAndTheLocks(\Closure $operation): void
    {
        $store = $this->store();
        $id = self::id();

        try {
            $operation($store, $id);
            self::fail('the empty path was taken');
        } catch (\InvalidArgumentException) {
        }

        $store->lock($id, []);
        $store->release($id, []);
        self::assertSame([], $store->all($id));
        self::assertFalse($this->exists($this->documentKey($id)));
    }

    public function testTheMetadataKeyIsReserved(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a'], 1);

        foreach ([
            static fn () => $store->set($id, ['_meta'], 1),
            static fn () => $store->set($id, ['_meta', 'c'], 1),
            static fn () => $store->get($id, ['_meta']),
            static fn () => $store->remove($id, ['_meta']),
            static fn () => $store->increment($id, ['_meta', 'u']),
        ] as $operation) {
            try {
                $operation();
                self::fail('the metadata key was taken');
            } catch (\InvalidArgumentException) {
            }
        }

        self::assertTrue($store->set($id, ['ns', '_meta'], 'below the top level it is any key'));
        self::assertSame('below the top level it is any key', $store->get($id, ['ns', '_meta']));
    }

    public function testTheMetadataKeyIsAnOption(): void
    {
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, metaKey: '__session');
        $id = self::id();
        $store->set($id, ['_meta'], 'an ordinary key now');

        self::assertSame(['_meta' => 'an ordinary key now'], $store->all($id));
        $meta = $this->document($id)['__session'] ?? null;
        self::assertIsArray($meta);
        self::assertIsInt($meta['c'] ?? null);
        self::assertSame(SessionState::Live, $store->touch($id)->state);
    }

    public function testAnIdTheStoreDoesNotTakeIsRefused(): void
    {
        $store = $this->store();

        foreach (['', '1', 'short', str_repeat('a', 21), str_repeat('a', 129), '{'.str_repeat('a', 30).'}', str_repeat('a', 31).':', str_repeat('a', 32)."\n"] as $id) {
            try {
                $store->touch($id);
                self::fail(\sprintf('"%s" was taken', $id));
            } catch (\InvalidArgumentException $e) {
                // an id is a credential: a message, which may reach a log, does not quote it
                if (\strlen($id) > 4) {
                    self::assertStringNotContainsString($id, $e->getMessage());
                }
            }
        }

        self::assertTrue($store->set(str_repeat('a', 22), ['a'], 1));
        self::assertTrue($store->set(str_repeat('Z-,9', 32), ['a'], 1));
    }

    public function testAClientWithAKeyPrefixOfItsOwnIsRefused(): void
    {
        $redis = Connection::connect();
        $redis->setOption(\Redis::OPT_PREFIX, 'app:');

        $this->expectException(\InvalidArgumentException::class);

        new RedisJsonSessionStore($redis, $this->prefix);
    }

    public function testAPrefixWithABraceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedisJsonSessionStore($this->redis, 'app{x}');
    }

    private function serverTime(): int
    {
        $time = $this->redis->time();

        return \is_array($time) ? (int) $time[0] : time();
    }
}
