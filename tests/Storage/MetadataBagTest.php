<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Storage;

use Artigo\Session\Storage\RealtimeMetadataBag;
use Artigo\Session\Tests\SessionTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

/**
 * Symfony's MetadataBagTest, the cases that apply to RealtimeMetadataBag, and
 * the metadata as the storage hands it over from the store.
 *
 * Left out: testInitialize, testSkipLastUsedUpdate, testDoesNotSkipLastUsedUpdate
 * and testClock, which stamp times into the array the bag was given and keep
 * them there; this bag writes no key of its own, the store stamps the times.
 * The stampNew() part of testClock is replaced: an id change keeps the
 * store's creation time.
 */
final class MetadataBagTest extends SessionTestCase
{
    private RealtimeMetadataBag $bag;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bag = new RealtimeMetadataBag();
        $array = [MetadataBag::CREATED => 1234567, MetadataBag::UPDATED => 12345678, MetadataBag::LIFETIME => 0];
        $this->bag->initialize($array);
    }

    public function testGetSetName(): void
    {
        self::assertEquals('__metadata', $this->bag->getName());
        $this->bag->setName('foo');
        self::assertEquals('foo', $this->bag->getName());
    }

    public function testGetStorageKey(): void
    {
        self::assertEquals('_sf2_meta', $this->bag->getStorageKey());
    }

    public function testGetLifetime(): void
    {
        // the lifetime comes from the configuration, never from the array
        $bag = new RealtimeMetadataBag('_sf2_meta', 1000);
        $array = [MetadataBag::CREATED => 1234567, MetadataBag::UPDATED => 12345678, MetadataBag::LIFETIME => 5];
        $bag->initialize($array);
        self::assertEquals(1000, $bag->getLifetime());
    }

    public function testGetCreated(): void
    {
        self::assertEquals(1234567, $this->bag->getCreated());
    }

    public function testGetLastUsed(): void
    {
        self::assertLessThanOrEqual(time(), $this->bag->getLastUsed());
        self::assertEquals(12345678, $this->bag->getLastUsed());
    }

    public function testClear(): void
    {
        $this->bag->clear();

        // the clear method has no side effects, we just want to ensure it doesn't trigger any exceptions
        $this->addToAssertionCount(1);
    }

    public function testLifetimeIsInt(): void
    {
        $sessionMetadata = [];

        $bag = new RealtimeMetadataBag();
        $bag->initialize($sessionMetadata);

        // the int type is the signature's; without a configured lifetime it is 0
        self::assertSame(0, $bag->getLifetime());
    }

    public function testCookieLifetimeFromConstructor(): void
    {
        $bag = new RealtimeMetadataBag('_sf2_meta', 60);
        $sessionMetadata = [];
        $bag->initialize($sessionMetadata);

        self::assertSame(60, $bag->getLifetime());
    }

    public function testNoPhpSettingIsRead(): void
    {
        $previous = ini_set('session.cookie_lifetime', '4321');

        try {
            self::assertSame('4321', \ini_get('session.cookie_lifetime'));
            $bag = new RealtimeMetadataBag();
            $sessionMetadata = [];
            $bag->initialize($sessionMetadata);
            $bag->stampNew();

            self::assertSame(0, $bag->getLifetime());
        } finally {
            if (false !== $previous) {
                ini_set('session.cookie_lifetime', $previous);
            }
        }
    }

    public function testStampNewTakesTheLifetimeOnly(): void
    {
        $this->bag->stampNew(300);

        self::assertSame(300, $this->bag->getLifetime());
        self::assertSame(1234567, $this->bag->getCreated());
        self::assertSame(12345678, $this->bag->getLastUsed());

        $this->bag->stampNew();
        self::assertSame(0, $this->bag->getLifetime());
    }

    public function testTheArrayIsNotWritten(): void
    {
        $bag = new RealtimeMetadataBag();
        $sessionMetadata = [];
        $bag->initialize($sessionMetadata);
        $bag->stampNew(10);

        self::assertSame([], $sessionMetadata);
    }

    public function testTimesComeFromTheStore(): void
    {
        $id = $this->liveId();
        $this->redis->rawCommand('JSON.SET', $this->documentKey($id), '$._meta', '{"c":1000,"u":2000}');

        $storage = $this->storage();
        $storage->setId($id);
        $storage->start();

        self::assertSame(1000, $storage->getMetadataBag()->getCreated());
        self::assertSame(2000, $storage->getMetadataBag()->getLastUsed());

        // a start after save() keeps the times of the first one
        $storage->save();
        $storage->start();
        self::assertSame(2000, $storage->getMetadataBag()->getLastUsed());

        // an id change keeps the store's creation time
        $storage->regenerate(true, 600);
        self::assertSame(1000, $storage->getMetadataBag()->getCreated());
        self::assertSame(600, $storage->getMetadataBag()->getLifetime());
    }

    public function testANewSessionIsCreatedNow(): void
    {
        $before = time();
        $storage = $this->storage();
        $storage->start();

        self::assertGreaterThanOrEqual($before, $storage->getMetadataBag()->getCreated());
        self::assertSame($storage->getMetadataBag()->getCreated(), $storage->getMetadataBag()->getLastUsed());
        self::assertNull($this->document($storage->getId()), 'starting creates nothing');
    }
}
