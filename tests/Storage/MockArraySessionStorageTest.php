<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Storage;

use Artigo\Session\Attribute\RealtimeAttributeBag;
use Artigo\Session\Flash\RealtimeFlashBag;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Tests\SessionTestCase;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;

/**
 * Symfony's MockArraySessionStorageTest, the storage contract, on
 * RealtimeSessionStorage. setSessionData() has no counterpart: the data is
 * written to the store under an id first, and handed in by setId().
 */
final class MockArraySessionStorageTest extends SessionTestCase
{
    private RealtimeSessionStorage $storage;

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();

        $seed = $this->storage();
        $seed->setId('');
        $seedAttributes = new RealtimeAttributeBag($seed);
        $seedFlashes = new RealtimeFlashBag($seed);
        $seed->registerBag($seedFlashes);
        $seed->registerBag($seedAttributes);
        $seedAttributes->set('foo', 'bar');
        $seedFlashes->set('notice', 'hello');
        $seed->save();
        $this->id = $seed->getId();

        $this->storage = $this->storage();
        $this->storage->registerBag(new RealtimeFlashBag($this->storage));
        $this->storage->registerBag(new RealtimeAttributeBag($this->storage));
    }

    public function testStart(): void
    {
        self::assertEquals('', $this->storage->getId());
        $this->storage->start();
        $id = $this->storage->getId();
        self::assertNotEquals('', $id);
        $this->storage->start();
        self::assertEquals($id, $this->storage->getId());
    }

    public function testRegenerate(): void
    {
        $this->storage->setId($this->id);
        $this->storage->start();
        $id = $this->storage->getId();
        $this->storage->regenerate();
        self::assertNotEquals($id, $this->storage->getId());
        self::assertEquals(['foo' => 'bar'], $this->attributes()->all());
        self::assertEquals(['notice' => ['hello']], $this->flashes()->peekAll());

        $id = $this->storage->getId();
        $this->storage->regenerate(true);
        self::assertNotEquals($id, $this->storage->getId());
        self::assertEquals(['foo' => 'bar'], $this->attributes()->all());
        self::assertEquals(['notice' => ['hello']], $this->flashes()->peekAll());
    }

    public function testGetId(): void
    {
        self::assertEquals('', $this->storage->getId());
        $this->storage->start();
        self::assertNotEquals('', $this->storage->getId());
    }

    public function testClearClearsBags(): void
    {
        $this->storage->setId($this->id);
        $this->storage->clear();

        self::assertSame([], $this->attributes()->all());
        self::assertSame([], $this->flashes()->peekAll());
    }

    public function testClearStartsSession(): void
    {
        $this->storage->clear();

        self::assertTrue($this->storage->isStarted());
    }

    public function testClearWithNoBagsStartsSession(): void
    {
        $storage = $this->storage();

        $storage->clear();

        self::assertTrue($storage->isStarted());
    }

    public function testUnstartedSave(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->storage->save();
    }

    public function testSaveTwice(): void
    {
        $this->storage->start();
        $this->storage->save();

        $this->expectException(\RuntimeException::class);
        $this->storage->save();
    }

    public function testUseAfterSaveStartsAgain(): void
    {
        $this->storage->setId($this->id);
        $this->storage->start();
        $this->storage->save();

        self::assertEquals(['foo' => 'bar'], $this->attributes()->all());
        self::assertTrue($this->storage->isStarted());
    }

    private function attributes(): AttributeBagInterface
    {
        $bag = $this->storage->getBag('attributes');
        self::assertInstanceOf(AttributeBagInterface::class, $bag);

        return $bag;
    }

    private function flashes(): FlashBagInterface
    {
        $bag = $this->storage->getBag('flashes');
        self::assertInstanceOf(FlashBagInterface::class, $bag);

        return $bag;
    }
}
