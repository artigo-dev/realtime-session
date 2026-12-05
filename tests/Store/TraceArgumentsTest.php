<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Store\LockException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;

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
        // the library is loaded before the server is kept busy
        $store->touch(self::id());
        $this->keepBusy(600);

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
