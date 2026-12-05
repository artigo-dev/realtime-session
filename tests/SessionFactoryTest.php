<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\Attribute\RealtimeAttributeBag;
use Artigo\Session\RealtimeSessionFactory;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * Symfony's SessionFactoryTest, on RealtimeSessionFactory; the cases after the
 * first are this package's own.
 */
final class SessionFactoryTest extends SessionTestCase
{
    public function testCreateSessionWithAttributeBagFactory(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $storageFactory = new RealtimeSessionStorageFactory($this->store());
        $bags = [];
        $factory = new RealtimeSessionFactory($requestStack, $storageFactory, null, static function (RealtimeSessionStorage $storage) use (&$bags): RealtimeAttributeBag {
            return $bags[] = new RealtimeAttributeBag($storage, '_app_attributes');
        });

        $session1 = $factory->createSession();
        $session2 = $factory->createSession();

        self::assertCount(2, $bags);
        self::assertSame($bags[0], $session1->getBag('attributes'));
        self::assertSame($bags[1], $session2->getBag('attributes'));
    }

    public function testEachSessionHasAStorageOfItsOwn(): void
    {
        $factory = new RealtimeSessionFactory(new RequestStack(), new RealtimeSessionStorageFactory($this->store(), 'APPSESSID'));

        $first = $factory->createSession();
        $second = $factory->createSession();

        self::assertNotSame($first->getStorage(), $second->getStorage());
        self::assertSame('APPSESSID', $first->getName());

        $first->set('a', 1);
        self::assertNull($second->get('a'));
        self::assertNotSame($first->getId(), $second->getId());
    }

    public function testGivenAClosureEachStorageGetsAStoreOfItsOwn(): void
    {
        $made = 0;
        $factory = new RealtimeSessionStorageFactory(function () use (&$made) {
            ++$made;

            return $this->store();
        });

        $first = $factory->createStorage(null);
        $second = $factory->createStorage(null);

        self::assertSame(2, $made);
        self::assertNotSame($first->getStore(), $second->getStore());
    }

    public function testAClosureThatMakesNoStoreIsRefused(): void
    {
        $factory = new RealtimeSessionStorageFactory(static fn (): \stdClass => new \stdClass());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The store closure must return a "Artigo\Session\Store\SessionStoreInterface", "stdClass" given.');

        $factory->createStorage(null);
    }

    public function testTheStorageFactoryGivesTheCookieLifetime(): void
    {
        $storage = new RealtimeSessionStorageFactory($this->store(), cookieLifetime: 600)->createStorage(null);
        $storage->start();

        self::assertSame(600, $storage->getMetadataBag()->getLifetime());
        self::assertSame(0, new RealtimeSessionStorageFactory($this->store())->createStorage(null)->getMetadataBag()->getLifetime());
    }

    public function testTheUsageReporterIsCalledOnUse(): void
    {
        $calls = 0;
        $factory = new RealtimeSessionFactory(new RequestStack(), new RealtimeSessionStorageFactory($this->store()), static function () use (&$calls): void {
            ++$calls;
        });

        $session = $factory->createSession();
        self::assertSame(0, $calls);

        $session->get('a');
        self::assertGreaterThan(0, $calls);
    }

    public function testAnotherStorageIsRefused(): void
    {
        $factory = new RealtimeSessionFactory(new RequestStack(), new class implements SessionStorageFactoryInterface {
            public function createStorage(?Request $request): SessionStorageInterface
            {
                return new MockArraySessionStorage();
            }
        });

        $this->expectException(\LogicException::class);
        $factory->createSession();
    }
}
