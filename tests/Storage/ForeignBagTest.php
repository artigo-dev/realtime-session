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
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Tests\RecordingStore;
use Artigo\Session\Tests\SessionTestCase;
use Artigo\Session\Tests\TestLogger;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;

/**
 * A bag that is not this package's: its part is read once when the storage
 * starts, every such bag in one round trip, and written back whole by save()
 * when it changed.
 */
final class ForeignBagTest extends SessionTestCase
{
    public function testEveryForeignBagIsReadInOneRoundTripAtTheStart(): void
    {
        $id = $this->seeded();
        $store = new RecordingStore($this->store());
        [$storage, $app, $cart] = $this->open($id, $store);

        $storage->start();
        self::assertSame(['touch', 'getMany'], $store->drain());

        self::assertSame(1, $app->get('a'));
        self::assertSame(['item'], $cart->get('items'));
        self::assertSame([], $store->drain(), 'read from what the start loaded');
    }

    public function testAChangedForeignBagIsWrittenBackAtSave(): void
    {
        $id = $this->seeded();
        $store = new RecordingStore($this->store());
        [$storage, $app] = $this->open($id, $store);
        $storage->start();
        $store->drain();

        $app->set('b', 2);
        self::assertSame([], $store->drain(), 'nothing is written before save()');

        $storage->save();
        self::assertSame(['releaseAll', 'set', 'touch'], $store->drain());
        self::assertSame(['a' => 1, 'b' => 2], $this->document($id)['_app'] ?? null);

        // the next request reads it
        [$next, $nextApp] = $this->open($id);
        $next->start();
        self::assertSame(2, $nextApp->get('b'));
    }

    public function testAnUnchangedForeignBagIsNotWritten(): void
    {
        $id = $this->seeded();
        $store = new RecordingStore($this->store());
        [$storage, $app] = $this->open($id, $store);
        $storage->start();
        $app->get('a');
        $store->drain();

        $storage->save();

        self::assertSame(['releaseAll', 'touch'], $store->drain());
    }

    public function testAnEmptiedForeignBagIsRemoved(): void
    {
        $id = $this->seeded();
        $store = new RecordingStore($this->store());
        [$storage, $app] = $this->open($id, $store);
        $storage->start();
        $app->clear();
        $store->drain();

        $storage->save();

        self::assertSame(['releaseAll', 'remove', 'touch'], $store->drain());
        self::assertArrayNotHasKey('_app', $this->document($id) ?? []);
    }

    public function testAForeignBagAloneCreatesTheSession(): void
    {
        [$storage, $app] = $this->open('');
        $storage->start();
        $app->set('a', 1);

        $storage->save();

        self::assertSame(['a' => 1], $this->document($storage->getId())['_app'] ?? null);
        self::assertTrue($storage->getSavedStatus()?->isLive());
    }

    public function testAValueInAForeignBagMakesTheSessionNotEmpty(): void
    {
        [$storage, $app] = $this->open('');
        $storage->start();
        self::assertTrue($storage->holdsNothing());

        $app->set('a', 1);

        self::assertFalse($storage->holdsNothing(), 'before save()');
    }

    public function testAForeignBagOfAnIdEndedBeforeTheRequestIsWrittenToAFreshId(): void
    {
        $id = $this->seeded();
        $this->session($id)->invalidate();
        $logger = new TestLogger();
        [$storage, $app] = $this->open($id, logger: $logger);
        $storage->start();
        self::assertSame([], $app->all());

        $app->set('a', 2);
        $storage->save();

        self::assertNotSame($id, $storage->getId());
        self::assertSame(['a' => 2], $this->document($storage->getId())['_app'] ?? null);
        self::assertTrue($storage->getSavedStatus()?->isLive());
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
        self::assertSame([], $logger->messages('debug'));
    }

    public function testAForeignBagOfAnIdEndedWhileTheRequestRanIsNotWritten(): void
    {
        $id = $this->seeded();
        $logger = new TestLogger();
        [$storage, $app] = $this->open($id, logger: $logger);
        $storage->start();
        self::assertSame(1, $app->get('a'));
        $this->session($id)->invalidate();

        $app->set('a', 2);
        $storage->save();

        self::assertSame($id, $storage->getId(), 'a dropped write takes no fresh id');
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
        self::assertTrue($storage->getSavedStatus()?->isEnded());
        self::assertSame(['The session id is ended; the write-back was dropped.'], $logger->messages('debug'));
    }

    public function testAForeignBagIsEmptyOnceAFreshIdReplacesAnEndedOne(): void
    {
        $id = $this->seeded();
        [$storage, $app] = $this->open($id);
        $storage->start();
        self::assertSame(1, $app->get('a'));

        // a login in another request moves the session meanwhile
        $other = $this->session($id);
        $other->migrate(true);
        $other->save();

        $storage->regenerate(true);

        self::assertNotSame($id, $storage->getId());
        self::assertSame([], $app->all());
        self::assertTrue($storage->holdsNothing());
    }

    public function testAForeignBagIsWrittenWholeSoTheLastSaveWins(): void
    {
        // what makes such a bag not safe for requests at the same time
        $id = $this->seeded();
        [$first, $firstApp] = $this->open($id);
        [$second, $secondApp] = $this->open($id);
        $first->start();
        $second->start();

        $firstApp->set('x', 'first');
        $secondApp->set('y', 'second');
        $first->save();
        $second->save();

        self::assertSame(['a' => 1, 'y' => 'second'], $this->document($id)['_app'] ?? null);
    }

    /**
     * An id whose document holds a part for each foreign bag.
     */
    private function seeded(): string
    {
        [$storage, $app, $cart] = $this->open('');
        $storage->start();
        $app->set('a', 1);
        $cart->set('items', ['item']);
        $storage->save();

        return $storage->getId();
    }

    /**
     * A storage on the id with this package's attribute bag and two foreign
     * bags, "app" and "cart".
     *
     * @return array{RealtimeSessionStorage, AttributeBag, AttributeBag}
     */
    private function open(string $id, ?SessionStoreInterface $store = null, ?TestLogger $logger = null): array
    {
        $storage = $this->storage($store, logger: $logger);
        $storage->setId($id);
        $storage->registerBag(new RealtimeAttributeBag($storage));
        $app = new AttributeBag('_app');
        $app->setName('app');
        $storage->registerBag($app);
        $cart = new AttributeBag('_cart');
        $cart->setName('cart');
        $storage->registerBag($cart);

        return [$storage, $app, $cart];
    }
}
