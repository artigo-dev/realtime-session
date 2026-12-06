<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Bundle\Redis\RedisConnector;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\TestLogger;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Value locks. A lock planted past the store stands for another holder that
 * never gives it back; a fixture process stands for one that does.
 *
 * The times are wide: a wait cut short by a release ends far below the lock
 * lifetime that would end it otherwise.
 */
final class LockTest extends StoreTestCase
{
    public function testALockIsAKeyHoldingTheHoldersTokenForTheLockLifetime(): void
    {
        $id = self::id();

        $this->store(lockTtlMs: 3_000)->lock($id, ['a']);

        $this->assertTokenIn($this->lockKey($id, ['a']));
        $ttl = $this->redis->pttl($this->lockKey($id, ['a']));
        self::assertIsInt($ttl);
        self::assertGreaterThan(2_500, $ttl);
        self::assertLessThanOrEqual(3_000, $ttl);
    }

    public function testTheEmptyPathLocksTheSession(): void
    {
        $id = self::id();
        $this->store()->lock($id, []);

        self::assertTrue($this->exists($this->lockKey($id, [])));

        $elapsed = self::timed(fn () => $this->store(lockWaitMs: 300)->get($id, ['any', 'path']));
        self::assertGreaterThanOrEqual(0.25, $elapsed, 'another holder waits for the session lock');
    }

    public function testTheStoresOwnLocksNeverHoldItUp(): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 3_000);
        $store->set($id, ['a', 'b'], 1);
        $store->lock($id, []);
        $store->lock($id, ['a']);
        $store->lock($id, ['a', 'b']);

        $elapsed = self::timed(static function () use ($store, $id): void {
            self::assertSame(1, $store->get($id, ['a', 'b']));
            self::assertTrue($store->has($id, ['a']));
            self::assertSame([['b' => 1], 1], $store->getMany($id, [['a'], ['a', 'b']]));
            self::assertSame(['a' => ['b' => 1]], $store->all($id));
            self::assertSame(2, $store->increment($id, ['a', 'b']));
            self::assertTrue($store->append($id, ['a', 'c'], 'x'));
            self::assertSame(['x'], $store->take($id, ['a', 'c']));
            self::assertTrue($store->set($id, ['a', 'd'], 'y'));
            self::assertTrue($store->remove($id, ['a', 'd']));
        });

        self::assertLessThan(1.0, $elapsed);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function locksOverAPath(): iterable
    {
        yield 'the path itself' => [['a', 'b']];
        yield 'its parent' => [['a']];
        yield 'the session' => [[]];
    }

    /**
     * @param list<string> $locked
     */
    #[DataProvider('locksOverAPath')]
    public function testAnotherHoldersLockOnAPathOrAboveHoldsUpAReadOfIt(array $locked): void
    {
        $id = self::id();
        $this->store()->set($id, ['a', 'b'], 'value');
        $this->plantLock($id, $locked, 400);

        $read = null;
        $elapsed = self::timed(function () use ($id, &$read): void {
            $read = $this->store()->get($id, ['a', 'b']);
        });

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.0, $elapsed, 'the lock expiring ended the wait');
        self::assertSame('value', $read);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function writesUnderLocks(): iterable
    {
        foreach (['set', 'remove', 'take', 'increment', 'append'] as $write) {
            foreach (self::locksOverAPath() as $name => [$locked]) {
                yield $write.' under '.$name => [$write, $locked];
            }
        }
    }

    /**
     * @param list<string> $locked
     */
    #[DataProvider('writesUnderLocks')]
    public function testAnotherHoldersLockOnAPathOrAboveHoldsUpEveryWriteOfIt(string $write, array $locked): void
    {
        $id = self::id();
        $store = $this->store();
        // what each write takes at the path
        $store->set($id, ['a', 'b'], 'append' === $write ? ['e'] : 1);
        $this->plantLock($id, $locked, 400);

        $result = null;
        $elapsed = self::timed(static function () use ($store, $id, $write, &$result): void {
            $result = match ($write) {
                'set' => $store->set($id, ['a', 'b'], 2),
                'remove' => $store->remove($id, ['a', 'b']),
                'take' => $store->take($id, ['a', 'b']),
                'increment' => $store->increment($id, ['a', 'b']),
                default => $store->append($id, ['a', 'b'], 'x'),
            };
        });

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.0, $elapsed);
        self::assertNotNull($result, 'written once the lock was gone');
        self::assertNotFalse($result);
    }

    public function testALockBelowAPathOrBesideItHoldsUpNothingOfIt(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], ['b' => 1]);
        $this->plantLock($id, ['a', 'b'], 5_000);
        $this->plantLock($id, ['other'], 5_000);
        $this->plantLock($id, ['a.b'], 5_000);

        // "a.b" is one segment beside "a", not "b" below it
        $elapsed = self::timed(static function () use ($store, $id): void {
            self::assertSame(['b' => 1], $store->get($id, ['a']));
            self::assertTrue($store->has($id, ['a']));
            self::assertSame(['a' => ['b' => 1]], $store->all($id));
            self::assertTrue($store->set($id, ['a'], ['b' => 2]));
            self::assertSame(1, $store->increment($id, ['n']));
        });

        // a path that is held up waits 3 s here
        self::assertLessThan(1.0, $elapsed);
    }

    public function testAWriterWaitsForTheReleaseAndThenWrites(): void
    {
        $id = self::id();
        $holder = $this->client('hold', $id, 5_000, '["v"]', '800', '"theirs"');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $written = null;
        $elapsed = self::timed(function () use ($id, &$written): void {
            $written = $this->store()->set($id, ['v'], 'mine');
        });

        self::assertTrue($written);
        self::assertGreaterThanOrEqual(0.4, $elapsed);
        self::assertLessThan(2.5, $elapsed, 'woken by the release, not by its own deadline');
        self::assertSame(['written' => true], $holder->result());
        self::assertSame('mine', $this->store()->get($id, ['v']), 'the waiting write came after the holder\'s');
    }

    /**
     * The holder takes the lock again at once after its write: a writer
     * that finds it taken again waits on, whatever its own lock lifetime,
     * and never writes into the second hold.
     */
    public function testAWriterThatFindsTheLockTakenAgainWaitsOn(): void
    {
        $id = self::id();
        $holder = $this->client('hold-twice', $id, 5_000, '500', '1500');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $elapsed = self::timed(function () use ($id): void {
            self::assertTrue($this->store(lockTtlMs: 600)->set($id, ['v'], 'mine'));
        });

        self::assertSame(['written' => true], $holder->result());

        // written between the two holds, or after the second
        if ($elapsed < 0.8) {
            self::assertGreaterThanOrEqual(0.4, $elapsed);
            self::assertSame('second', $this->store()->get($id, ['v']));
        } else {
            self::assertGreaterThanOrEqual(1.9, $elapsed, 'the second hold was waited for');
            self::assertLessThan(4.0, $elapsed);
            self::assertSame('mine', $this->store()->get($id, ['v']));
        }
    }

    /**
     * Another holder takes the lock between the end of a write's wait and
     * the write: the write is held up again and waits for that holder too.
     */
    public function testAWriteThatFindsTheLockTakenAgainAfterItsWaitWaitsAgain(): void
    {
        $id = self::id();
        $this->plantLock($id, ['v'], 300);
        $spy = Connection::connect(new SpyRedis());
        $set = RedisJsonSessionStore::libraryName().'_set';
        $taken = false;

        // the first holder's lock is gone when the write is sent again
        $spy->before = function (string $command, mixed ...$arguments) use ($id, $set, &$taken): void {
            if ('FCALL' === $command && $set === ($arguments[0] ?? null) && !$taken && !$this->exists($this->lockKey($id, ['v']))) {
                $this->plantLock($id, ['v'], 1_000, 'second');
                $taken = true;
            }
        };

        $elapsed = self::timed(function () use ($spy, $id): void {
            self::assertTrue($this->store(redis: $spy)->set($id, ['v'], 'mine'));
        });

        self::assertTrue($taken, 'the second holder took the lock');
        self::assertGreaterThanOrEqual(1.2, $elapsed, 'the second holder\'s lock was waited for');
        self::assertLessThan(3.0, $elapsed);
        self::assertSame('mine', $this->store()->get($id, ['v']));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function readsAndWrites(): iterable
    {
        yield 'a read' => [false];
        yield 'a write' => [true];
    }

    /**
     * Two holders' locks in the way, one above the path and one on it, that
     * go one after the other: each is waited for in turn.
     */
    #[DataProvider('readsAndWrites')]
    public function testEveryLockInTheWayIsWaitedForInTurn(bool $write): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 300);
        $store->set($id, ['a', 'v'], 'before');
        $this->plantLock($id, ['a'], 400);
        $this->plantLock($id, ['a', 'v'], 1_200);

        $elapsed = self::timed(static function () use ($store, $id, $write): void {
            if ($write) {
                self::assertTrue($store->set($id, ['a', 'v'], 'after'));
            } else {
                self::assertSame('before', $store->get($id, ['a', 'v']));
            }
        });

        self::assertGreaterThanOrEqual(1.1, $elapsed, 'the second lock was waited for too');
        self::assertLessThan(3.0, $elapsed);
        self::assertSame($write ? 'after' : 'before', $store->get($id, ['a', 'v']));
    }

    public function testASessionLockHoldsUpAWriteAnywhereUntilItsRelease(): void
    {
        $id = self::id();
        $holder = $this->client('hold', $id, 5_000, '[]', '700', '["shoe"]');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $elapsed = self::timed(function () use ($id): void {
            self::assertSame(1, $this->store()->increment($id, ['visits']));
        });

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.5, $elapsed);
        self::assertSame(['written' => true], $holder->result());
        self::assertSame(['basket' => ['products' => ['shoe']], 'visits' => 1], $this->store()->all($id));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function waiters(): iterable
    {
        yield 'listening on the channel' => [true];
        yield 'polling the lock' => [false];
    }

    #[DataProvider('waiters')]
    public function testAReaderIsWokenByTheReleaseAndReadsTheNewValue(bool $subscriber): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 5_000);
        $store->set($id, ['v'], 'before');
        $store->lock($id, ['v']);
        $reader = $this->client('get', $id, 5_000, '["v"]', $subscriber ? '1' : '0');
        self::assertTrue($this->waitForKey($this->signalKey('reading', $id)));
        usleep(600_000);

        $store->set($id, ['v'], 'after');

        $result = $reader->result();
        self::assertSame('after', $result['value'] ?? null);
        self::assertIsFloat($result['ms'] ?? null);
        self::assertGreaterThanOrEqual(400, $result['ms']);
        self::assertLessThan(3_000, $result['ms'], 'woken by the release, not by the lock lifetime');
    }

    #[DataProvider('waiters')]
    public function testAWriterIsWokenByTheRelease(bool $subscriber): void
    {
        $id = self::id();
        $holder = $this->client('hold', $id, 5_000, '["v"]', '700', '"theirs"');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $elapsed = self::timed(function () use ($id, $subscriber): void {
            self::assertTrue($this->store(lockTtlMs: 4_000, subscriber: $subscriber)->set($id, ['v'], 'mine'));
        });

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.5, $elapsed);
        self::assertSame(['written' => true], $holder->result());
        self::assertSame('mine', $this->store()->get($id, ['v']));
    }

    #[DataProvider('waiters')]
    public function testAWaiterListensOnTheLocksChannelOrPolls(bool $subscriber): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 5_000);
        $store->lock($id, ['v']);
        $channel = $this->channel($id, ['v']);
        $reader = $this->client('get', $id, 5_000, '["v"]', $subscriber ? '1' : '0');
        self::assertTrue($this->waitForKey($this->signalKey('reading', $id)));

        if ($subscriber) {
            self::assertTrue($this->waitForSubscriber($channel), 'it listens on the lock\'s channel');
        } else {
            usleep(300_000);
            self::assertFalse($this->waitForSubscriber($channel, 0.5), 'it does not listen');
        }

        $store->release($id, ['v']);
        self::assertArrayHasKey('value', $reader->result());
    }

    /**
     * A message only wakes a waiter: it looks at the lock again and waits
     * on, on the same connection, while the lock is held.
     */
    public function testAMessageWhileTheLockIsHeldDoesNotEndTheWait(): void
    {
        $id = self::id();
        $opened = 0;
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockWaitMs: 1_000, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;

            return Connection::connect();
        });
        $store->set($id, ['v'], 'value');
        // a lock that outlives the wait, so only the wait's own end ends it
        $this->plantLock($id, ['v'], 10_000);
        $publisher = $this->client('publish', $id, 3_000, $this->channel($id, ['v']), '200');

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        self::assertSame(['received' => 1], $publisher->result(), 'the waiter heard the message');
        self::assertGreaterThanOrEqual(0.95, $elapsed, 'and waited on to the end of its wait');
        self::assertLessThan(2.5, $elapsed);
        self::assertSame(1, $opened, 'on one connection');
    }

    /**
     * Messages one after another while the lock is held, then the release:
     * the waiter looks at the lock after each and ends the wait once it is
     * gone, on one connection.
     */
    public function testABurstOfReleasesDuringOneWaitEndsItOnlyOnceTheLockIsGone(): void
    {
        $id = self::id();
        $spy = Connection::connect(new SpyRedis());
        $opened = 0;
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 4_000, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;

            return Connection::connect();
        });
        $store->set($id, ['v'], 'before');
        $this->plantLock($id, ['v'], 5_000);
        // the messages start once the waiter listens, past its first look
        $burst = $this->client('burst', $id, 3_000, $this->channel($id, ['v']), $this->lockKey($id, ['v']), '50', '200', '400');
        $spy->commands = [];

        $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, ['v'], 'after')));

        self::assertSame(['listening' => true, 'heard' => 50, 'released' => 1], $burst->result(), 'every message reached the waiter while the lock was held');
        self::assertGreaterThanOrEqual(0.35, $elapsed, 'not ended by the messages before the release');
        self::assertLessThan(3.0, $elapsed, 'ended by the release, not by the lock lifetime');
        self::assertSame(1, $opened, 'on one connection');
        $looks = array_filter($spy->commands, static fn (array $command): bool => 'PTTL' === $command[0]);
        self::assertLessThanOrEqual(52, \count($looks), 'one look per message at most');
        self::assertCount(2, $spy->functionCalls(), 'the write held up, and the same write once the lock was gone');
        self::assertSame('after', $store->get($id, ['v']));
    }

    /**
     * The server closes the second connection while the waiter listens: the
     * waiter polls the lock for the rest of the wait, so the write still
     * waits for the holder, and later waits poll without a connection.
     */
    public function testASubscriberKilledWhileListeningLeavesTheWaiterPolling(): void
    {
        $id = self::id();
        $name = 'rs-test-waiter-'.bin2hex(random_bytes(4));
        $opened = 0;
        $spy = Connection::connect(new SpyRedis());
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 4_000, subscriberFactory: static function () use ($name, &$opened): \Redis {
            ++$opened;
            $subscriber = Connection::connect();
            $subscriber->client('setname', $name);

            return $subscriber;
        });
        $store->set($id, ['v'], 'before');
        $this->plantLock($id, ['v'], 1_500);
        $killer = $this->client('kill', $id, 3_000, $this->channel($id, ['v']), $name, '300');
        $spy->commands = [];

        $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, ['v'], 'after')));

        self::assertSame(['listening' => true, 'killed' => 1], $killer->result());
        self::assertGreaterThanOrEqual(1.0, $elapsed, 'the holder\'s lock was waited for');
        self::assertLessThan(3.0, $elapsed);
        self::assertCount(2, $spy->functionCalls(), 'nothing sent in between but looks at the lock');
        self::assertSame(1, $opened);

        $this->plantLock($id, ['w'], 400);
        self::assertGreaterThanOrEqual(0.3, self::timed(static fn () => self::assertTrue($store->set($id, ['w'], 1))));
        self::assertSame(1, $opened, 'a later wait polls without a connection');
    }

    /**
     * The server answers the subscription with an error, as it does for a
     * user without the channel: the waiter polls, in this wait and in the
     * next, and lock() calls its function once per release, not in a loop.
     */
    public function testARefusedSubscriptionLeavesTheWaiterPolling(): void
    {
        $id = self::id();
        $opened = 0;
        $spy = Connection::connect(new SpyRedis());
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 4_000, lockWaitMs: 4_000, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;
            $subscriber = Connection::connect(new SpyRedis());
            // SUBSCRIBE without a channel: an error reply
            $subscriber->rewrite = static fn (string $command, array $arguments): array => 'SUBSCRIBE' === $command ? [] : array_values($arguments);

            return $subscriber;
        });
        $this->plantLock($id, ['v'], 600);
        $spy->commands = [];

        $elapsed = self::timed(static fn () => $store->lock($id, ['v']));

        self::assertGreaterThanOrEqual(0.45, $elapsed, 'the holder\'s lock was waited for');
        self::assertLessThan(2.5, $elapsed);
        self::assertCount(2, $spy->functionCalls(), 'one try before the wait and one after');
        $this->assertTokenIn($this->lockKey($id, ['v']));

        $this->plantLock($id, ['w'], 400);
        self::assertGreaterThanOrEqual(0.3, self::timed(static fn () => self::assertTrue($store->set($id, ['w'], 1))));
        self::assertSame(1, $opened, 'the factory was asked once');
    }

    /**
     * @return iterable<string, array{\Closure(): \Redis}>
     */
    public static function failingFactories(): iterable
    {
        yield 'a factory that throws' => [static fn (): \Redis => throw new \RuntimeException('no second connection')];
        // the DSN is read, and the host looked up, when the factory is called
        yield 'a host that does not resolve' => [static fn (): \Redis => RedisConnector::subscriberFactory('redis://rs-test-nohost.invalid:6379')(5.0)];
    }

    /**
     * @param \Closure(): \Redis $factory
     */
    #[DataProvider('failingFactories')]
    public function testASubscriberFactoryThatFailsLeavesTheWaiterPolling(\Closure $factory): void
    {
        $id = self::id();
        $opened = 0;
        $store = new RedisJsonSessionStore(
            $this->redis,
            $this->prefix,
            60,
            lockTtlMs: 4_000,
            subscriberFactory: static function () use ($factory, &$opened): \Redis {
                ++$opened;

                return $factory();
            },
        );
        $holder = $this->client('hold', $id, 5_000, '["v"]', '600', '"theirs"');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));
        // the resolver's warning, which the waiter's failure stands for
        set_error_handler(static fn (int $level, string $message): bool => str_contains($message, 'getaddrinfo') || str_contains($message, 'php_network_getaddresses'), \E_WARNING);

        try {
            $elapsed = self::timed(static function () use ($store, $id): void {
                self::assertTrue($store->set($id, ['v'], 'mine'));
            });

            $this->plantLock($id, ['w'], 400);
            $later = self::timed(static fn () => self::assertTrue($store->set($id, ['w'], 1)));
        } finally {
            restore_error_handler();
        }

        self::assertGreaterThanOrEqual(0.3, $elapsed, 'the holder\'s lock was waited for');
        self::assertLessThan(2.5, $elapsed);
        self::assertSame(['written' => true], $holder->result());
        self::assertSame('mine', $store->get($id, ['v']));
        self::assertGreaterThanOrEqual(0.3, $later);
        self::assertSame(1, $opened, 'asked once, not again for the later wait');
    }

    /**
     * A factory that hands out the connection of an earlier wait: phpredis
     * takes it for one that listens already and hears nothing on it, so the
     * waiter polls from then on.
     */
    public function testAFactoryThatHandsOutOneConnectionTwiceLeavesTheWaiterPolling(): void
    {
        $id = self::id();
        $subscriber = Connection::connect();
        $opened = 0;
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 3_000, subscriberFactory: static function () use ($subscriber, &$opened): \Redis {
            ++$opened;

            return $subscriber;
        });

        foreach (['a', 'b', 'c'] as $path) {
            $this->plantLock($id, [$path], 400);
            $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, [$path], 1)));

            self::assertGreaterThanOrEqual(0.3, $elapsed, 'the lock on '.$path.' was waited for');
            self::assertLessThan(2.0, $elapsed);
        }

        self::assertSame(2, $opened, 'asked again for the second wait only');
    }

    /**
     * The factory is told how long the wait has left, so its connect and
     * reads take no longer.
     */
    public function testTheFactoryIsGivenTheTimeTheWaitHasLeft(): void
    {
        $id = self::id();
        $given = [];
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockWaitMs: 2_000, subscriberFactory: static function (float $timeout) use (&$given): \Redis {
            $given[] = $timeout;

            return Connection::connect();
        });
        $this->plantLock($id, ['v'], 300);

        self::assertTrue($store->set($id, ['v'], 1));

        self::assertCount(1, $given);
        self::assertGreaterThan(1.5, $given[0]);
        self::assertLessThanOrEqual(2.0, $given[0], 'no more than the write waits: the lock wait');
    }

    /**
     * A read timeout may fire a little before its time, as it does on Linux:
     * the moment it leaves of the wait is polled, not given a connection of
     * its own, and the next wait listens again.
     */
    public function testAReadTimeoutThatFiresEarlyOpensNoSecondConnection(): void
    {
        $id = self::id();
        $opened = 0;
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockWaitMs: 300, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;

            return Connection::connect(new class extends \Redis {
                /**
                 * Times out five milliseconds before the read timeout.
                 *
                 * @param array<string> $channels
                 */
                public function subscribe(array $channels, callable $cb): bool
                {
                    usleep(max(0, (int) ($this->getReadTimeout() * 1_000_000) - 5_000));

                    throw new \RedisException('read error on connection');
                }
            });
        });
        $store->set($id, ['v'], 'value');
        // a lock that outlives the wait, so only the wait's own end ends it
        $this->plantLock($id, ['v'], 10_000);

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        self::assertGreaterThanOrEqual(0.3, $elapsed, 'waited to the end');
        self::assertLessThan(1.0, $elapsed);
        self::assertSame(1, $opened);

        $store->get($id, ['v']);

        self::assertSame(2, $opened, 'an early timeout is no failure: the next wait listens');
    }

    /**
     * A second connection the server closed before the subscription:
     * phpredis would open it again, up to its retries, unseen by the waiter;
     * the waiter turns that off and polls instead.
     */
    public function testALostSecondConnectionIsNotOpenedAgainBehindTheWaitersBack(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $error);
        self::assertIsResource($server, (string) $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 3_000, subscriberFactory: static function () use ($server, $port): \Redis {
            $subscriber = new \Redis();
            $subscriber->connect('127.0.0.1', $port, 1.0);
            // the server's side closes it at once, and the close arrives
            $accepted = stream_socket_accept($server, 1.0);
            self::assertIsResource($accepted);
            fclose($accepted);
            usleep(50_000);

            return $subscriber;
        });
        $id = self::id();
        $this->plantLock($id, ['v'], 500);

        try {
            $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, ['v'], 1)));

            self::assertGreaterThanOrEqual(0.4, $elapsed);
            self::assertLessThan(2.0, $elapsed, 'ended by the lock\'s expiry, not by a reply nobody sends');
            $pending = [$server];
            $none = null;
            self::assertSame(0, stream_select($pending, $none, $none, 0), 'no connection was opened again');
        } finally {
            fclose($server);
        }
    }

    /**
     * A release just before the subscription reaches no one: the look after
     * the subscription finds the lock gone, and the connection is closed.
     */
    public function testAReleaseJustBeforeTheSubscriptionEndsTheWait(): void
    {
        $id = self::id();
        $lockKey = $this->lockKey($id, ['v']);
        $channel = $this->channel($id, ['v']);
        $this->store()->set($id, ['v'], 'value');
        $this->plantLock($id, ['v'], 3_000);
        $released = 0;
        $subscriber = Connection::connect(new SpyRedis());
        $subscriber->before = function (string $command) use ($lockKey, $channel, &$released): void {
            if ('SUBSCRIBE' !== $command || $released > 0) {
                return;
            }

            ++$released;
            self::assertSame(1, $this->redis->del($lockKey));
            self::assertSame(0, $this->redis->publish($channel, 'released'), 'nobody listens yet');
        };
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 3_000, subscriberFactory: static fn (): \Redis => $subscriber);

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        self::assertLessThan(1.0, $elapsed, 'not held up for the lock\'s lifetime');
        self::assertSame(1, $released);
        self::assertSame([['SUBSCRIBE', $channel]], $subscriber->commands, 'nothing sent on it but the subscription');
        self::assertFalse($subscriber->isConnected(), 'closed when the wait ended');
        self::assertSame(0, $this->subscribers($channel));
    }

    /**
     * Releases between the subscription and the look are messages nobody
     * reads: the look finds the lock gone, and the connection that holds
     * them is closed, never used again.
     */
    public function testAReleaseBetweenTheSubscriptionAndTheLookEndsTheWait(): void
    {
        $id = self::id();
        $lockKey = $this->lockKey($id, ['v']);
        $channel = $this->channel($id, ['v']);
        $this->store()->set($id, ['v'], 'value');
        $this->plantLock($id, ['v'], 3_000);
        $heardBy = [];
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command) use ($lockKey, $channel, &$heardBy): void {
            // the look comes once the subscription is confirmed
            if ('PTTL' === $command && [] === $heardBy) {
                self::assertSame(1, $this->redis->del($lockKey));

                for ($i = 0; $i < 3; ++$i) {
                    $heardBy[] = $this->redis->publish($channel, 'released');
                }
            }
        };
        $subscriber = Connection::connect(new SpyRedis());
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 3_000, subscriberFactory: static fn (): \Redis => $subscriber);

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        self::assertLessThan(1.0, $elapsed, 'not held up for the lock\'s lifetime');
        self::assertSame([1, 1, 1], $heardBy, 'published while the waiter was subscribed');
        self::assertSame([['SUBSCRIBE', $channel]], $subscriber->commands, 'nothing sent on it after the subscription');
        self::assertFalse($subscriber->isConnected(), 'closed with the messages unread');
        self::assertSame(0, $this->subscribers($channel));
    }

    /**
     * A release between the look and the listening comes before the
     * listening's own confirmation: the waiter looks again on a new
     * connection, finds the lock gone, and closes both.
     */
    public function testAReleaseBetweenTheLookAndTheListeningEndsTheWait(): void
    {
        $id = self::id();
        $lockKey = $this->lockKey($id, ['v']);
        $channel = $this->channel($id, ['v']);
        $this->store()->set($id, ['v'], 'value');
        $this->plantLock($id, ['v'], 3_000);
        $subscribes = 0;
        $heardBy = null;
        $connections = [];
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 3_000, subscriberFactory: function () use ($lockKey, $channel, &$subscribes, &$heardBy, &$connections): \Redis {
            $subscriber = $connections[] = Connection::connect(new SpyRedis());
            $subscriber->before = function (string $command) use ($lockKey, $channel, &$subscribes, &$heardBy): void {
                // the second SUBSCRIBE is the listening
                if ('SUBSCRIBE' === $command && 2 === ++$subscribes) {
                    self::assertSame(1, $this->redis->del($lockKey));
                    $heardBy = $this->redis->publish($channel, 'released');
                }
            };

            return $subscriber;
        });

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        self::assertLessThan(1.0, $elapsed, 'not held up for the lock\'s lifetime');
        self::assertSame(1, $heardBy, 'published while the waiter was subscribed');
        self::assertCount(2, $connections, 'a new connection looked again');

        foreach ($connections as $connection) {
            self::assertFalse($connection->isConnected());
        }

        self::assertSame(0, $this->subscribers($channel));
    }

    /**
     * A lock looked at in its last millisecond answers PTTL with 0, as Redis
     * rounds what is left down, and expires the next moment without a
     * message: the waiter listens for that moment, not for its whole wait.
     */
    public function testALockLookedAtInItsLastMillisecondEndsTheWaitWithIt(): void
    {
        $id = self::id();
        $lockKey = $this->lockKey($id, ['v']);
        $this->store()->set($id, ['v'], 'value');
        $this->plantLock($id, ['v'], 3_000);
        $looks = 0;
        $spy = Connection::connect(new SpyRedis());
        $spy->answer = function (string $command, mixed $reply) use ($lockKey, &$looks): mixed {
            if ('PTTL' !== $command || 1 !== ++$looks) {
                return $reply;
            }

            // the reply of its last millisecond, and its expiry after it
            self::assertSame(1, $this->redis->del($lockKey));

            return 0;
        };
        $opened = 0;
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 3_000, lockWaitMs: 5_000, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;

            return Connection::connect();
        });

        $elapsed = self::timed(static fn () => self::assertSame('value', $store->get($id, ['v'])));

        self::assertLessThan(1.0, $elapsed, 'not held up for the whole wait');
        self::assertSame(2, $looks, 'looked at again once the moment was over');
        self::assertSame(1, $opened);
    }

    /**
     * A lock without an expiry, which no store leaves but a holder of its
     * own may, answers PTTL with -1: the waiter listens on one connection
     * until the release, and without one until its lock wait ends.
     */
    #[DataProvider('releases')]
    public function testALockWithoutAnExpiryIsListenedForOnOneConnection(bool $released): void
    {
        $id = self::id();
        $lockKey = $this->lockKey($id, ['v']);
        $this->store()->set($id, ['v'], 'before');
        self::assertTrue($this->redis->set($lockKey, 'foreign'));
        $opened = 0;
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 3_000, lockWaitMs: $released ? 5_000 : 600, subscriberFactory: static function () use (&$opened): \Redis {
            ++$opened;

            return Connection::connect();
        });
        // deletes the lock and announces it 300 ms after the waiter listens
        $releaser = $released ? $this->client('burst', $id, 3_000, $this->channel($id, ['v']), $lockKey, '0', '0', '300') : null;

        try {
            $elapsed = self::timed(static fn () => self::assertSame('before', $store->get($id, ['v'])));

            if (null === $releaser) {
                self::assertGreaterThanOrEqual(0.55, $elapsed, 'waited to the end of its lock wait');
                self::assertLessThan(1.5, $elapsed);
            } else {
                self::assertSame(['listening' => true, 'heard' => 0, 'released' => 1], $releaser->result());
                self::assertGreaterThanOrEqual(0.25, $elapsed);
                self::assertLessThan(2.0, $elapsed, 'the release ended it');
            }

            self::assertSame(1, $opened);
        } finally {
            $this->redis->del($lockKey);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function releases(): iterable
    {
        yield 'released' => [true];
        yield 'never released' => [false];
    }

    /**
     * A second connection with an answer it has not read yet answers the
     * subscription with that: the waiter closes it and polls.
     */
    public function testASubscriptionAnsweredOutOfStepLeavesTheWaiterPolling(): void
    {
        $id = self::id();
        $other = 'rs-test-other:'.bin2hex(random_bytes(6));
        $subscriber = Connection::connect();
        self::assertIsArray($subscriber->rawCommand('SUBSCRIBE', $other));
        self::assertSame(1, $this->redis->publish($other, 'unread'));
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 4_000, subscriberFactory: static fn (): \Redis => $subscriber);
        $holder = $this->client('hold', $id, 5_000, '["v"]', '600', '"theirs"');
        self::assertTrue($this->waitForKey($this->signalKey('held', $id)));

        $elapsed = self::timed(static function () use ($store, $id): void {
            self::assertTrue($store->set($id, ['v'], 'mine'));
        });

        self::assertGreaterThanOrEqual(0.3, $elapsed, 'the holder\'s lock was waited for');
        self::assertLessThan(2.5, $elapsed, 'the release was seen');
        self::assertSame(['written' => true], $holder->result());
        self::assertSame(0, $this->subscribers($other), 'the connection was closed');
    }

    /**
     * How many connections listen on the channel.
     */
    private function subscribers(string $channel): int
    {
        // [channel, number of subscribers]
        $reply = $this->redis->rawCommand('PUBSUB', 'NUMSUB', $channel);
        $count = \is_array($reply) ? ($reply[1] ?? null) : null;
        self::assertIsInt($count);

        return $count;
    }

    public function testASetOnExactlyALockedPathReleasesAndNotifiesInTheSameStep(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['v'], 1);
        $store->lock($id, ['v']);
        $channel = $this->channel($id, ['v']);
        $listener = $this->client('listen', $id, 3_000, $channel, '5000');
        self::assertTrue($this->waitForSubscriber($channel));

        $spy = Connection::connect(new SpyRedis());
        $spying = $this->store(redis: $spy);
        $spying->lock($id, ['w']);
        $spy->commands = [];
        $spying->set($id, ['w'], 1);
        self::assertSame([RedisJsonSessionStore::libraryName().'_set'], array_column($spy->functionCalls(), 0), 'no call of its own to release');
        self::assertCount(1, $spy->commands);

        self::assertTrue($store->set($id, ['v'], 2));

        self::assertFalse($this->exists($this->lockKey($id, ['v'])));
        self::assertFalse($this->exists($this->lockKey($id, ['w'])));
        self::assertSame(['message' => '1'], $listener->result());
    }

    public function testTheOtherWritesKeepTheLock(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->lock($id, ['v']);

        $store->increment($id, ['v']);
        $store->take($id, ['v']);
        $store->append($id, ['v'], 'x');
        $store->take($id, ['v']);
        $store->set($id, ['v', 'below'], 1);
        $store->remove($id, ['v', 'below']);
        // a removal and the writes after it can be one change under the lock
        self::assertTrue($store->remove($id, ['v']));

        self::assertTrue($this->exists($this->lockKey($id, ['v'])));
        self::assertGreaterThanOrEqual(0.25, self::timed(fn () => $this->store(lockWaitMs: 300)->set($id, ['v'], 'other')), 'still held for others');
    }

    public function testAWriteOnAPathBelowALockKeepsTheLock(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->lock($id, ['v']);

        self::assertTrue($store->set($id, ['v', 'w'], 1));

        self::assertTrue($this->exists($this->lockKey($id, ['v'])));
        self::assertGreaterThanOrEqual(0.25, self::timed(fn () => $this->store(lockWaitMs: 300)->get($id, ['v', 'w'])), 'still held for others');
    }

    public function testReleaseGivesBackAndNotifies(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->lock($id, ['v']);
        $channel = $this->channel($id, ['v']);
        $listener = $this->client('listen', $id, 3_000, $channel, '5000');
        self::assertTrue($this->waitForSubscriber($channel));

        $store->release($id, ['v']);

        self::assertFalse($this->exists($this->lockKey($id, ['v'])));
        self::assertSame(['message' => '1'], $listener->result());
        $store->release($id, ['v']);
        $store->release($id, ['never', 'locked']);
    }

    public function testAStoreThatLostItsLockToExpiryLeavesTheNewHoldersLockAlone(): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 200);
        $store->lock($id, ['v']);
        usleep(300_000);
        $this->plantLock($id, ['v'], 5_000, 'newer');

        $store->release($id, ['v']);
        self::assertSame('newer', $this->redis->get($this->lockKey($id, ['v'])), 'release');

        $store->lock($id, ['w']);
        usleep(300_000);
        $this->plantLock($id, ['w'], 5_000, 'newer');

        try {
            $store->set($id, ['w'], 1);
            self::fail('written under a lock another holder has now');
        } catch (LockException $e) {
            self::assertSame('The lock on ["w"] ran out before the write to ["w"]; nothing was written.', $e->getMessage());
        }

        self::assertSame('newer', $this->redis->get($this->lockKey($id, ['w'])), 'the write on it');
        self::assertNull($this->stored($id, 'w'));
    }

    public function testReleaseAllGivesBackEveryLockOfTheStoreAndNoOther(): void
    {
        $first = self::id();
        $second = self::id();
        $store = $this->store();
        $store->lock($first, []);
        $store->lock($first, ['a']);
        $store->lock($second, ['b', 'c']);
        $this->store()->lock($second, ['other']);

        $store->releaseAll();

        self::assertFalse($this->exists($this->lockKey($first, [])));
        self::assertFalse($this->exists($this->lockKey($first, ['a'])));
        self::assertFalse($this->exists($this->lockKey($second, ['b', 'c'])));
        self::assertTrue($this->exists($this->lockKey($second, ['other'])));
    }

    public function testALockItsHolderNeverGivesBackExpires(): void
    {
        $id = self::id();
        $this->store(lockTtlMs: 300)->lock($id, ['v']);
        $other = $this->store(lockTtlMs: 3_000);

        $elapsed = self::timed(static fn () => self::assertTrue($other->set($id, ['v'], 'after expiry')));

        self::assertGreaterThanOrEqual(0.2, $elapsed);
        self::assertLessThan(1.5, $elapsed);
        self::assertSame('after expiry', $other->get($id, ['v']));

        $other->lock($id, ['v']);
        self::assertTrue($this->exists($this->lockKey($id, ['v'])));
    }

    /**
     * A plain read or write never fails for a lock: past the lock wait it
     * reads what is there, or writes.
     */
    public function testTheLockWaitBoundsTheWaitForALockThatOutlivesIt(): void
    {
        $id = self::id();
        $store = $this->store(lockWaitMs: 300);
        $store->set($id, ['v'], 'before');
        $this->plantLock($id, ['v'], 10_000);

        $elapsed = self::timed(static function () use ($store, $id): void {
            self::assertSame('before', $store->get($id, ['v']));
            self::assertTrue($store->set($id, ['v'], 'regardless'));
        });

        self::assertGreaterThanOrEqual(0.5, $elapsed, 'each waited once');
        self::assertLessThan(2.0, $elapsed);
        self::assertSame('regardless', $store->get($id, ['v']));
        self::assertTrue($this->exists($this->lockKey($id, ['v'])), 'the other holder\'s lock stays');
    }

    public function testLockingAPathItHoldsChangesNothing(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->lock($id, ['v']);
        $token = $this->redis->get($this->lockKey($id, ['v']));

        $elapsed = self::timed(static fn () => $store->lock($id, ['v']));

        self::assertLessThan(0.1, $elapsed);
        self::assertSame($token, $this->redis->get($this->lockKey($id, ['v'])));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function locksALockWaitsFor(): iterable
    {
        yield 'on the path' => [['a', 'b']];
        yield 'on its parent' => [['a']];
        yield 'on the session' => [[]];
    }

    /**
     * @param list<string> $locked
     */
    #[DataProvider('locksALockWaitsFor')]
    public function testLockWaitsForAnotherHoldersLockOnThePathOrAbove(array $locked): void
    {
        $id = self::id();
        $this->plantLock($id, $locked, 400);
        $store = $this->store(lockTtlMs: 3_000, lockWaitMs: 5_000);

        $elapsed = self::timed(static fn () => $store->lock($id, ['a', 'b']));

        self::assertGreaterThanOrEqual(0.3, $elapsed);
        self::assertLessThan(2.0, $elapsed);
        $this->assertTokenIn($this->lockKey($id, ['a', 'b']));
    }

    public function testLockGivesUpAfterItsWaitAndHoldsNothing(): void
    {
        $id = self::id();
        $this->plantLock($id, ['v'], 10_000);
        $store = $this->store(lockTtlMs: 3_000, lockWaitMs: 400);
        $failure = null;

        $elapsed = self::timed(static function () use ($store, $id, &$failure): void {
            try {
                $store->lock($id, ['v']);
            } catch (StoreException $e) {
                $failure = $e;
            }
        });

        self::assertInstanceOf(StoreException::class, $failure);
        self::assertGreaterThanOrEqual(0.35, $elapsed);
        self::assertLessThan(2.0, $elapsed);

        $store->releaseAll();
        $store->release($id, ['v']);
        self::assertSame('foreign', $this->redis->get($this->lockKey($id, ['v'])));
    }

    /**
     * The message of a lock that stayed held and each log line of the wait
     * name the lock by its path, never by its key, which carries the
     * session id.
     */
    public function testAWaitNamesTheLockByItsPathNotByTheId(): void
    {
        $id = self::id();
        $this->plantLock($id, ['a', 'b'], 10_000);
        $spy = Connection::connect(new SpyRedis());
        $failures = 2;
        // the first two looks at the lock fail
        $spy->before = static function (string $command) use (&$failures): void {
            if (\in_array($command, ['PTTL', 'EXISTS'], true) && $failures-- > 0) {
                throw new \RuntimeException('the look failed');
            }
        };
        $logger = new TestLogger();
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, lockWaitMs: 300, logger: $logger);

        try {
            $store->lock($id, ['a', 'b']);
            self::fail('the lock was taken');
        } catch (StoreException $e) {
            self::assertSame('The lock on ["a","b"] was not free within 300 ms.', $e->getMessage());
        }

        self::assertContains('The lock on ["a","b"] could not be looked at: the look failed', $logger->messages('debug'));

        foreach ($logger->records as $record) {
            self::assertStringNotContainsString($id, json_encode($record, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        }
    }

    public function testAForcedWriteStillGivesBackTheWritersOwnLock(): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 3_000);
        $store->lock($id, ['v']);
        $this->plantLock($id, [], 300);

        $elapsed = self::timed(static fn () => self::assertTrue($store->set($id, ['v'], 1)));

        self::assertGreaterThanOrEqual(0.2, $elapsed, 'the session lock was waited for');
        self::assertFalse($this->exists($this->lockKey($id, ['v'])));
        self::assertLessThan(0.5, self::timed(fn () => $this->store()->lock($id, ['v'])), 'free for another holder');
    }

    public function testADottedSegmentAndTwoLevelsAreTwoLocks(): void
    {
        $id = self::id();
        $this->store()->lock($id, ['a.b']);
        $this->store()->lock($id, ['a', 'b']);

        self::assertNotSame($this->lockKey($id, ['a.b']), $this->lockKey($id, ['a', 'b']));
        self::assertTrue($this->exists($this->lockKey($id, ['a.b'])));
        self::assertTrue($this->exists($this->lockKey($id, ['a', 'b'])));
    }

    public function testConcurrentIncrementsLoseNothing(): void
    {
        $id = self::id();
        $clients = [];

        for ($i = 0; $i < 3; ++$i) {
            $clients[] = $this->client('increment', $id, 3_000, '20');
        }

        for ($i = 0; $i < 20; ++$i) {
            $this->store()->increment($id, ['counter']);
        }

        foreach ($clients as $client) {
            self::assertSame(['done' => true], $client->result());
        }

        self::assertSame(80, $this->store()->get($id, ['counter']));
    }

    /**
     * A release is announced while the lock above is taken again at once: a
     * message on its channel stands for that, sent while it is still held.
     * The waiter looks at the locks above again in the same step as it takes
     * its own.
     */
    public function testLockTakesNothingWhileALockAboveIsHeldEvenAfterAWakeUp(): void
    {
        $id = self::id();
        $this->plantLock($id, [], 1_000);
        $publisher = $this->client('publish', $id, 3_000, $this->channel($id, []), '200');
        $store = $this->store(lockTtlMs: 3_000, lockWaitMs: 4_000);

        $elapsed = self::timed(function () use ($store, $id): void {
            $store->lock($id, ['a']);
            self::assertFalse($this->exists($this->lockKey($id, [])), 'taken only once the session lock was gone');
        });

        self::assertSame(['received' => 1], $publisher->result(), 'the waiter was woken while the session lock was held');
        self::assertGreaterThanOrEqual(0.9, $elapsed);
        $this->assertTokenIn($this->lockKey($id, ['a']));
    }

    public function testLockWaitsNoLongerThanItsWaitForALockAboveThatOutlivesIt(): void
    {
        $id = self::id();
        $this->plantLock($id, [], 5_000);
        $store = $this->store(lockTtlMs: 300, lockWaitMs: 1_000);
        $failure = null;

        $elapsed = self::timed(static function () use ($store, $id, &$failure): void {
            try {
                $store->lock($id, ['a']);
            } catch (StoreException $e) {
                $failure = $e;
            }
        });

        self::assertInstanceOf(StoreException::class, $failure, 'its own lock lifetime does not end the wait');
        self::assertGreaterThanOrEqual(0.95, $elapsed);
        self::assertLessThan(3.0, $elapsed);
        self::assertFalse($this->exists($this->lockKey($id, ['a'])));
    }

    public function testLockOnAnEndedIdTakesNothingAndDoesNotWait(): void
    {
        $id = self::id();
        $this->plantMark($id);
        $this->plantLock($id, [], 5_000);
        $this->plantLock($id, ['a'], 5_000);
        $store = $this->store(lockWaitMs: 4_000);

        $elapsed = self::timed(static fn () => $store->lock($id, ['b']));

        self::assertLessThan(0.5, $elapsed);
        self::assertFalse($this->exists($this->lockKey($id, ['b'])));
        self::assertFalse($store->set($id, ['b'], 1), 'the write after it is dropped');
        self::assertFalse($this->exists($this->documentKey($id)));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function lockedOrNot(): iterable
    {
        yield 'free' => [false];
        yield 'held by another' => [true];
    }

    /**
     * Taking and looking at the locks above are one function call; a free
     * lock costs one round trip.
     */
    #[DataProvider('lockedOrNot')]
    public function testLockIsOneCallOfTheLockFunction(bool $held): void
    {
        $id = self::id();
        $spy = Connection::connect(new SpyRedis());

        if ($held) {
            $this->plantLock($id, ['a'], 200);
        }

        $this->store(redis: $spy, lockWaitMs: 2_000, subscriber: false)->lock($id, ['a', 'b']);

        $calls = $spy->functionCalls();
        self::assertCount($held ? 2 : 1, $calls);

        foreach ($calls as [$function, $keys]) {
            self::assertSame(RedisJsonSessionStore::libraryName().'_lock', $function);
            self::assertSame([$this->documentKey($id), $this->markKey($id), $this->lockKey($id, []), $this->lockKey($id, ['a']), $this->lockKey($id, ['a', 'b'])], $keys);
        }

        // besides, a polling waiter only looks at the lock
        foreach ($spy->commands as $command) {
            self::assertContains($command[0] ?? null, ['FCALL', 'EXISTS']);
        }
    }

    public function testALockWhoseLifetimeRanOutIsNoLongerHeld(): void
    {
        $id = self::id();
        $first = $this->store(lockTtlMs: 200, lockWaitMs: 500, subscriber: false);
        $first->lock($id, ['v']);
        usleep(300_000);
        $this->store(lockTtlMs: 5_000)->lock($id, ['v']);
        $failure = null;

        try {
            $first->lock($id, ['v']);
        } catch (StoreException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(StoreException::class, $failure, 'the other holder has it now');
    }

    public function testALockWhoseLifetimeRanOutIsNotGivenBack(): void
    {
        $id = self::id();
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy, lockTtlMs: 200, subscriber: false);
        $store->lock($id, ['v']);
        $store->lock($id, ['w']);
        usleep(300_000);
        $spy->commands = [];

        $store->releaseAll();

        self::assertSame([], $spy->commands, 'nothing to give back');
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function writesUnderARunOutLock(): iterable
    {
        yield 'on the path' => [['x']];
        yield 'below it' => [['x', 'y']];
    }

    /**
     * The write is sent with the token of the lock, whose lifetime ran out
     * meanwhile, and refused: the value may have changed since it was read
     * under the lock.
     *
     * @param list<string> $path
     */
    #[DataProvider('writesUnderARunOutLock')]
    public function testAWriteUnderALockWhoseLifetimeRanOutIsRefused(array $path): void
    {
        $id = self::id();
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy, lockTtlMs: 200, subscriber: false);
        $store->set($id, ['x'], ['y' => 'before']);
        $store->lock($id, ['x']);
        $token = $this->redis->get($this->lockKey($id, ['x']));
        self::assertIsString($token);
        usleep(300_000);
        $spy->commands = [];

        try {
            $store->set($id, $path, 'after');
            self::fail('written under a lock that ran out');
        } catch (LockException $e) {
            self::assertStringContainsString('The lock on ["x"] ran out before the write to '.json_encode($path), $e->getMessage());
        }

        self::assertSame(['y' => 'before'], $this->stored($id, 'x'), 'nothing was written');
        [[, , $arguments]] = $spy->functionCalls();
        // one token per lock of the scope, after the flag of a seen document:
        // the session's, then each level down
        self::assertSame(['', $token], \array_slice($arguments, 5, 2), 'the token was sent');
        self::assertTrue($store->set($id, $path, 'after'), 'the lock is no longer the store\'s, and nothing holds the write up');
    }

    public function testAWriteUnderALockAnotherHolderTookAfterItRanOutIsRefused(): void
    {
        $id = self::id();
        $store = $this->store(lockTtlMs: 200);
        $store->set($id, ['x'], 'before');
        $store->lock($id, ['x']);
        usleep(300_000);
        $this->store()->lock($id, ['x']);

        $failure = null;
        $elapsed = self::timed(static function () use ($store, $id, &$failure): void {
            try {
                $store->set($id, ['x'], 'after');
            } catch (LockException $e) {
                $failure = $e;
            }
        });

        self::assertInstanceOf(LockException::class, $failure);
        self::assertLessThan(0.5, $elapsed, 'refused at once, not after a wait');
        self::assertSame('before', $this->stored($id, 'x'));
    }

    /**
     * Kept until given back, so a write under one is refused; giving every
     * lock back forgets them, without a call for those that ran out.
     */
    public function testTheLocksWhoseLifetimeRanOutAreForgottenWhenGivenBack(): void
    {
        $id = self::id();
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy, lockTtlMs: 100, subscriber: false);

        for ($i = 0; $i < 50; ++$i) {
            $store->lock($id, ['p'.$i]);
        }

        usleep(200_000);
        $store->lock($id, ['last']);
        $held = new \ReflectionProperty($store, 'held');
        self::assertIsArray($held->getValue($store));
        self::assertCount(51, $held->getValue($store));
        $spy->commands = [];

        $store->releaseAll();

        self::assertSame([], $held->getValue($store));
        self::assertCount(1, $spy->functionCalls(), 'the live one given back');
    }

    /**
     * Every deadline is a reading of the monotonic clock, which a change of
     * the system time does not move.
     */
    public function testNoDeadlineReadsTheWallClock(): void
    {
        $files = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2).'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);

            if ('php' !== $file->getExtension()) {
                continue;
            }

            ++$files;
            $code = (string) file_get_contents($file->getPathname());
            self::assertDoesNotMatchRegularExpression('/\bmicrotime\s*\(|\bgettimeofday\s*\(/', $code, $file->getFilename());
        }

        self::assertGreaterThan(10, $files);
        self::assertGreaterThanOrEqual(5, substr_count((string) file_get_contents(\dirname(__DIR__, 2).'/src/Store/RedisJsonSessionStore.php'), 'hrtime(true)'));
    }

    /**
     * A channel reaches every client of the server, every database and
     * every node of a cluster: it names neither the session nor the path,
     * only the store's prefix, which an ACL rule names.
     */
    public function testALockChannelNamesNeitherTheSessionNorThePath(): void
    {
        $id = self::id();
        $hello = 'rs-test-hello:'.bin2hex(random_bytes(6));
        $stop = 'rs-test-stop:'.bin2hex(random_bytes(6));
        $listener = $this->client('psubscribe', $id, 3_000, $hello, $stop, '15000');
        $deadline = hrtime(true) + 10_000_000_000;

        while (!$this->exists($this->signalKey('listening', $id)) && hrtime(true) < $deadline) {
            $this->redis->publish($hello, '1');
            usleep(20_000);
        }

        self::assertTrue($this->exists($this->signalKey('listening', $id)), 'the listener hears every channel');
        $segments = ['basket-'.bin2hex(random_bytes(4)), 'item-'.bin2hex(random_bytes(4))];
        $store = $this->store();
        $store->lock($id, []);
        $store->release($id, []);
        $store->lock($id, $segments);
        $store->set($id, $segments, 1);
        $store->lock($id, [$segments[0]]);
        $store->releaseAll();
        $this->redis->publish($stop, '1');

        $heard = $listener->result()['heard'] ?? null;
        self::assertIsArray($heard);

        foreach ([[], $segments, [$segments[0]]] as $path) {
            self::assertContains($this->channel($id, $path), $heard, 'the release of '.json_encode($path).' was announced');
        }

        foreach ($heard as $channel) {
            self::assertIsString($channel);
            self::assertStringStartsWith(RedisJsonSessionStore::CHANNEL_PREFIX.$this->prefix.':', $channel);
            $hash = substr($channel, \strlen(RedisJsonSessionStore::CHANNEL_PREFIX.$this->prefix.':'));
            self::assertMatchesRegularExpression('/^[0-9a-f]{40}\z/', $hash);

            foreach ([$id, ...$segments] as $secret) {
                self::assertStringNotContainsString($secret, $channel);
            }
        }
    }

    /**
     * The lock is held by a token the store made, not by the planted one.
     */
    private function assertTokenIn(string $lockKey): void
    {
        $token = $this->redis->get($lockKey);

        self::assertIsString($token);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
    }
}
