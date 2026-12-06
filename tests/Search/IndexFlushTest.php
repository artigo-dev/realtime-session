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
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Store\Process;
use PHPUnit\Framework\TestCase;

/**
 * The index after the server lost it with the sessions, as a flush or a
 * restart without persistence loses it. On the server of REDIS_ADMIN_DSN,
 * whose database 0 the tests flush, and only while it holds no key and no
 * search index but this suite's: a flush of any database drops every index
 * of the server.
 */
final class IndexFlushTest extends TestCase
{
    /**
     * Sessions enough that the server takes a second or so to build the index.
     */
    private const SESSIONS = 20_000;

    /**
     * The requests that search at once, each a process of its own, and the
     * searches of each.
     */
    private const PROCESSES = 8;

    private const SEARCHES = 5;

    private \Redis $admin;

    private string $prefix;

    protected function setUp(): void
    {
        $this->admin = Connection::openAdmin();
        IndexTestCase::requireSearch($this->admin);
        $this->prefix = 'rs-test:'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!isset($this->admin)) {
            return;
        }

        IndexTestCase::dropIndexesOf($this->admin, $this->prefix);
        Connection::sweep($this->admin, $this->prefix.':*');
        $this->admin->close();
    }

    /**
     * The first search after the flush makes the index again, and finds the
     * sessions written since.
     */
    public function testTheFirstSearchAfterAFlushMakesTheIndexAgain(): void
    {
        $this->requireAServerOfThisSuite();
        $store = new RedisJsonSessionStore($this->admin, $this->prefix, 60);
        $index = new SessionIndex($store, ['user_id' => IndexField::tag('user_id')]);
        $query = '@user_id:'.SessionIndex::tag('alice');
        $store->set(bin2hex(random_bytes(16)), ['_sf2_attributes', 'user_id'], 'alice');
        self::assertTrue($index->create());

        while ($index->status()->building) {
            usleep(5_000);
        }

        self::assertSame(1, $index->count($query));

        self::assertTrue($this->admin->flushDB());

        self::assertSame([], IndexTestCase::indexesOf($this->admin, $this->prefix), 'the flush took the index away');
        $ids = [];

        for ($i = 0; $i < 3; ++$i) {
            $ids[] = $id = bin2hex(random_bytes(16));
            $store->set($id, ['_sf2_attributes', 'user_id'], 'alice');
        }

        $found = $index->ids($query);

        sort($ids);
        sort($found);
        self::assertSame($ids, $found);
        self::assertSame(3, $index->count($query));
        self::assertTrue($index->status()->isReady());
    }

    /**
     * Requests that search at once after a flush, each a process of its own,
     * count every session written since, or throw that the index is being
     * built: none counts part of them, whichever of them made the index.
     */
    public function testRequestsSearchingAtOnceAfterAFlushCountEverySession(): void
    {
        $this->requireAServerOfThisSuite();
        $index = new SessionIndex(new RedisJsonSessionStore($this->admin, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        self::assertTrue($index->create());
        self::assertTrue($this->admin->flushDB());
        IndexTestCase::plantSessions($this->admin, $this->prefix, self::SESSIONS);
        // the processes start one after another; they search from one moment
        $startAt = (int) floor(microtime(true) * 1000) + 2_000;
        $processes = [];

        for ($i = 0; $i < self::PROCESSES; ++$i) {
            $processes[] = Process::adminClient('count', $this->prefix, 'none', '3000', 'user_id', (string) $startAt, (string) self::SEARCHES, '100');
        }

        $answers = [];

        foreach ($processes as $process) {
            $result = $process->result(60.0);
            self::assertIsArray($result['answers'] ?? null, (string) json_encode($result));
            array_push($answers, ...$result['answers']);
        }

        self::assertCount(self::PROCESSES * self::SEARCHES, $answers);
        $wrong = array_filter($answers, static fn (mixed $answer): bool => self::SESSIONS !== $answer && 'building' !== $answer);
        self::assertSame([], array_values($wrong), 'every answer counts every session, or throws');
        self::assertContains(self::SESSIONS, $answers, 'the index was built');
        self::assertSame([$index->name()], IndexTestCase::indexesOf($this->admin, $this->prefix), 'made once');
    }

    /**
     * A server that holds a key of database 0 that is not this suite's, or a
     * search index that is not, is not flushed: the tests that would flush
     * it are skipped.
     */
    public function testAServerHoldingKeysOrIndexesOfOthersIsNotFlushed(): void
    {
        $before = self::holdsOthers($this->admin);
        $foreign = 'rs-foreign:'.bin2hex(random_bytes(6));

        try {
            self::assertTrue($this->admin->set($foreign, '1', ['EX' => 60]));
            self::assertTrue(self::holdsOthers($this->admin), 'a key');
        } finally {
            $this->admin->del($foreign);
        }

        self::assertSame($before, self::holdsOthers($this->admin));

        try {
            self::assertTrue($this->admin->rawCommand('FT.CREATE', $foreign, 'ON', 'HASH', 'PREFIX', '1', $foreign.':', 'SCHEMA', 'a', 'TAG'));
            self::assertTrue(self::holdsOthers($this->admin), 'a search index');
        } finally {
            $this->admin->rawCommand('FT.DROPINDEX', $foreign);
        }

        self::assertSame($before, self::holdsOthers($this->admin));
    }

    private function requireAServerOfThisSuite(): void
    {
        if (self::holdsOthers($this->admin)) {
            self::markTestSkipped('The server of REDIS_ADMIN_DSN holds keys or search indexes that are not this suite\'s, which the flush would delete: give the tests a server of their own.');
        }
    }

    /**
     * Whether the server holds a key of database 0 or a search index whose
     * name does not begin as this suite's do.
     */
    private static function holdsOthers(\Redis $redis): bool
    {
        $literal = $redis->getOption(\Redis::OPT_REPLY_LITERAL);
        $redis->setOption(\Redis::OPT_REPLY_LITERAL, true);

        try {
            $indexes = $redis->rawCommand('FT._LIST');
        } finally {
            $redis->setOption(\Redis::OPT_REPLY_LITERAL, $literal);
        }

        self::assertIsArray($indexes);

        foreach ($indexes as $name) {
            if (!\is_string($name) || !str_starts_with($name, 'rs-test')) {
                return true;
            }
        }

        $cursor = '0';

        do {
            $reply = $redis->rawCommand('SCAN', $cursor, 'COUNT', '1000');
            self::assertIsArray($reply);
            self::assertIsString($reply[0] ?? null);
            self::assertIsArray($reply[1] ?? null);
            $cursor = $reply[0];

            foreach ($reply[1] as $key) {
                if (!\is_string($key) || !str_starts_with($key, 'rs-test')) {
                    return true;
                }
            }
        } while ('0' !== $cursor);

        return false;
    }
}
