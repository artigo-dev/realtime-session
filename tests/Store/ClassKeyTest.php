<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\Store\RedisJsonSessionStore;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An application's own key "__class" is data: it reads back as written and
 * builds nothing, however it got into the document.
 */
final class ClassKeyTest extends StoreTestCase
{
    /**
     * Shaped as a stored Money, so it would build one if the key were taken
     * for the store's own.
     *
     * @var array<string, mixed>
     */
    private const LOOKALIKE = ['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'];

    public function testAMapWithTheKeyIsWrittenWholeAndReadBackAsWritten(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['m'], self::LOOKALIKE);

        self::assertSame(self::LOOKALIKE, $store->get($id, ['m']));
        self::assertSame(['m' => self::LOOKALIKE], $store->all($id));
        self::assertSame(['___class' => Money::class, 'amount' => 1, 'currency' => 'EUR'], $this->stored($id, 'm'), 'stored with one more underscore');
        self::assertSame(Money::class, $store->get($id, ['m', '__class']), 'addressed by its own name');
        self::assertSame(self::LOOKALIKE, $store->take($id, ['m']));
    }

    public function testAMapWithTheKeyInAListOrAnotherMapReadsBackAsWritten(): void
    {
        $store = $this->store();
        $id = self::id();
        $value = ['list' => [self::LOOKALIKE, ['deeper' => self::LOOKALIKE]], 'map' => ['in' => self::LOOKALIKE]];

        $store->set($id, ['v'], $value);
        $store->append($id, ['l'], self::LOOKALIKE);
        $store->append($id, ['l'], [self::LOOKALIKE]);

        self::assertSame($value, $store->get($id, ['v']));
        self::assertSame([self::LOOKALIKE, [self::LOOKALIKE]], $store->get($id, ['l']));
        self::assertSame(['v' => $value, 'l' => [self::LOOKALIKE, [self::LOOKALIKE]]], $store->all($id));
    }

    public function testAMapAssembledByPathWritesReadsBackAsWritten(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['m', '__class'], Money::class);
        $store->set($id, ['m', 'amount'], 1);
        $store->set($id, ['m', 'currency'], 'EUR');
        $store->set($id, ['__class'], Money::class);
        $store->set($id, ['amount'], 1);
        $store->set($id, ['currency'], 'EUR');
        $store->set($id, ['deep', '__class', '__class'], 'x');

        self::assertSame(self::LOOKALIKE, $store->get($id, ['m']));
        self::assertSame(Money::class, $store->get($id, ['__class']));
        self::assertTrue($store->has($id, ['m', '__class']));
        self::assertSame(['__class' => ['__class' => 'x']], $store->get($id, ['deep']));
        self::assertSame(['m' => self::LOOKALIKE, '__class' => Money::class, 'amount' => 1, 'currency' => 'EUR', 'deep' => ['__class' => ['__class' => 'x']]], $store->all($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keysLikeTheClassKey(): iterable
    {
        yield 'two underscores' => ['__class'];
        yield 'three underscores' => ['___class'];
        yield 'four underscores' => ['____class'];
        yield 'one underscore' => ['_class'];
        yield 'no underscore' => ['class'];
        yield 'a letter before' => ['x__class'];
        yield 'a letter after' => ['__classy'];
        yield 'other letters' => ['__Class'];
    }

    #[DataProvider('keysLikeTheClassKey')]
    public function testEveryKeyLikeTheClassKeyReadsBackAsWritten(string $key): void
    {
        $store = $this->store();
        $id = self::id();
        $map = [$key => Money::class, 'amount' => 1, 'currency' => 'EUR', 'inner' => [$key => 'x']];

        $store->set($id, ['m'], $map);
        $store->set($id, [$key], $key);
        $store->set($id, ['p', $key, 'q'], 'by path');

        self::assertSame($map, $store->get($id, ['m']));
        self::assertSame('x', $store->get($id, ['m', 'inner', $key]));
        self::assertSame($key, $store->get($id, [$key]));
        self::assertSame([$key => ['q' => 'by path']], $store->get($id, ['p']));
        self::assertSame(['m' => $map, $key => $key, 'p' => [$key => ['q' => 'by path']]], $store->all($id));
    }

    public function testTwoKeysThatDifferInTheirUnderscoresStayApart(): void
    {
        $store = $this->store();
        $id = self::id();
        $map = ['__class' => 'two', '___class' => 'three', '____class' => 'four'];

        $store->set($id, ['m'], $map);

        self::assertSame($map, $store->get($id, ['m']));
        self::assertSame(['___class' => 'two', '____class' => 'three', '_____class' => 'four'], $this->stored($id, 'm'));
        self::assertSame('three', $store->get($id, ['m', '___class']));
    }

    public function testAMapReadBackAndWrittenAgainIsStoredAsItWas(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['m'], ['__class' => 'app data', 'list' => [self::LOOKALIKE]]);
        $before = $this->stored($id, 'm');

        $store->set($id, ['m'], $store->get($id, ['m']));

        self::assertSame($before, $this->stored($id, 'm'));
    }

    /**
     * A stored object that cannot be rebuilt reads back as its map, the class
     * key in it; written back, that map is data and stays the same from then
     * on.
     */
    public function testAnObjectMapReadBackAndWrittenAgainBecomesData(): void
    {
        $store = $this->store();
        $id = self::id();
        $gone = ['__class' => 'Artigo\\Session\\Tests\\Store\\RemovedClass', 'kept' => 1];
        $this->plantDocument($id, json_encode(['o' => $gone], \JSON_THROW_ON_ERROR));

        $store->set($id, ['o'], $store->get($id, ['o']));

        self::assertSame(['___class' => 'Artigo\\Session\\Tests\\Store\\RemovedClass', 'kept' => 1], $this->stored($id, 'o'));
        $once = $store->get($id, ['o']);
        $store->set($id, ['o'], $once);
        $twice = $store->get($id, ['o']);
        self::assertSame([$gone, $gone], [$once, $twice]);
    }

    /**
     * A stored object that does not rebuild reads back with its keys as
     * stored, so a field "__class" written into it by path stays apart from
     * the key that names its class.
     */
    public function testAnObjectMapThatDoesNotRebuildKeepsItsKeysAsStored(): void
    {
        $store = $this->store();
        $id = self::id();
        $gone = 'Artigo\\Session\\Tests\\Store\\RemovedClass';
        $this->plantDocument($id, json_encode(['o' => ['__class' => $gone, 'kept' => 1]], \JSON_THROW_ON_ERROR));

        $store->set($id, ['o', '__class'], 'a field');

        self::assertSame(['__class' => $gone, 'kept' => 1, '___class' => 'a field'], $this->stored($id, 'o'));
        self::assertSame(['__class' => $gone, 'kept' => 1, '___class' => 'a field'], $store->get($id, ['o']));
        self::assertSame('a field', $store->get($id, ['o', '__class']));
    }

    public function testAStorableObjectMayUseKeysLikeTheClassKeyInsideItsData(): void
    {
        $store = $this->store();
        $id = self::id();
        $wallet = new Wallet('___class', [new Money(1, 'EUR')]);

        $store->set($id, ['w'], ['__class' => $wallet]);

        self::assertEquals(['__class' => $wallet], $store->get($id, ['w']));
    }

    public function testTheLockOfAPathWithTheKeyIsTheLockOfThatPath(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->lock($id, ['m', '__class']);

        self::assertTrue($this->exists($this->lockKey($id, ['m', '__class'])));
        self::assertTrue($store->set($id, ['m', '__class'], 'x'));
        self::assertFalse($this->exists($this->lockKey($id, ['m', '__class'])), 'the write gave it back');
    }

    public function testAMetadataKeyLikeTheClassKeyWorks(): void
    {
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, metaKey: '__class');
        $id = self::id();

        $store->set($id, ['___class'], 'app');

        self::assertSame(['___class' => 'app'], $store->all($id));
        self::assertTrue($store->touch($id)->isLive());
        self::assertIsArray($this->stored($id, '___class'), 'the metadata, escaped as every key is');
        self::assertSame('app', $this->stored($id, '____class'));
    }
}
