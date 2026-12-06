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
use Artigo\Session\Search\IndexNotReadyException;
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
     * a value of a session: here an index that is missing however often the
     * search made it.
     *
     * @param \Closure(SessionIndex, string): mixed $search
     */
    #[DataProvider('searches')]
    public function testARefusedSearchThrowsWithoutTheQuery(\Closure $search): void
    {
        IndexTestCase::requireSearch($this->redis);
        $value = self::id();
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex($this->store(redis: $spy), ['user_id' => IndexField::tag('user_id')]);
        // every search reads an index that is never there
        $spy->rewrite = static fn (string $command, array $arguments): array => 'FT.SEARCH' === $command ? [$index->name().':never', ...\array_slice(array_values($arguments), 1)] : array_values($arguments);

        try {
            $search($index, '@user_id:'.SessionIndex::tag($value));
            self::fail('the search went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('went missing again', $e->getMessage());
            self::assertInstanceOf(StoreException::class, $e->getPrevious(), 'the search\'s failure');
            self::assertInstanceOf(\RedisException::class, $e->getPrevious()->getPrevious(), 'the client threw');
            self::assertCarriesNone([$value], $e);
        } finally {
            $spy->close();
            IndexTestCase::dropIndexesOf($this->redis, $this->prefix);
        }
    }

    /**
     * Each way a search fails to make the missing index, or to find it
     * built, made by itself or there before: what it does to the spy and
     * the index, given the key of the session the faked replies name, the
     * words it throws, and whether it is an IndexNotReadyException.
     *
     * @return iterable<string, array{\Closure(SpyRedis, SessionIndex, string): void, string, bool}>
     */
    public static function failedMakings(): iterable
    {
        // FT.INFO's reply with this value, naming the session the server last
        // failed to read, as it does
        $faked = static fn (string $key, string $name, mixed $value): \Closure => static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
            ? IndexTestCase::fakeInfo($reply, ['last indexing error key' => $key, $name => $value])
            : $reply;

        yield 'a user that may not make it' => [static function (SpyRedis $spy): void {
            $spy->before = static function (string $command): void {
                if ('FT.CREATE' === $command) {
                    throw new \RedisException("NOPERM User default has no permissions to run the 'FT.CREATE' command");
                }
            };
        }, 'this Redis user may not make it', false];
        yield 'a making the server refuses' => [static function (SpyRedis $spy): void {
            $spy->rewrite = static fn (string $command, array $arguments): array => 'FT.CREATE' === $command ? [] : array_values($arguments);
        }, 'Redis did not make it', false];
        yield 'a build not done in time' => [static function (SpyRedis $spy, SessionIndex $index, string $key) use ($faked): void {
            $spy->answer = $faked($key, 'indexing', 1);
        }, 'is still being built', true];
        yield 'a build the server stopped' => [static function (SpyRedis $spy, SessionIndex $index, string $key) use ($faked): void {
            $spy->answer = $faked($key, 'background indexing status', 'OOM failure');
        }, 'The server stopped building', true];
        yield 'an index another request is still building' => [static function (SpyRedis $spy, SessionIndex $index, string $key) use ($faked): void {
            $index->create();
            $spy->answer = $faked($key, 'indexing', 1);
        }, 'is still being built', true];
        yield 'an index whose build the server stopped' => [static function (SpyRedis $spy, SessionIndex $index, string $key) use ($faked): void {
            $index->create();
            $spy->answer = $faked($key, 'background indexing status', 'OOM failure');
        }, 'The server stopped building', true];
        yield 'an index made otherwise' => [static function (SpyRedis $spy, SessionIndex $index, string $key) use ($faked): void {
            $index->create();
            $spy->answer = $faked($key, 'key_type', 'HASH');
        }, 'was made otherwise', false];
        yield 'a reply that cannot be read' => [static function (SpyRedis $spy, SessionIndex $index, string $key) use ($faked): void {
            $index->create();
            $spy->answer = $faked($key, 'indexing', 'yes');
        }, 'cannot be read', false];
    }

    /**
     * A search that cannot make the missing index, or find it built, throws
     * without the query, and without the session FT.INFO's reply names.
     *
     * @param \Closure(SpyRedis, SessionIndex, string): void $fail
     */
    #[DataProvider('failedMakings')]
    public function testAFailedMakingThrowsWithoutTheQuery(\Closure $fail, string $words, bool $notReady): void
    {
        IndexTestCase::requireSearch($this->redis);
        $value = self::id();
        $this->store()->set($value, ['_sf2_attributes', 'user_id'], $value);
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex($this->store(redis: $spy), ['user_id' => IndexField::tag('user_id')]);
        $fail($spy, $index, $this->prefix.':{'.$value.'}');

        try {
            $index->count('@user_id:'.SessionIndex::tag($value));
            self::fail('the search went through');
        } catch (StoreException $e) {
            self::assertStringContainsString($words, $e->getMessage());
            self::assertSame($notReady, $e instanceof IndexNotReadyException);
            self::assertStringNotContainsString($value, print_r(get_object_vars($e), true), 'nor do its facts');
            self::assertCarriesNone([$value], $e);
        } finally {
            $spy->close();
            IndexTestCase::dropIndexesOf($this->redis, $this->prefix);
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
     * A build the server stops for memory names, in FT.INFO's reply, the
     * session it stopped at. No search's exception carries that session's
     * id, in its message or in a frame, and status() shows none of it.
     */
    public function testABuildTheServerStoppedCarriesNoSessionItNames(): void
    {
        $admin = Connection::openAdmin();
        IndexTestCase::requireSearch($admin);
        $ids = IndexTestCase::plantSessions($admin, $this->prefix, 30_000);
        $index = new SessionIndex(new RedisJsonSessionStore($admin, $this->prefix, 60), ['user_id' => IndexField::tag('user_id')]);
        $settings = $admin->config('GET', 'maxmemory*');
        self::assertIsArray($settings);
        $memory = $admin->info('memory');
        self::assertIsArray($memory);
        $used = $memory['used_memory'] ?? null;
        self::assertIsNumeric($used);

        try {
            $admin->config('SET', 'maxmemory-policy', 'noeviction');
            // room for part of the index only
            $admin->config('SET', 'maxmemory', (string) ((int) $used + 1_500_000));
            self::assertTrue($index->create());

            while (($status = $index->status())->building) {
                usleep(10_000);
            }

            self::assertSame('OOM failure', $status->buildFailure, 'the server stopped the build');
            $admin->setOption(\Redis::OPT_REPLY_LITERAL, true);
            $info = $admin->rawCommand('FT.INFO', $index->name());
            $admin->setOption(\Redis::OPT_REPLY_LITERAL, false);
            $named = preg_match('/"last indexing error key","[^"]*\{([0-9a-f]{32})\}"/', (string) json_encode($info), $found);
            self::assertSame(1, $named, 'the reply names a session');
            self::assertContains($found[1], $ids, 'one of the store\'s');
            self::assertStringNotContainsString($found[1], print_r($status, true), 'status() shows none');

            foreach (self::searches() as $what => [$search]) {
                try {
                    $search($index, '*');
                    self::fail($what.' answered');
                } catch (IndexNotReadyException $e) {
                    self::assertFalse($e->building, $what);
                    self::assertCarriesNone([$found[1]], $e);
                }
            }
        } finally {
            foreach (['maxmemory', 'maxmemory-policy'] as $name) {
                $value = $settings[$name] ?? null;
                self::assertIsString($value);
                $admin->config('SET', $name, $value);
            }

            IndexTestCase::dropIndexesOf($admin, $this->prefix);
            Connection::sweep($admin, $this->prefix.':*');
        }
    }

    /**
     * FT.INFO's reply naming a session, as faked here for a build the server
     * stopped: status() shows none of it, and create(), which drops that
     * index and fails to make it anew, throws without it.
     */
    public function testStatusAndCreateCarryNoSessionTheReplyNames(): void
    {
        IndexTestCase::requireSearch($this->redis);
        $id = self::id();
        $this->store()->set($id, ['_sf2_attributes', 'user_id'], 'alice');
        $spy = Connection::connect(new SpyRedis());
        $index = new SessionIndex($this->store(redis: $spy), ['user_id' => IndexField::tag('user_id')]);
        $key = $this->prefix.':{'.$id.'}';

        try {
            $index->create();
            $spy->answer = static fn (string $command, mixed $reply): mixed => 'FT.INFO' === $command && \is_array($reply)
                ? IndexTestCase::fakeInfo($reply, ['last indexing error key' => $key, 'background indexing status' => 'OOM failure'])
                : $reply;

            self::assertStringNotContainsString($id, print_r($index->status(), true));

            $spy->before = static function (string $command): void {
                if ('FT.CREATE' === $command) {
                    throw new \RedisException("OOM command not allowed when used memory > 'maxmemory'.");
                }
            };

            try {
                $index->create();
                self::fail('the index was made');
            } catch (StoreException $e) {
                self::assertContains('FT.DROPINDEX', array_column($spy->commands, 0), 'the stopped index was dropped');
                self::assertCarriesNone([$id], $e);
            }
        } finally {
            $spy->close();
            IndexTestCase::dropIndexesOf($this->redis, $this->prefix);
        }
    }

    /**
     * Each method that is handed FT.INFO's reply, or a part of it, and the
     * parameter that holds it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function replyReaders(): iterable
    {
        yield 'progress' => ['progress', 'info'];
        yield 'differences' => ['differences', 'info'];
        yield 'fieldDifferences' => ['fieldDifferences', 'attribute'];
        yield 'buildFailure' => ['buildFailure', 'info'];
        yield 'field' => ['field', 'flat'];
        yield 'pairs' => ['pairs', 'flat'];
        yield 'fieldOptions' => ['fieldOptions', 'tokens'];
        yield 'option' => ['option', 'name'];
        yield 'number' => ['number', 'value'];
        yield 'unreadable' => ['unreadable', 'reply'];
    }

    /**
     * Every method handed FT.INFO's reply, or a part of it, hides that
     * argument from traces, whether or not it throws today: the reply names
     * sessions.
     */
    #[DataProvider('replyReaders')]
    public function testEveryReaderOfTheInfoReplyHidesIt(string $method, string $parameter): void
    {
        $hidden = [];

        foreach ((new \ReflectionMethod(SessionIndex::class, $method))->getParameters() as $each) {
            if ([] !== $each->getAttributes(\SensitiveParameter::class)) {
                $hidden[] = $each->getName();
            }
        }

        self::assertSame([$parameter], $hidden);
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
