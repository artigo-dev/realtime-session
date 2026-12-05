<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Flash;

use Artigo\Session\Flash\RealtimeFlashBag;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\Note;
use Artigo\Session\Tests\RecordingStore;
use Artigo\Session\Tests\SessionTestCase;
use Artigo\Session\Tests\Store\SpyRedis;

/**
 * Symfony's FlashBagTest on RealtimeFlashBag. The message its setUp() hands to
 * initialize() is written to the store instead.
 */
final class FlashBagTest extends SessionTestCase
{
    /**
     * @var array<string, list<string>>
     */
    private array $array = [];

    private RealtimeFlashBag $bag;

    private RealtimeSessionStorage $sessionStorage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessionStorage = $this->storage();
        $this->bag = new RealtimeFlashBag($this->sessionStorage);
        $this->array = ['notice' => ['A previous flash message']];
        $this->bag->setAll($this->array);
    }

    public function testInitialize(): void
    {
        $bag = new RealtimeFlashBag($this->sessionStorage);
        $array = ['should' => ['change']];
        $bag->initialize($array);

        // the bag reads the store, not the array
        self::assertEquals($this->array, $bag->peekAll());
    }

    public function testGetStorageKey(): void
    {
        self::assertEquals('_symfony_flashes', $this->bag->getStorageKey());
        $attributeBag = new RealtimeFlashBag($this->sessionStorage, 'test');
        self::assertEquals('test', $attributeBag->getStorageKey());
    }

    public function testGetSetName(): void
    {
        self::assertEquals('flashes', $this->bag->getName());
        $this->bag->setName('foo');
        self::assertEquals('foo', $this->bag->getName());
    }

    public function testPeek(): void
    {
        self::assertEquals([], $this->bag->peek('non_existing'));
        self::assertEquals(['default'], $this->bag->peek('not_existing', ['default']));
        self::assertEquals(['A previous flash message'], $this->bag->peek('notice'));
        self::assertEquals(['A previous flash message'], $this->bag->peek('notice'));
    }

    public function testAdd(): void
    {
        $tab = ['bar' => 'baz'];
        $this->bag->add('string_message', 'lorem');
        $this->bag->add('object_message', new Note());
        $this->bag->add('array_message', $tab);

        self::assertEquals(['lorem'], $this->bag->get('string_message'));
        self::assertEquals([new Note()], $this->bag->get('object_message'));
        self::assertEquals([$tab], $this->bag->get('array_message'));
    }

    public function testGet(): void
    {
        self::assertEquals([], $this->bag->get('non_existing'));
        self::assertEquals(['default'], $this->bag->get('not_existing', ['default']));
        self::assertEquals(['A previous flash message'], $this->bag->get('notice'));
        self::assertEquals([], $this->bag->get('notice'));
    }

    public function testAll(): void
    {
        $this->bag->set('notice', 'Foo');
        $this->bag->set('error', 'Bar');
        self::assertEquals([
            'notice' => ['Foo'],
            'error' => ['Bar'], ], $this->bag->all()
        );

        self::assertEquals([], $this->bag->all());
    }

    public function testSet(): void
    {
        $this->bag->set('notice', 'Foo');
        $this->bag->set('notice', 'Bar');
        self::assertEquals(['Bar'], $this->bag->peek('notice'));
    }

    public function testHas(): void
    {
        self::assertFalse($this->bag->has('nothing'));
        self::assertTrue($this->bag->has('notice'));
    }

    public function testKeys(): void
    {
        self::assertEquals(['notice'], $this->bag->keys());
    }

    public function testSetAll(): void
    {
        $this->bag->add('one_flash', 'Foo');
        $this->bag->add('another_flash', 'Bar');
        self::assertTrue($this->bag->has('one_flash'));
        self::assertTrue($this->bag->has('another_flash'));
        $this->bag->setAll(['unique_flash' => 'FooBar']);
        self::assertFalse($this->bag->has('one_flash'));
        self::assertFalse($this->bag->has('another_flash'));
        self::assertSame(['unique_flash' => 'FooBar'], $this->bag->all());
        self::assertSame([], $this->bag->all());
    }

    public function testPeekAll(): void
    {
        $this->bag->set('notice', 'Foo');
        $this->bag->set('error', 'Bar');
        self::assertEquals([
            'notice' => ['Foo'],
            'error' => ['Bar'],
        ], $this->bag->peekAll()
        );
        self::assertTrue($this->bag->has('notice'));
        self::assertTrue($this->bag->has('error'));
        self::assertEquals([
            'notice' => ['Foo'],
            'error' => ['Bar'],
        ], $this->bag->peekAll()
        );
    }

    public function testAddAppendsInTheStore(): void
    {
        $id = $this->sessionStorage->getId();
        $store = new RecordingStore($this->store());
        $storage = $this->storage($store);
        $storage->setId($id);
        $bag = new RealtimeFlashBag($storage);
        $storage->start();
        $store->drain();

        $bag->add('notice', 'second');
        self::assertSame(['append'], $store->drain());

        // what another request added in between is kept
        $other = new RealtimeFlashBag($this->sessionStorageOn($id));
        $other->add('notice', 'third');

        self::assertSame(['A previous flash message', 'second', 'third'], $bag->get('notice'));
        self::assertSame(['take'], $store->drain());
        self::assertSame([], $other->peek('notice'));
    }

    public function testSetAllWritesNothingWhileAnotherRequestHoldsTheBag(): void
    {
        $id = $this->sessionStorage->getId();
        // as another request's setAll() holds it
        $other = $this->store();
        $other->lock($id, ['_symfony_flashes']);
        $storage = $this->storage($this->store(lockTtlMs: 100));
        $storage->setId($id);
        $bag = new RealtimeFlashBag($storage);

        try {
            $bag->setAll(['error' => ['Bar']]);
            self::fail('setAll() wrote while another request held the bag');
        } catch (StoreException) {
        }

        self::assertSame($this->array, $this->document($id)['_symfony_flashes'] ?? null);
    }

    /**
     * The bag stays locked from the removal to the last write: another
     * request's setAll() in between is refused, and the bag holds what the
     * first one wrote and nothing else.
     */
    public function testASetAllBetweenTheStepsOfAnotherIsRefused(): void
    {
        $id = $this->sessionStorage->getId();
        $store = new RecordingStore($this->store());
        $storage = $this->storage($store);
        $storage->setId($id);
        $bag = new RealtimeFlashBag($storage);
        $refused = [];
        $store->after = function (string $call) use ($id, &$refused): void {
            $other = $this->storage($this->store(lockTtlMs: 100));
            $other->setId($id);

            try {
                (new RealtimeFlashBag($other))->setAll(['other' => [$call]]);
            } catch (LockException) {
                $refused[] = $call;
            }
        };

        $bag->setAll(['notice' => ['first'], 'error' => ['second']]);

        self::assertSame(['remove', 'set', 'set'], $refused);
        self::assertSame(['notice' => ['first'], 'error' => ['second']], $this->document($id)['_symfony_flashes'] ?? null);
    }

    /**
     * The store fails at the removal of a setAll() and at giving the bag's
     * lock back after it: the removal's failure is the one thrown, the
     * messages stay, and the lock is left to expire.
     */
    public function testASetAllWhoseRemovalAndReleaseFailThrowsTheRemovalsFailure(): void
    {
        $id = $this->sessionStorage->getId();
        $spy = Connection::connect(new SpyRedis());
        $storage = $this->storage(new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 3_000));
        $storage->setId($id);
        $bag = new RealtimeFlashBag($storage);
        $storage->start();
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = array_values($arguments)[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && (str_ends_with($function, '_remove') || str_ends_with($function, '_release'))) {
                throw new \RedisException('read error on connection');
            }
        };

        try {
            $bag->setAll(['error' => ['Bar']]);
            self::fail('setAll() went through');
        } catch (StoreException $e) {
            self::assertStringContainsString('_remove"', $e->getMessage(), 'the first failure is the one thrown');
        } finally {
            $spy->before = null;
        }

        self::assertSame($this->array, $this->document($id)['_symfony_flashes'] ?? null);
        self::assertGreaterThan(0, $this->redis->pttl($this->documentKey($id).':lock:["_symfony_flashes"]'), 'the lock expires by itself');
    }

    private function sessionStorageOn(string $id): RealtimeSessionStorage
    {
        $storage = $this->storage();
        $storage->setId($id);

        return $storage;
    }
}
