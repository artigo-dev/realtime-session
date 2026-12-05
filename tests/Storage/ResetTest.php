<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Storage;

use Artigo\Session\RealtimeSession;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\FailingStore;
use Artigo\Session\Tests\SessionTestCase;
use Artigo\Session\Tests\Store\SpyRedis;
use Artigo\Session\Tests\TestLogger;

/**
 * The reset between two requests of a worker when the store fails at it: it
 * throws nothing, logs the failure once without an id, and forgets the
 * request all the same, so the next request starts clean; a lock that could
 * not be given back expires by itself.
 */
final class ResetTest extends SessionTestCase
{
    private const FAILED = 'The session store could not give back its locks at the reset; they expire by themselves: ';

    public function testAResetWhoseStoreFailsThrowsNothingAndForgetsTheRequest(): void
    {
        $id = $this->liveId();
        $logger = new TestLogger();
        $storage = $this->storage(new FailingStore($this->store()), logger: $logger);
        $session = new RealtimeSession($storage);
        $session->setId($id);
        $session->start();

        try {
            $session->migrate(true, 60);
            self::fail('the id change went through');
        } catch (StoreException) {
        }

        self::assertTrue($storage->isReadOnly());
        self::assertSame(60, $storage->getCookieLifetime());
        self::assertSame([], $logger->records);

        try {
            $storage->reset();
        } catch (\Throwable $e) {
            self::fail('the reset threw: '.$e->getMessage());
        }

        self::assertSame('', $storage->getId());
        self::assertFalse($storage->isStarted());
        self::assertFalse($storage->isReadOnly());
        self::assertNull($storage->getCookieLifetime());
        self::assertNull($storage->getSavedStatus());
        self::assertFalse($storage->wasEndedElsewhere());
        self::assertSame([self::FAILED.'The connection was lost.'], $logger->messages('warning'));
        self::assertStringNotContainsString($id, json_encode($logger->records, \JSON_THROW_ON_ERROR));

        // the next request of the worker takes its own id
        $storage->setId($id);
        self::assertSame($id, $storage->getId());
    }

    /**
     * What the storage knew of a read-only request is gone after the reset:
     * every field of the request is as a new storage has it.
     */
    public function testAResetLeavesTheStorageAsANewOne(): void
    {
        $id = $this->liveId();
        $storage = $this->storage(new FailingStore($this->store()), logger: new TestLogger());
        $session = new RealtimeSession($storage);
        $session->setId($id);
        $session->start();

        try {
            $session->migrate(true, 60);
            self::fail('the id change went through');
        } catch (StoreException) {
        }

        $session->set('note', 'refused');
        self::assertTrue($storage->isReadOnly());

        $storage->reset();

        $new = $this->storage(new FailingStore($this->store()));

        foreach ((new \ReflectionClass($storage))->getProperties() as $property) {
            // what the storage was made with, and the bags registered once
            if (\in_array($property->getName(), ['store', 'name', 'logger', 'metadataBag', 'bags', 'claimed'], true)) {
                continue;
            }

            self::assertSame($property->getValue($new), $property->getValue($storage), $property->getName());
        }
    }

    /**
     * The release of a lock goes unanswered at the reset: the lock stays on
     * the server until its lifetime runs out, and the storage serves the
     * next request.
     */
    public function testALockTheResetCouldNotGiveBackIsLeftToExpire(): void
    {
        $id = $this->liveId(['counter' => 1, 'note' => 'kept']);
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $storage = $this->storage(new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 3_000), logger: $logger);
        $session = new RealtimeSession($storage);
        $session->setId($id);
        $session->set('counter', 2);
        $session->save();
        self::assertNotNull($storage->getSavedStatus());
        $session->getLocked('counter');
        $lock = $this->documentKey($id).':lock:["_sf2_attributes","counter"]';
        self::assertTrue($this->exists($lock));
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = array_values($arguments)[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_release')) {
                throw new \RedisException('read error on connection');
            }
        };

        try {
            $storage->reset();
        } catch (\Throwable $e) {
            self::fail('the reset threw: '.$e->getMessage());
        }

        $spy->before = null;
        self::assertSame('', $storage->getId());
        self::assertFalse($storage->isStarted());
        self::assertNull($storage->getSavedStatus());
        $warnings = $logger->messages('warning');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith(self::FAILED, $warnings[0]);
        self::assertStringNotContainsString($id, json_encode($logger->records, \JSON_THROW_ON_ERROR));
        self::assertGreaterThan(0, $this->redis->pttl($lock), 'the lock expires by itself');

        // the next request of the worker, on a value the lock does not hold
        $storage->setId($id);
        self::assertSame('kept', $session->get('note'));
    }
}
