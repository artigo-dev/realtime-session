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
use Artigo\Session\RealtimeSession;
use Artigo\Session\Store\UnstorableValueException;
use Artigo\Session\Tests\RecordingStore;
use Artigo\Session\Tests\SessionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;

/**
 * Every write of the Symfony layer refuses an object the store cannot store
 * before it begins: no id is issued for it, nothing is removed, no lock is
 * left behind.
 */
final class RefusedWriteTest extends SessionTestCase
{
    /**
     * Each write, the path it names, and whether it is refused before the id
     * is asked for: update() takes its lock first, which needs the id, and
     * only then gets the value.
     *
     * @return iterable<string, array{\Closure(RealtimeSession, object): void, list<string>, bool}>
     */
    public static function writes(): iterable
    {
        yield 'set' => [static function (RealtimeSession $session, object $object): void {
            $session->set('cart', $object);
        }, ['_sf2_attributes', 'cart'], true];
        yield 'set, nested' => [static function (RealtimeSession $session, object $object): void {
            $session->set('cart', ['items' => [$object]]);
        }, ['_sf2_attributes', 'cart', 'items', '0'], true];
        yield 'replace' => [static function (RealtimeSession $session, object $object): void {
            $session->replace(['fine' => 1, 'cart' => $object]);
        }, ['_sf2_attributes', 'cart'], true];
        yield 'update' => [static function (RealtimeSession $session, object $object): void {
            $session->update('seed', static fn (): object => $object);
        }, ['_sf2_attributes', 'seed'], false];
        yield 'update of a path' => [static function (RealtimeSession $session, object $object): void {
            $session->update(['cart', 'items'], static fn (): array => [$object]);
        }, ['_sf2_attributes', 'cart', 'items', '0'], false];
        yield 'append' => [static function (RealtimeSession $session, object $object): void {
            $session->append('history', $object);
        }, ['_sf2_attributes', 'history'], true];
        yield 'flash add' => [static function (RealtimeSession $session, object $object): void {
            $session->getFlashBag()->add('notice', $object);
        }, ['_symfony_flashes', 'notice'], true];
        yield 'flash set' => [static function (RealtimeSession $session, object $object): void {
            $session->getFlashBag()->set('notice', [$object]);
        }, ['_symfony_flashes', 'notice', '0'], true];
        yield 'flash setAll' => [static function (RealtimeSession $session, object $object): void {
            $session->getFlashBag()->setAll(['fine' => ['ok'], 'notice' => [$object]]);
        }, ['_symfony_flashes', 'notice', '0'], true];
    }

    /**
     * @param \Closure(RealtimeSession, object): void $write
     * @param list<string>                            $path
     */
    #[DataProvider('writes')]
    public function testAWriteOfAnUnstorableObjectChangesNothing(\Closure $write, array $path, bool $beforeTheId): void
    {
        $id = $this->liveId(['seed' => 'value']);
        $this->session($id)->getFlashBag()->add('kept', 'message');
        $store = new RecordingStore($this->store());
        $session = $this->session($id, $store);
        $session->start();
        $store->drain();
        // after the start, which refreshes the time the session was last used
        $before = $this->document($id);

        try {
            $write($session, new \DateTimeZone('UTC'));
            self::fail('written');
        } catch (UnstorableValueException $e) {
            self::assertSame($path, $e->path);
            self::assertSame(\DateTimeZone::class, $e->class);
        }

        // update() locks and reads before it has a value; it gives the lock back
        self::assertSame($beforeTheId ? [] : ['lock', 'get', 'release'], $store->drain());
        self::assertSame($before, $this->document($id), 'nothing was written or removed');
        self::assertSame([$this->documentKey($id)], $this->keysOf($id), 'no lock is left behind');
        $session->save();
        self::assertSame($id, $session->getId());
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeSession, object): void}>
     */
    public static function writesRefusedBeforeTheId(): iterable
    {
        foreach (self::writes() as $name => [$write, , $beforeTheId]) {
            if ($beforeTheId) {
                yield $name => [$write];
            }
        }
    }

    /**
     * @param \Closure(RealtimeSession, object): void $write
     */
    #[DataProvider('writesRefusedBeforeTheId')]
    public function testAWriteOfAnUnstorableObjectIssuesNoId(\Closure $write): void
    {
        $unused = self::unusedId();
        $storage = $this->storage();
        $storage->setId($unused);
        $session = new RealtimeSession($storage);

        try {
            $write($session, new \DateTimeZone('UTC'));
            self::fail('written');
        } catch (UnstorableValueException) {
        }

        self::assertSame($unused, $session->getId(), 'the id was not replaced by a fresh one');
        $session->save();
        self::assertTrue($storage->getSavedStatus()?->isEmpty());
        self::assertSame([], $this->keysOf($unused));
    }

    public function testAForeignBagWithAnUnstorableObjectFailsItsSaveAndWritesNothing(): void
    {
        $id = $this->liveId(['seed' => 'value']);

        foreach (['an object' => new \DateTimeZone('UTC'), 'a closure' => static fn (): int => 1] as $name => $object) {
            $storage = $this->storage();
            $storage->setId($id);
            $storage->registerBag(new RealtimeAttributeBag($storage));
            $app = new AttributeBag('_app');
            $app->setName('app');
            $storage->registerBag($app);
            $storage->start();
            // after the start, which refreshes the time the session was last used
            $before = $this->document($id);
            $app->set('x', ['in' => $object]);

            try {
                $storage->save();
                self::fail($name.' written');
            } catch (UnstorableValueException $e) {
                self::assertSame(['_app', 'x', 'in'], $e->path, $name);
                self::assertSame($object::class, $e->class, $name);
            }

            self::assertSame($before, $this->document($id), $name);
        }
    }

    public function testAForeignBagWithAnUnstorableObjectIssuesNoId(): void
    {
        $unused = self::unusedId();
        $storage = $this->storage();
        $storage->setId($unused);
        $storage->registerBag(new RealtimeAttributeBag($storage));
        $app = new AttributeBag('_app');
        $app->setName('app');
        $storage->registerBag($app);
        $storage->start();
        $app->set('x', ['in' => new \DateTimeZone('UTC')]);

        try {
            $storage->save();
            self::fail('written');
        } catch (UnstorableValueException $e) {
            self::assertSame(['_app', 'x', 'in'], $e->path);
        }

        self::assertSame($unused, $storage->getId(), 'the id was not replaced by a fresh one');
        self::assertSame([], $this->keysOf($unused));
    }
}
