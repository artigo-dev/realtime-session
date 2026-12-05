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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The ids the storage issues and takes, and what it takes over: an id is
 * used only when the store has a session for it, and nothing is created by
 * reading.
 */
final class IdTest extends SessionTestCase
{
    public function testIssuedIdsAre32LettersAndDigits(): void
    {
        $ids = [];

        for ($i = 0; $i < 200; ++$i) {
            $storage = $this->storage();
            $storage->start();
            $ids[] = $storage->getId();
        }

        foreach ($ids as $id) {
            self::assertMatchesRegularExpression(RealtimeSessionStorage::ID_PATTERN, $id);
        }

        self::assertCount(200, array_unique($ids));
    }

    #[DataProvider('foreignIds')]
    public function testAnIdItDoesNotIssueIsRefused(string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->storage()->setId($id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignIds(): iterable
    {
        yield 'short' => ['abc'];
        yield 'long' => [str_repeat('a', 33)];
        yield 'dash' => [str_repeat('a', 31).'-'];
        yield 'comma' => [str_repeat('a', 31).','];
        yield 'line end' => [str_repeat('a', 32)."\n"];
        yield 'path' => ['../'.str_repeat('a', 29)];
    }

    public function testAnUnknownIdIsNotTakenOver(): void
    {
        $unknown = self::unusedId();
        $storage = $this->storage();
        $storage->setId($unknown);
        $attributes = new RealtimeAttributeBag($storage);
        $storage->registerBag($attributes);
        $storage->start();

        self::assertSame($unknown, $storage->getId(), 'kept until the first write');
        self::assertNull($attributes->get('user'));

        $attributes->set('user', 'first-user');

        self::assertNotSame($unknown, $storage->getId());
        self::assertSame([], $this->keysOf($unknown));
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($storage->getId()));
    }

    public function testAnEmptiedSessionKeepsItsId(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        $session->remove('user');
        $session->save();
        self::assertTrue($session->getStorage()->getSavedStatus()?->isEmpty());

        $next = $this->session($id);
        $next->set('user', 'second-user');

        self::assertSame($id, $next->getId());
        self::assertSame(['user' => 'second-user'], $this->storedAttributes($id));
    }

    /**
     * The store says whether the id has a document; an empty one without a
     * creation time in its metadata is a document all the same.
     */
    public function testAnEmptyDocumentWithoutACreationTimeKeepsItsId(): void
    {
        $id = self::unusedId();
        $this->redis->rawCommand('JSON.SET', $this->documentKey($id), '$', '{"_meta":{"u":1},"_sf2_attributes":{}}');
        $this->redis->expire($this->documentKey($id), 60);
        $session = $this->session($id);

        $session->set('user', 'second-user');

        self::assertSame($id, $session->getId());
        self::assertSame(['user' => 'second-user'], $this->storedAttributes($id));
    }

    public function testNothingIsCreatedByReading(): void
    {
        $storage = $this->storage();
        $attributes = new RealtimeAttributeBag($storage);
        $flashes = new RealtimeFlashBag($storage);
        $storage->registerBag($attributes);
        $storage->registerBag($flashes);

        $attributes->get('user');
        $attributes->has('user');
        $attributes->all();
        $attributes->remove('user');
        $attributes->clear();
        $flashes->peekAll();
        $flashes->get('notice');
        $flashes->all();
        $storage->save();

        self::assertNotSame('', $storage->getId());
        self::assertSame([], $this->keysOf($storage->getId()));
        self::assertTrue($storage->getSavedStatus()?->isEmpty());
    }

    public function testAnUnknownBagIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->storage()->getBag('unknown');
    }
}
