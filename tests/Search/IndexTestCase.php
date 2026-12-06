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
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\SessionTestCase;
use PHPUnit\Framework\Assert;

/**
 * Every index a test makes is named after its prefix, as the default name
 * is, and is dropped after the test with the keys; no other index is ever
 * dropped.
 */
abstract class IndexTestCase extends SessionTestCase
{
    /**
     * How long an index may take to read the sessions there are.
     */
    private const BUILD_SECONDS = 20;

    protected function setUp(): void
    {
        parent::setUp();

        self::requireSearch($this->redis);
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            self::dropIndexesOf($this->redis, $this->prefix);
        }

        parent::tearDown();
    }

    /**
     * Skips the calling test where the server has no search module, or the
     * connection is on a database other than 0, which no index reads.
     */
    public static function requireSearch(\Redis|\RedisCluster $redis): void
    {
        if ($redis instanceof \RedisCluster) {
            $master = $redis->_masters()[0] ?? null;
            $modules = \is_array($master) || \is_string($master) ? $redis->rawCommand($master, 'MODULE', 'LIST') : null;
        } else {
            $modules = $redis->rawCommand('MODULE', 'LIST');
        }

        if (!str_contains(strtolower((string) json_encode($modules)), 'search')) {
            Assert::markTestSkipped('The server has no search module.');
        }

        if ($redis instanceof \Redis && 0 !== $redis->getDbNum()) {
            Assert::markTestSkipped('REDIS_DSN names a database other than 0, which RediSearch does not index.');
        }
    }

    /**
     * Drops the indexes whose names begin with the prefix and a colon: the
     * test's own. The keys stay.
     */
    public static function dropIndexesOf(\Redis|\RedisCluster $redis, string $prefix): void
    {
        foreach (self::indexesOf($redis, $prefix) as $name) {
            $redis instanceof \RedisCluster
                ? $redis->rawCommand($name, 'FT.DROPINDEX', $name)
                : $redis->rawCommand('FT.DROPINDEX', $name);
        }
    }

    /**
     * The names of the indexes that begin with the prefix and a colon.
     *
     * @return list<string>
     */
    public static function indexesOf(\Redis|\RedisCluster $redis, string $prefix): array
    {
        $literal = $redis->getOption(\Redis::OPT_REPLY_LITERAL);
        $redis->setOption(\Redis::OPT_REPLY_LITERAL, true);

        try {
            $names = $redis instanceof \RedisCluster
                ? $redis->rawCommand($prefix, 'FT._LIST')
                : $redis->rawCommand('FT._LIST');
        } finally {
            $redis->setOption(\Redis::OPT_REPLY_LITERAL, $literal);
        }

        Assert::assertIsArray($names);

        return array_values(array_filter($names, static fn (mixed $name): bool => \is_string($name) && str_starts_with($name, $prefix.':')));
    }

    /**
     * How long a search that made the index waits for its build, in
     * milliseconds, as SessionIndex keeps it.
     */
    public static function buildWaitMs(): int
    {
        $wait = (new \ReflectionClassConstant(SessionIndex::class, 'BUILD_WAIT_MS'))->getValue();
        Assert::assertIsInt($wait);

        return $wait;
    }

    /**
     * FT.INFO's reply with the values of these names, wherever it holds them,
     * in place of the server's.
     *
     * @param array<mixed>         $reply
     * @param array<string, mixed> $values
     *
     * @return array<mixed>
     */
    public static function fakeInfo(array $reply, array $values): array
    {
        $found = [];
        $set = static function (array $flat) use (&$set, &$found, $values): array {
            foreach ($flat as $i => $value) {
                if (\is_array($value)) {
                    $flat[$i] = $set($value);
                } elseif (\is_string($value) && \is_int($i) && \array_key_exists($value, $values)) {
                    $flat[$i + 1] = $values[$value];
                    $found[$value] = true;
                }
            }

            return $flat;
        };
        $reply = $set($reply);
        Assert::assertEqualsCanonicalizing(array_keys($values), array_keys($found), 'the reply holds every value');

        return $reply;
    }

    /**
     * Sessions written past the store in one go, in the layout it documents,
     * each with its number from 0 as the attribute "visits". Answers their
     * ids in that order.
     *
     * @return list<string>
     */
    public static function plantSessions(\Redis $redis, string $prefix, int $count): array
    {
        $ids = [];
        $pipeline = $redis->pipeline();

        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $id = bin2hex(random_bytes(16));
            $key = $prefix.':{'.$id.'}';
            $pipeline->rawCommand('JSON.SET', $key, '$', json_encode(['_meta' => ['c' => 1, 'u' => 2], '_sf2_attributes' => ['user_id' => 'user'.$i, 'visits' => $i]], \JSON_THROW_ON_ERROR));
            $pipeline->expire($key, 60);
        }

        $replies = $pipeline->exec();
        Assert::assertIsArray($replies);
        Assert::assertNotContains(false, $replies, 'every session is written');

        return $ids;
    }

    /**
     * The IndexNotReadyException the call throws.
     *
     * @param \Closure(): mixed $call
     */
    public static function notReady(\Closure $call): IndexNotReadyException
    {
        try {
            $call();
        } catch (IndexNotReadyException $e) {
            return $e;
        }

        Assert::fail('the search answered');
    }

    /**
     * The search module's commands a spy saw, each run of the same one once.
     *
     * @param list<list<mixed>> $commands
     *
     * @return list<string>
     */
    public static function searchCommands(array $commands): array
    {
        $names = [];

        foreach ($commands as $command) {
            $name = $command[0] ?? null;

            if (\is_string($name) && str_starts_with($name, 'FT.') && end($names) !== $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Makes the index and waits until it has read the sessions there are.
     */
    protected static function ready(SessionIndex $index): IndexStatus
    {
        $index->create();

        return self::built($index);
    }

    /**
     * Waits, on the server's word, until the index has read the sessions
     * there were when it was made.
     */
    protected static function built(SessionIndex $index): IndexStatus
    {
        $deadline = hrtime(true) + self::BUILD_SECONDS * 1_000_000_000;

        while (($status = $index->status())->building) {
            if (hrtime(true) > $deadline) {
                self::fail(\sprintf('The index read %d%% of the sessions in %d seconds.', (int) ($status->indexed * 100), self::BUILD_SECONDS));
            }

            usleep(5_000);
        }

        self::assertTrue($status->exists, 'the index is there');

        return $status;
    }

    /**
     * An index of the fields on a store of the test's prefix.
     *
     * @param array<string, IndexField> $fields
     */
    protected function index(array $fields, ?string $name = null, ?RedisJsonSessionStore $store = null): SessionIndex
    {
        return new SessionIndex($store ?? $this->store(), $fields, $name);
    }
}
