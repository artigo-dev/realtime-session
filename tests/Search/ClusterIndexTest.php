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
use Artigo\Session\Search\IndexStatus;
use Artigo\Session\Search\SessionHit;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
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

    public function testOtherFieldsMakeAnotherIndexThatCreateMakes(): void
    {
        $store = $this->store();
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        $old = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        $old->create();
        $this->built($old);
        $new = new SessionIndex($store, ['user_id' => IndexField::tag('user_id', true)]);

        self::assertSame([$old->name()], $new->status()->others);

        try {
            $new->count('*');
            self::fail('the search of other fields went through');
        } catch (StoreException $e) {
            self::assertStringContainsString(SessionIndex::CREATE_COMMAND, $e->getMessage());
        }

        self::assertTrue($new->create());
        $this->built($new);
        self::assertSame([$old->name()], $new->dropOthers());
        self::assertSame(1, $new->count('*'));
        self::assertSame([$new->name()], $new->drop());
        self::assertSame([], IndexTestCase::indexesOf($this->cluster, $this->prefix));
    }

    private function store(): RedisJsonSessionStore
    {
        return new RedisJsonSessionStore($this->cluster, $this->prefix, 60);
    }

    private function built(SessionIndex $index): IndexStatus
    {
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
