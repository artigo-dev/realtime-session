<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Flash\RealtimeFlashBag;
use Artigo\Session\Search\IndexField;
use Artigo\Session\Search\SessionIndex;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Search\IndexTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * With zend.exception_ignore_args off, a trace keeps the arguments of each
 * call. No exception the store throws, nor one chained to it, holds a
 * session id in its message or in the arguments of a frame of the package
 * or of the Redis client.
 */
final class TraceArgumentsTest extends StoreTestCase
{
    private string|false $ignoreArgs = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', false === $this->ignoreArgs ? '1' : $this->ignoreArgs);

        parent::tearDown();
    }

    public function testALockThatIsNotFreeThrowsWithoutTheId(): void
    {
        $id = self::id();
        $this->plantLock($id, ['v'], 5_000);
        $store = $this->store(lockTtlMs: 100, lockWaitMs: 200);

        try {
            $store->lock($id, ['v']);
            self::fail('the lock was taken');
        } catch (LockException $e) {
            self::assertCarriesNone([$id], $e);
        }
    }

    /**
     * The client's exception for a call that went unanswered names the keys
     * in its own frame; what the store throws chains a copy without them.
     */
    public function testAnUnansweredCallThrowsWithoutTheId(): void
    {
        $id = self::id();
        $redis = Connection::connect();
        $redis->setOption(\Redis::OPT_READ_TIMEOUT, 0.25);
        $store = $this->store(redis: $redis);
        // the library is loaded before the server holds the write
        $store->touch(self::id());
        $this->pauseWrites(600);

        try {
            $store->set($id, ['a'], 1);
            self::fail('the write was answered');
        } catch (StoreException $e) {
            self::assertInstanceOf(\RedisException::class, $e->getPrevious());
            self::assertCarriesNone([$id], $e);
        }
    }

    public function testAFailedIdChangeThrowsWithoutEitherId(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && 1 === preg_match('/_(arrive|shut|restore)$/', $function)) {
                throw new \RedisException('read error on connection');
            }
        };

        try {
            $this->store(redis: $spy)->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertCarriesNone([$id, $newId], $e);
        }
    }

    public function testARefusalOfAFullServerThrowsWithoutTheId(): void
    {
        $admin = Connection::openAdmin();
        $id = self::id();
        $store = new RedisJsonSessionStore($admin, $this->prefix, 60);
        $store->set($id, ['a'], 1);
        $settings = $admin->config('GET', 'maxmemory*');
        self::assertIsArray($settings);

        try {
            $admin->config('SET', 'maxmemory-policy', 'noeviction');
            $admin->config('SET', 'maxmemory', '1');

            try {
                $store->set($id, ['b'], str_repeat('x', 1_000));
                self::fail('the write was taken');
            } catch (StoreException $e) {
                self::assertStringContainsString('OOM', $e->getMessage());
                self::assertCarriesNone([$id], $e);
            }
        } finally {
            foreach (['maxmemory', 'maxmemory-policy'] as $name) {
                $value = $settings[$name] ?? null;
                self::assertIsString($value);
                $admin->config('SET', $name, $value);
            }

            Connection::sweep($admin, $this->prefix.':*');
        }
    }

    /**
     * Each flash write and the step of the store it fails at.
     *
     * @return iterable<string, array{string, \Closure(RealtimeFlashBag): void}>
     */
    public static function failingFlashWrites(): iterable
    {
        yield 'add' => ['append', static function (RealtimeFlashBag $bag): void {
            $bag->add('notice', 'Saved.');
        }];
        yield 'set' => ['set', static function (RealtimeFlashBag $bag): void {
            $bag->set('notice', ['Saved.']);
        }];
        yield 'setAll' => ['remove', static function (RealtimeFlashBag $bag): void {
            $bag->setAll(['notice' => ['Saved.']]);
        }];
    }

    /**
     * A flash write the store fails at, in a request that is not read-only,
     * throws the store's failure: no frame of the flash bag holds the id
     * either.
     *
     * @param \Closure(RealtimeFlashBag): void $write
     */
    #[DataProvider('failingFlashWrites')]
    public function testAFlashWriteTheStoreFailsAtThrowsWithoutTheId(string $step, \Closure $write): void
    {
        $id = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $storage = new RealtimeSessionStorage($this->store(redis: $spy));
        $storage->setId($id);
        $bag = new RealtimeFlashBag($storage);
        $storage->start();
        $spy->before = static function (string $command, mixed ...$arguments) use ($step): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_'.$step)) {
                throw new \RedisException('read error on connection');
            }
        };

        try {
            $write($bag);
            self::fail('the write went through');
        } catch (StoreException $e) {
            self::assertCarriesNone([$id], $e);
        } finally {
            $spy->before = null;
        }
    }

    /**
     * A search hit whose values cannot be read throws without the id the
     * hit carries, and without its values.
     */
    public function testASearchHitThatCannotBeReadThrowsWithoutTheId(): void
    {
        IndexTestCase::requireSearch($this->redis);
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['_sf2_attributes', 'user_id'], 'alice');
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex($this->store(redis: $spy), ['user_id' => IndexField::tag('user_id')]);

        try {
            $index->create();

            while ($index->status()->building) {
                usleep(5_000);
            }

            self::assertSame([$id], $index->ids('*'));
            // the attributes' value cut short, its value kept
            $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.SEARCH' === $command && \is_array($reply)
                ? json_decode(str_replace('{\"user_id\":\"alice\"}', '{\"user_id\":\"alice\"', (string) json_encode($reply)), true)
                : $reply;

            try {
                $index->search('*');
                self::fail('the hit was read');
            } catch (StoreException $e) {
                self::assertStringContainsString('cannot be read', $e->getMessage());
                self::assertContains('hit', array_column($e->getTrace(), 'function'), 'thrown while the hit is read');
                self::assertCarriesNone([$id, 'alice'], $e);
            }
        } finally {
            $spy->answer = null;
            IndexTestCase::dropIndexesOf($this->redis, $this->prefix);
        }
    }

    /**
     * Each way to search, with the query it is given.
     *
     * @return iterable<string, array{\Closure(SessionIndex, string): mixed}>
     */
    public static function searches(): iterable
    {
        yield 'count' => [static fn (SessionIndex $index, string $query): int => $index->count($query)];
        yield 'search' => [static fn (SessionIndex $index, string $query): mixed => $index->search($query)];
        yield 'ids' => [static fn (SessionIndex $index, string $query): array => $index->ids($query)];
    }

    /**
     * A search the server refuses throws without the query, which may hold
     * a value of a session.
     *
     * @param \Closure(SessionIndex, string): mixed $search
     */
    #[DataProvider('searches')]
    public function testARefusedSearchThrowsWithoutTheQuery(\Closure $search): void
    {
        IndexTestCase::requireSearch($this->redis);
        $value = self::id();
        // no index was made: the server refuses the search
        $index = new SessionIndex($this->store(), ['user_id' => IndexField::tag('user_id')]);

        try {
            $search($index, '@user_id:'.SessionIndex::tag($value));
            self::fail('the search went through');
        } catch (StoreException $e) {
            self::assertStringContainsString(SessionIndex::CREATE_COMMAND, $e->getMessage());
            self::assertInstanceOf(\RedisException::class, $e->getPrevious(), 'the client threw');
            self::assertCarriesNone([$value], $e);
        }
    }

    /**
     * Each helper given a value it refuses beside one of a session.
     *
     * @return iterable<string, array{\Closure(string): string}>
     */
    public static function refusedValues(): iterable
    {
        yield 'a tag with a control character' => [static fn (string $value): string => SessionIndex::tag($value, "x\x01")];
        yield 'an empty tag' => [static fn (string $value): string => SessionIndex::tag($value, '')];
        yield 'a tag that is not UTF-8' => [static fn (string $value): string => SessionIndex::tag($value."\xff")];
        yield 'a text that is not UTF-8' => [static fn (string $value): string => SessionIndex::text($value."\xff")];
    }

    /**
     * A value a helper refuses throws without the values it was given, which
     * may be a session's.
     *
     * @param \Closure(string): string $build
     */
    #[DataProvider('refusedValues')]
    public function testARefusedValueThrowsWithoutTheValues(\Closure $build): void
    {
        $value = self::id();

        try {
            $build($value);
            self::fail('the value was taken');
        } catch (\InvalidArgumentException $e) {
            self::assertCarriesNone([$value], $e);
        }
    }

    /**
     * The server's words for the last session the index left out are shown
     * without a session's key, should they name one.
     */
    public function testTheIndexsLastFailureNamesNoSession(): void
    {
        IndexTestCase::requireSearch($this->redis);
        $id = self::id();
        $key = $this->prefix.':{'.$id.'}';
        $this->store()->set($id, ['_sf2_attributes', 'user_id'], 42);
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex($this->store(redis: $spy), ['user_id' => IndexField::tag('user_id')]);
        // the words of the last failure, as if they named the session's key
        $name = static function (array $flat) use (&$name, $key): array {
            foreach ($flat as $i => $value) {
                if (\is_array($value)) {
                    $flat[$i] = $name($value);
                } elseif ('last indexing error' === $value) {
                    $flat[$i + 1] = 'Invalid JSON type at '.$key;
                }
            }

            return $flat;
        };

        try {
            $index->create();

            while ($index->status()->building) {
                usleep(5_000);
            }

            $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply) ? $name($reply) : $reply;
            $status = $index->status();

            self::assertSame(1, $status->failures);
            self::assertSame('Invalid JSON type at '.$this->prefix.':{…}', $status->lastFailure);
        } finally {
            $spy->answer = null;
            IndexTestCase::dropIndexesOf($this->redis, $this->prefix);
        }
    }

    /**
     * @param list<string> $ids
     */
    private static function assertCarriesNone(array $ids, \Throwable $thrown): void
    {
        $hidden = 0;

        for ($failure = $thrown; null !== $failure; $failure = $failure->getPrevious()) {
            foreach ($ids as $id) {
                self::assertStringNotContainsString($id, $failure->getMessage());
            }

            foreach ($failure->getTrace() as $frame) {
                $class = $frame['class'] ?? '';

                if (!str_starts_with($class, 'Artigo\\Session\\') || str_starts_with($class, 'Artigo\\Session\\Tests\\')) {
                    if (!\in_array($class, [\Redis::class, \RedisCluster::class], true)) {
                        continue;
                    }
                }

                $arguments = $frame['args'] ?? null;
                self::assertIsArray($arguments, 'the trace keeps the arguments');

                foreach ($arguments as $argument) {
                    $hidden += $argument instanceof \SensitiveParameterValue ? 1 : 0;
                }

                $printed = print_r($arguments, true);

                foreach ($ids as $id) {
                    self::assertStringNotContainsString($id, $printed, $class.'::'.$frame['function']);
                }
            }
        }

        self::assertGreaterThan(0, $hidden, 'arguments were hidden');
    }
}
