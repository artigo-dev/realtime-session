<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\RealtimeSession;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\PathConflictException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Store\SpyRedis;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What RealtimeSession adds to Symfony's Session: values below an attribute
 * by path, changes in one step, locks, and isEnded(). Each counts as use.
 */
final class RealtimeSessionTest extends SessionTestCase
{
    /**
     * @param \Closure(RealtimeSession): mixed $operation
     */
    #[DataProvider('operations')]
    public function testEachOperationCountsAsUse(\Closure $operation): void
    {
        $reported = 0;
        $storage = $this->storage();
        $storage->setId($this->liveId(['counter' => 1]));
        $session = new RealtimeSession($storage, usageReporter: static function () use (&$reported): void {
            ++$reported;
        });
        $session->start();
        $usageIndex = $session->getUsageIndex();
        $reportedBefore = $reported;

        $operation($session);

        self::assertGreaterThan($usageIndex, $session->getUsageIndex());
        self::assertGreaterThan($reportedBefore, $reported);
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeSession): mixed}>
     */
    public static function operations(): iterable
    {
        yield 'update' => [static fn (RealtimeSession $session): mixed => $session->update('counter', static fn (mixed $counter): int => 2)];
        yield 'increment' => [static fn (RealtimeSession $session): int|float|null => $session->increment('counter')];
        yield 'append' => [static fn (RealtimeSession $session) => $session->append('seen', 'page')];
        yield 'getLocked' => [static fn (RealtimeSession $session): mixed => $session->getLocked('counter')];
        yield 'release' => [static fn (RealtimeSession $session) => $session->release('counter')];
        yield 'isEnded' => [static fn (RealtimeSession $session): bool => $session->isEnded()];
        yield 'isEmpty' => [static fn (RealtimeSession $session): bool => $session->isEmpty()];
        yield 'get' => [static fn (RealtimeSession $session): mixed => $session->get('counter')];
    }

    public function testAskingForTheStorageOrTheIdIsNoUse(): void
    {
        $session = $this->session($this->liveId());
        $session->start();
        $usageIndex = $session->getUsageIndex();

        self::assertSame($session->getStorage()->getId(), $session->getId());
        self::assertSame('PHPSESSID', $session->getName());
        self::assertTrue($session->isStarted());

        self::assertSame($usageIndex, $session->getUsageIndex());
    }

    public function testPathsReachBelowAnAttribute(): void
    {
        $session = $this->session();

        self::assertSame(['x'], $session->update(['cart', 'items'], static fn (mixed $items): array => ['x']));
        self::assertSame(2, $session->increment(['stats', 'visits'], 2));
        self::assertSame(2.5, $session->increment(['stats', 'visits'], 0.5));

        foreach (['a', 'b', 'c'] as $page) {
            $session->append(['history'], $page, 2);
        }

        self::assertSame([
            'cart' => ['items' => ['x']],
            'stats' => ['visits' => 2.5],
            'history' => ['b', 'c'],
        ], $this->storedAttributes($session->getId()));
        self::assertSame(['visits' => 2.5], $session->get('stats'));
    }

    public function testAnEmptyPathIsRefused(): void
    {
        $session = $this->session();

        $this->expectException(\InvalidArgumentException::class);
        $session->update([], static fn (mixed $value): mixed => $value);
    }

    public function testUpdateGivesBackTheLockWhenTheChangeThrows(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $session = $this->session($id);

        try {
            $session->update('counter', static function (mixed $counter): never {
                throw new \DomainException('No change.');
            });
            self::fail('The exception of the change was not thrown.');
        } catch (\DomainException) {
        }

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","counter"]'));
        self::assertSame(1, $this->storedAttributes($id)['counter'] ?? null);
    }

    /**
     * The write after the change throws, as a value in the way of the path
     * makes it: the lock is given back all the same.
     */
    public function testUpdateGivesBackTheLockWhenTheWriteThrows(): void
    {
        $id = $this->liveId(['cart' => 'no map']);
        $session = $this->session($id);

        try {
            $session->update(['cart', 'items'], static fn (mixed $items): array => ['sku-1']);
            self::fail('written below a value in the way');
        } catch (PathConflictException) {
        }

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","cart","items"]'));
        self::assertSame('no map', $this->storedAttributes($id)['cart'] ?? null);
    }

    /**
     * A lock above the path, taken by getLocked() earlier, ran out before the
     * write of an update: the write is refused, and the update's own lock is
     * given back.
     */
    public function testUpdateGivesBackItsLockWhenALockAboveRanOut(): void
    {
        $id = $this->liveId(['cart' => ['items' => []]]);
        $session = $this->session($id, $this->store(lockTtlMs: 200));
        $session->getLocked('cart');
        usleep(300_000);

        try {
            $session->update(['cart', 'items'], static fn (mixed $items): array => ['sku-1']);
            self::fail('written under a lock that ran out');
        } catch (LockException $e) {
            self::assertStringStartsWith('The lock on ["_sf2_attributes","cart"] ran out', $e->getMessage());
        }

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","cart","items"]'));
        self::assertSame(['items' => []], $this->storedAttributes($id)['cart'] ?? null);
    }

    /**
     * When the lock cannot be given back either, the change's own exception
     * is the one thrown; the lock expires by itself.
     */
    public function testUpdateThrowsTheChangesExceptionWhenTheLockCannotBeGivenBack(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_release')) {
                throw new \RedisException('read error on connection');
            }
        };
        $session = $this->session($id, new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 3_000));

        try {
            $session->update('counter', static function (mixed $counter): never {
                throw new \DomainException('No change.');
            });
            self::fail('The exception of the change was not thrown.');
        } catch (\DomainException $e) {
            self::assertSame('No change.', $e->getMessage());
        }

        self::assertTrue($this->exists($this->documentKey($id).':lock:["_sf2_attributes","counter"]'), 'left to expire');
        self::assertSame(1, $this->storedAttributes($id)['counter'] ?? null);
    }

    public function testAWriteOfTheLockedValueGivesBackTheLock(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $session = $this->session($id);
        $lock = $this->documentKey($id).':lock:["_sf2_attributes","counter"]';

        self::assertSame(1, $session->getLocked('counter'));
        self::assertTrue($this->exists($lock));
        $session->set('counter', 2);
        self::assertFalse($this->exists($lock));

        self::assertSame(2, $session->getLocked('counter'));
        $session->release('counter');
        self::assertFalse($this->exists($lock));

        $session->getLocked(['nested', 'value']);
        $session->save();
        self::assertSame([], array_values(array_filter($this->keysOf($id), static fn (string $key): bool => str_contains($key, ':lock:'))), 'save() gives back every lock');
    }

    /**
     * The lock ran out while the change ran, and another request may have
     * written the value meanwhile: the change is refused, not written over
     * that request's.
     */
    public function testAnUpdateWhoseLockRanOutWritesNothing(): void
    {
        $id = $this->liveId(['credits' => 10]);
        $session = $this->session($id, $this->store(lockTtlMs: 200));
        $other = $this->session($id);

        try {
            $session->update('credits', static function (mixed $credits) use ($other): int {
                usleep(300_000);
                $other->set('credits', 110);

                return (\is_int($credits) ? $credits : 0) - 1;
            });
            self::fail('written under a lock that ran out');
        } catch (LockException $e) {
            self::assertSame('The lock on ["_sf2_attributes","credits"] ran out before the write to ["_sf2_attributes","credits"]; nothing was written.', $e->getMessage());
        }

        self::assertSame(110, $this->storedAttributes($id)['credits'] ?? null);
    }

    public function testASetAfterGetLockedWhoseLockRanOutWritesNothing(): void
    {
        $id = $this->liveId(['credits' => 10]);
        $session = $this->session($id, $this->store(lockTtlMs: 200));

        self::assertSame(10, $session->getLocked('credits'));
        usleep(300_000);
        $this->session($id)->set('credits', 110);

        try {
            $session->set('credits', 9);
            self::fail('written under a lock that ran out');
        } catch (LockException) {
        }

        // nor by the save
        $session->save();
        self::assertSame(110, $this->storedAttributes($id)['credits'] ?? null);
    }

    public function testALiveSessionIsNotEnded(): void
    {
        self::assertFalse($this->session($this->liveId())->isEnded());
        self::assertFalse($this->session()->isEnded());
    }
}
