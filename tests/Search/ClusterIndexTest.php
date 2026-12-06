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
use Artigo\Session\Search\IndexStatus;
use Artigo\Session\Search\SessionHit;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\SpyCluster;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The index on a Redis Cluster through \RedisCluster: made through one
 * node, it covers the sessions of every master, and each node answers for
 * all of them. Skipped unless REDIS_CLUSTER_DSN names the cluster's seeds.
 */
#[Group('cluster')]
final class ClusterIndexTest extends TestCase
{
    /**
     * Sessions enough that a search right after the index is made finds part
     * of them.
     */
    private const SESSIONS = 2_000;

    /**
     * Sessions enough that the masters take a while to build the index.
     */
    private const BUILD_SESSIONS = 10_000;

    private \RedisCluster $cluster;

    private string $prefix;

    protected function setUp(): void
    {
        $this->cluster = Connection::openCluster();
        IndexTestCase::requireSearch($this->cluster);
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!isset($this->cluster)) {
            return;
        }

        IndexTestCase::dropIndexesOf($this->cluster, $this->prefix);
        Connection::sweep($this->cluster, $this->prefix.':*');
    }

    public function testTheIndexCoversTheSessionsOfEveryMaster(): void
    {
        $store = $this->store();
        $alice = [];
        $masters = [];

        for ($i = 0; $i < 30; ++$i) {
            $id = bin2hex(random_bytes(16));
            $store->set($id, ['_sf2_attributes', 'user_id'], 0 === $i % 3 ? 'alice' : 'bob');
            $store->set($id, ['_sf2_attributes', 'visits'], $i);

            if (0 === $i % 3) {
                $alice[$i] = $id;
            }

            $masters[$this->masterOf($id)] = true;
        }

        self::assertGreaterThan(1, \count($masters), 'the sessions are on more than one master');
        $index = new SessionIndex($store, ['user_id' => IndexField::tag('user_id'), 'visits' => IndexField::numeric('visits', true)]);
        self::assertTrue($index->create());
        $status = $this->built($index);

        self::assertTrue($status->isReady());
        self::assertSame(30, $status->sessions);
        self::assertSame(10, $index->count('@user_id:'.SessionIndex::tag('alice')));
        self::assertSame(array_values($alice), $index->ids('@user_id:'.SessionIndex::tag('alice'), 20, sortBy: 'visits'));
        $page = $index->search('@user_id:'.SessionIndex::tag('alice'), 3, 3, 'visits', false);
        self::assertSame(10, $page->total);
        self::assertSame([$alice[18], $alice[15], $alice[12]], array_map(static fn (SessionHit $hit): string => $hit->id, $page->hits));
        self::assertSame(['user_id' => 'alice', 'visits' => 18], $page->hits[0]->attributes);
    }

    /**
     * Each master answers for the whole index.
     */
    public function testEveryMasterAnswersForTheWholeIndex(): void
    {
        $store = $this->store();

        for ($i = 0; $i < 12; ++$i) {
            $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        }

        $index = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        $index->create();
        $this->built($index);

        foreach ($this->cluster->_masters() as $master) {
            self::assertTrue(\is_array($master) || \is_string($master));
            $reply = $this->cluster->rawCommand($master, 'FT.SEARCH', $index->name(), '*', 'LIMIT', '0', '0', 'DIALECT', '2');
            self::assertSame([12], $reply, 'the count from '.json_encode($master));
        }
    }

    /**
     * A write, an id change and an end on any master are found at once.
     */
    public function testWritesIdChangesAndEndsAreFoundAtOnce(): void
    {
        $store = $this->store();
        $index = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        $index->create();
        $this->built($index);
        $id = bin2hex(random_bytes(16));
        $store->set($id, ['_sf2_attributes', 'user_id'], 'alice');

        self::assertSame([$id], $index->ids('*'));

        $newId = bin2hex(random_bytes(16));
        self::assertTrue($store->rename($id, $newId));

        self::assertSame([$newId], $index->ids('*'));
        self::assertSame(1, $index->count('*'));

        $store->end($newId);

        self::assertSame(0, $index->count('*'));
    }

    /**
     * A search of a missing index makes it through the node its name routes
     * to, waits until every master has read its sessions, and answers for
     * all of them.
     */
    public function testASearchOfAMissingIndexMakesItOverEveryMaster(): void
    {
        $store = $this->store();
        $ids = [];
        $masters = [];

        for ($i = 0; $i < self::SESSIONS; ++$i) {
            $ids[] = $id = bin2hex(random_bytes(16));
            $store->set($id, ['_sf2_attributes', 'visits'], $i);

            // a sample is enough to see them spread
            if ($i < 30) {
                $masters[$this->masterOf($id)] = true;
            }
        }

        self::assertGreaterThan(1, \count($masters), 'the sessions are on more than one master');
        $index = new SessionIndex($store, ['visits' => IndexField::numeric('visits', true)]);

        self::assertSame([$ids[self::SESSIONS - 1]], $index->ids('*', 1, self::SESSIONS - 1, 'visits'));

        self::assertSame(self::SESSIONS, $index->count('*'));
        self::assertTrue($index->status()->isReady());
        self::assertSame([$index->name()], IndexTestCase::indexesOf($this->cluster, $this->prefix));
    }

    /**
     * An index another request makes between the search and its making
     * counts as made on a cluster too, whose client answers the server's
     * error without throwing it.
     */
    public function testAnIndexMadeMeanwhileCountsAsMade(): void
    {
        $store = $this->store();
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $fields = ['user_id' => IndexField::tag('user_id')];
        $cluster = new SpyCluster(null, Connection::clusterSeeds(), 2.0, 2.0);
        $index = new SessionIndex(new RedisJsonSessionStore($cluster, $this->prefix, 60), $fields);
        $elsewhere = new SessionIndex($store, $fields);
        $cluster->before = static function (string $command) use ($cluster, $elsewhere): void {
            if ('FT.CREATE' === $command) {
                $cluster->before = null;
                self::assertTrue($elsewhere->create());
            }
        };

        self::assertSame(1, $index->count('*'));

        self::assertNull($cluster->before, 'the index was made meanwhile');
        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], IndexTestCase::searchCommands($cluster->commands));
        $cluster->close();
    }

    /**
     * The search that made the index throws while every master still reads,
     * as faked here, past the time it waits.
     */
    public function testABuildNotDoneInTimeThrowsThatTheIndexIsBeingBuilt(): void
    {
        $store = $this->store();
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $cluster = new SpyCluster(null, Connection::clusterSeeds(), 2.0, 2.0);
        $index = new SessionIndex(new RedisJsonSessionStore($cluster, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        // the masters still reading
        $cluster->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
            ? IndexTestCase::fakeInfo($reply, ['indexing' => 3, 'percent_indexed' => '0.5'])
            : $reply;

        $e = IndexTestCase::notReady(static fn (): int => $index->count('*'));

        self::assertSame(\sprintf('The session index "%s" is still being built: the server reports 50%%, the sessions read so far over all keys of database 0. A search waits for it five seconds at most, then throws; try again later.', $index->name()), $e->getMessage());
        $cluster->answer = null;
        self::assertSame(1, $index->count('*'), 'the next search reads it');
        $cluster->close();
    }

    /**
     * A search while the build another request started runs on the masters
     * waits until every one of them has read its keys, and counts every
     * session.
     */
    public function testASearchDuringABuildWaitsForEveryMaster(): void
    {
        $this->plant(self::BUILD_SESSIONS);
        $fields = ['user_id' => IndexField::tag('user_id')];
        $cluster = new SpyCluster(null, Connection::clusterSeeds(), 2.0, 2.0);
        $index = new SessionIndex(new RedisJsonSessionStore($cluster, $this->prefix, 60), $fields);
        self::assertTrue((new SessionIndex($this->store(), $fields))->create(), 'another request made it');

        self::assertSame(self::BUILD_SESSIONS, $index->count('*'));

        self::assertSame(['FT.INFO', 'FT.SEARCH'], IndexTestCase::searchCommands($cluster->commands));
        $cluster->close();
    }

    /**
     * One master still reading, as faked here, keeps a search of the index
     * there is waiting, and it throws past the wait: FT.INFO through any node
     * counts the masters still reading.
     */
    public function testOneMasterStillReadingKeepsTheSearchWaiting(): void
    {
        $store = $this->store();
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $fields = ['user_id' => IndexField::tag('user_id')];
        $this->built(new SessionIndex($store, $fields), true);
        $cluster = new SpyCluster(null, Connection::clusterSeeds(), 2.0, 2.0);
        $index = new SessionIndex(new RedisJsonSessionStore($cluster, $this->prefix, 60), $fields);
        $missing = false;
        $cluster->answer = static function (string $command, mixed $reply) use ($cluster, &$missing): mixed {
            if (false === $reply && str_starts_with((string) $cluster->getLastError(), 'SEARCH_INDEX_NOT_FOUND ')) {
                $missing = true;
            }

            return 'FT.INFO' === $command && \is_array($reply)
                ? IndexTestCase::fakeInfo($reply, ['indexing' => 1, 'percent_indexed' => '0.9'])
                : $reply;
        };
        $started = hrtime(true);

        $e = IndexTestCase::notReady(static fn (): int => $index->count('*'));

        self::assertTrue($e->building);
        self::assertGreaterThanOrEqual(IndexTestCase::buildWaitMs(), (hrtime(true) - $started) / 1_000_000);
        // FT.INFO answers for the index there is however slow a master is;
        // only a server that reports it missing meanwhile, taken away from
        // outside, has the search make it again, and the wait goes on
        $expected = $missing ? ['FT.INFO', 'FT.CREATE', 'FT.INFO'] : ['FT.INFO'];
        self::assertSame($expected, IndexTestCase::searchCommands($cluster->commands), 'nothing searched');
        $cluster->close();
    }

    /**
     * An index taken away while a search waits for its build, as faked here,
     * is made again through the node its name routes to and waited for: the
     * search counts every session.
     */
    public function testAnIndexTakenAwayDuringTheWaitIsMadeAgain(): void
    {
        $this->plant(30);
        $fields = ['user_id' => IndexField::tag('user_id')];
        $this->built(new SessionIndex($this->store(), $fields), true);
        $cluster = new SpyCluster(null, Connection::clusterSeeds(), 2.0, 2.0);
        $index = new SessionIndex(new RedisJsonSessionStore($cluster, $this->prefix, 60), $fields);
        $reads = 0;
        $owner = $this->cluster;
        // two reads of a build that goes on, then the index is gone
        $cluster->before = static function (string $command) use (&$reads, $owner, $index): void {
            if ('FT.INFO' === $command && 3 === ++$reads) {
                self::assertTrue($owner->rawCommand($index->name(), 'FT.DROPINDEX', $index->name()));
            }
        };
        $cluster->answer = static function (string $command, mixed $reply) use (&$reads): mixed {
            return 'FT.INFO' === $command && \is_array($reply) && $reads < 3
                ? IndexTestCase::fakeInfo($reply, ['indexing' => 2, 'percent_indexed' => '0.5'])
                : $reply;
        };

        self::assertSame(30, $index->count('*'));

        self::assertSame(['FT.INFO', 'FT.CREATE', 'FT.INFO', 'FT.SEARCH'], IndexTestCase::searchCommands($cluster->commands));
        $cluster->close();
    }

    /**
     * An index of the name made otherwise, by hand over other keys here, is
     * read by no search: each throws, naming the command that makes it anew,
     * and sends no search.
     */
    public function testAnIndexOfTheNameMadeOtherwiseFailsEverySearch(): void
    {
        $store = $this->store();
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $cluster = new SpyCluster(null, Connection::clusterSeeds(), 2.0, 2.0);
        $index = new SessionIndex(new RedisJsonSessionStore($cluster, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        self::assertTrue($this->cluster->rawCommand($index->name(), 'FT.CREATE', $index->name(), 'ON', 'HASH', 'PREFIX', '1', $this->prefix.':hand:', 'SCHEMA', 'user_id', 'TAG'));

        for ($i = 0; $i < 2; ++$i) {
            try {
                $index->count('*');
                self::fail('the search answered');
            } catch (StoreException $e) {
                self::assertNotInstanceOf(IndexNotReadyException::class, $e);
                self::assertStringStartsWith(\sprintf('The session index "%s" was made otherwise: it indexes other keys than JSON documents; ', $index->name()), $e->getMessage());
                self::assertStringContainsString(SessionIndex::CREATE_COMMAND, $e->getMessage());
            }
        }

        self::assertSame(['FT.INFO'], IndexTestCase::searchCommands($cluster->commands), 'nothing searched or made');
        self::assertTrue($index->create());
        $this->built($index);
        self::assertSame(1, $index->count('*'));
        $cluster->close();
    }

    /**
     * Other fields make another index, which their first search makes beside
     * the one there is; it stays until dropOthers() drops it.
     */
    public function testOtherFieldsMakeAnotherIndexBesideTheOneThere(): void
    {
        $store = $this->store();
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $old = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        $old->create();
        $this->built($old);
        $new = new SessionIndex($store, ['user_id' => IndexField::tag('user_id', true)]);

        self::assertSame([$old->name()], $new->status()->others);

        self::assertSame(1, $new->count('*'), 'the search made the index of its fields');

        self::assertSame([$old->name()], $new->status()->others, 'the old index stays');
        self::assertSame(1, $old->count('*'), 'and serves on');
        self::assertFalse($new->create());
        self::assertSame([$old->name()], $new->dropOthers());
        self::assertSame(1, $new->count('*'));
        self::assertSame([$new->name()], $new->drop());
        self::assertSame([], IndexTestCase::indexesOf($this->cluster, $this->prefix));
    }

    private function store(): RedisJsonSessionStore
    {
        return new RedisJsonSessionStore($this->cluster, $this->prefix, 60);
    }

    /**
     * Sessions written past the store, one by one, in the layout it
     * documents.
     */
    private function plant(int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $key = $this->prefix.':{'.bin2hex(random_bytes(16)).'}';
            $document = json_encode(['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => ['user_id' => 'user'.$i]], \JSON_THROW_ON_ERROR);
            self::assertTrue($this->cluster->rawCommand($key, 'JSON.SET', $key, '$', $document));
            self::assertSame(1, $this->cluster->rawCommand($key, 'PEXPIRE', $key, '60000'));
        }
    }

    /**
     * Waits until the index has read the sessions there are; makes it first
     * when asked to.
     */
    private function built(SessionIndex $index, bool $create = false): IndexStatus
    {
        if ($create) {
            $index->create();
        }

        $deadline = hrtime(true) + 20_000_000_000;

        while (($status = $index->status())->building) {
            self::assertLessThan($deadline, hrtime(true), 'the index is built in time');
            usleep(5_000);
        }

        self::assertTrue($status->exists);

        return $status;
    }

    private function masterOf(string $id): string
    {
        $slot = $this->cluster->rawCommand('{'.$id.'}', 'CLUSTER', 'KEYSLOT', '{'.$id.'}');
        self::assertIsInt($slot);
        $slots = $this->cluster->rawCommand('{'.$id.'}', 'CLUSTER', 'SLOTS');
        self::assertIsArray($slots);

        foreach ($slots as $range) {
            self::assertIsArray($range);

            if ($range[0] <= $slot && $slot <= $range[1]) {
                return json_encode($range[2], \JSON_THROW_ON_ERROR);
            }
        }

        self::fail('no master serves the slot');
    }
}
