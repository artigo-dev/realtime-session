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
use Artigo\Session\Store\UnstorableValueException;
use Artigo\Session\Store\ValueCodec;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Objects stored through StorableInterface and through converters: as a
 * readable map under their class name, each field addressable, rebuilt on
 * read.
 */
final class StorableObjectTest extends StoreTestCase
{
    public function testAStorableObjectIsStoredAsAMapUnderItsClassName(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['price'], new Money(1999, 'EUR'));

        self::assertSame(['__class' => Money::class, 'amount' => 1999, 'currency' => 'EUR'], $this->stored($id, 'price'));
        $raw = $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$["price"]');
        self::assertSame('[{"__class":"Artigo\\\\Session\\\\Tests\\\\Store\\\\Money","amount":1999,"currency":"EUR"}]', $raw, 'readable JSON');
    }

    public function testAStorableObjectIsRebuiltOnEveryRead(): void
    {
        $store = $this->store();
        $id = self::id();
        $money = new Money(1999, 'EUR');

        $store->set($id, ['price'], $money);
        $store->set($id, ['cart'], ['total' => $money, 'lines' => [$money, $money]]);
        $store->append($id, ['history'], $money);

        self::assertEquals($money, $store->get($id, ['price']));
        self::assertInstanceOf(Money::class, $store->get($id, ['price']));
        self::assertEquals(['total' => $money, 'lines' => [$money, $money]], $store->get($id, ['cart']));
        self::assertEquals([$money], $store->get($id, ['history']));
        self::assertEquals([$money, $money], $store->getMany($id, [['price'], ['cart', 'total']]));
        self::assertEquals(['price' => $money, 'cart' => ['total' => $money, 'lines' => [$money, $money]], 'history' => [$money]], $store->all($id));
        self::assertEquals($money, $store->take($id, ['price']));
    }

    public function testEachFieldOfAStoredObjectIsAddressable(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['price'], new Money(1999, 'EUR'));

        self::assertSame(1999, $store->get($id, ['price', 'amount']));
        self::assertSame('EUR', $store->get($id, ['price', 'currency']));
        self::assertSame(2000, $store->increment($id, ['price', 'amount']));
        self::assertTrue($store->set($id, ['price', 'currency'], 'USD'));

        self::assertEquals(new Money(2000, 'USD'), $store->get($id, ['price']));
    }

    public function testAnObjectInsideAStorableObjectIsRebuiltFirst(): void
    {
        $store = $this->store();
        $id = self::id();
        $wallet = new Wallet('ada', [new Money(1, 'EUR'), new Money(2, 'USD')]);

        $store->set($id, ['wallet'], $wallet);

        self::assertSame([
            '__class' => Wallet::class,
            'owner' => 'ada',
            'coins' => [
                ['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'],
                ['__class' => Money::class, 'amount' => 2, 'currency' => 'USD'],
            ],
        ], $this->stored($id, 'wallet'));
        // Wallet::fromSession() takes only Money objects
        self::assertEquals($wallet, $store->get($id, ['wallet']));
        self::assertEquals([new Money(1, 'EUR'), new Money(2, 'USD')], $store->get($id, ['wallet', 'coins']));
    }

    public function testAConverterStoresAndRebuildsAClassTheApplicationDoesNotOwn(): void
    {
        $converter = new PointConverter([Point::class => false]);
        $store = $this->store(converters: [$converter]);
        $id = self::id();

        $store->set($id, ['at'], new Point(3, 4));

        self::assertSame(['__class' => Point::class, 'x' => 3, 'y' => 4, 'by' => 'points'], $this->stored($id, 'at'));
        self::assertEquals(new Point(3, 4), $store->get($id, ['at']));
        self::assertSame(4, $store->get($id, ['at', 'y']), 'its fields are addressable');
        self::assertSame(['to '.Point::class, 'from '.Point::class], $converter->calls, 'reading a field rebuilds nothing');
    }

    public function testAConverterForAClassAloneTakesNoSubclass(): void
    {
        $store = $this->store(converters: [new PointConverter([Point::class => false])]);

        $this->expectException(UnstorableValueException::class);

        $store->set(self::id(), ['at'], new SpacePoint(1, 2, 3));
    }

    public function testAConverterForSubclassesStoresEachUnderItsOwnClass(): void
    {
        $converter = new PointConverter([Point::class => true]);
        $store = $this->store(converters: [$converter]);
        $id = self::id();

        $store->set($id, ['at'], new SpacePoint(1, 2, 3));

        self::assertSame(SpacePoint::class, $this->stored($id, 'at', '__class'));
        self::assertEquals(new SpacePoint(1, 2, 3), $store->get($id, ['at']));
        self::assertSame(['to '.SpacePoint::class, 'from '.SpacePoint::class], $converter->calls);
    }

    public function testAConverterMayRebuildAClassAsAnotherItHandles(): void
    {
        $id = self::id();
        // no z: the converter makes a Point of it
        $this->plantDocument($id, json_encode(['at' => ['__class' => SpacePoint::class, 'x' => 1, 'y' => 2, 'by' => 'points']], \JSON_THROW_ON_ERROR));

        $read = $this->store(converters: [new PointConverter([Point::class => true])])->get($id, ['at']);

        self::assertInstanceOf(Point::class, $read);
        self::assertSame(Point::class, $read::class);
        self::assertEquals(new Point(1, 2), $read);
    }

    public function testAnObjectOfAClassTheConverterDoesNotHandleLeavesTheStoredMap(): void
    {
        $id = self::id();
        $planted = ['__class' => SpacePoint::class, 'x' => 1, 'y' => 2, 'by' => 'points'];
        $this->plantDocument($id, json_encode(['at' => $planted], \JSON_THROW_ON_ERROR));
        $spacePoints = new PointConverter([SpacePoint::class => false]);
        $points = new PointConverter([Point::class => false]);

        // the Point it makes is another converter's, then no converter's
        self::assertSame($planted, $this->store(converters: [$spacePoints, $points])->get($id, ['at']));
        self::assertSame($planted, $this->store(converters: [$spacePoints])->get($id, ['at']));
        self::assertSame(['from '.SpacePoint::class, 'from '.SpacePoint::class], $spacePoints->calls);
        self::assertSame([], $points->calls);
    }

    public function testAnAnonymousClassIsStoredUnderItsParentWhenTheSameConverterHandlesIt(): void
    {
        $store = $this->store(converters: [new PointConverter([Point::class => true])]);
        $id = self::id();

        $store->set($id, ['at'], new class(1, 2) extends Point {
        });

        self::assertSame(['__class' => Point::class, 'x' => 1, 'y' => 2, 'by' => 'points'], $this->stored($id, 'at'));
        self::assertEquals(new Point(1, 2), $store->get($id, ['at']));
    }

    /**
     * @return iterable<string, array{list<PointConverter>}>
     */
    public static function convertersNotOfTheParent(): iterable
    {
        yield 'a converter of an interface its parent lacks' => [[new PointConverter([\Countable::class => true])]];
        yield 'another converter of its parent' => [[new PointConverter([\Countable::class => true]), new PointConverter([Point::class => false])]];
        yield 'a converter of its parent alone' => [[new PointConverter([Point::class => false])]];
    }

    /**
     * @param list<PointConverter> $converters
     */
    #[DataProvider('convertersNotOfTheParent')]
    public function testAnAnonymousClassIsRefusedWhenItsParentIsNotTheSameConvertersClass(array $converters): void
    {
        $spy = Connection::connect(new SpyRedis());

        try {
            $this->store(redis: $spy, converters: $converters)->set(self::id(), ['at'], new class(1, 2) extends Point implements \Countable {
                public function count(): int
                {
                    return 2;
                }
            });
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertSame(['at'], $e->path);
            self::assertStringContainsString('an anonymous class has no name it could be rebuilt by', $e->getMessage());
        }

        self::assertSame([], $spy->commands);
    }

    public function testAConverterForAnInterfaceTakesItsClasses(): void
    {
        $store = $this->store(converters: [new PointConverter([Shape::class => true], 'shapes')]);
        $id = self::id();

        $store->set($id, ['at'], new Point(1, 2));

        self::assertSame('shapes', $store->get($id, ['at', 'by']));
        self::assertEquals(new Point(1, 2), $store->get($id, ['at']));
    }

    public function testTheConverterOfTheExactClassComesFirstThenTheNearestParentThenAnInterface(): void
    {
        $converters = [
            new PointConverter([Shape::class => true], 'interface'),
            new PointConverter([Point::class => true], 'parent'),
            new PointConverter([SpacePoint::class => false], 'exact'),
        ];
        $id = self::id();

        $this->store(converters: $converters)->set($id, ['exact'], new SpacePoint(1, 2, 3));
        $this->store(converters: \array_slice($converters, 0, 2))->set($id, ['parent'], new SpacePoint(1, 2, 3));
        $this->store(converters: \array_slice($converters, 0, 1))->set($id, ['interface'], new SpacePoint(1, 2, 3));

        self::assertSame('exact', $this->stored($id, 'exact', 'by'));
        self::assertSame('parent', $this->stored($id, 'parent', 'by'));
        self::assertSame('interface', $this->stored($id, 'interface', 'by'));
    }

    public function testForOneClassTheConverterGivenFirstWins(): void
    {
        $first = new PointConverter([Point::class => false], 'first');
        $second = new PointConverter([Point::class => false], 'second');
        $store = $this->store(converters: [$first, $second]);
        $id = self::id();

        $store->set($id, ['at'], new Point(1, 2));
        $store->get($id, ['at']);

        self::assertSame('first', $this->stored($id, 'at', 'by'));
        self::assertSame(['to '.Point::class, 'from '.Point::class], $first->calls);
        self::assertSame([], $second->calls);
    }

    public function testStorableInterfaceComesBeforeAnyConverter(): void
    {
        $converter = new PointConverter([\DateTimeInterface::class => true, Money::class => false]);
        $store = $this->store(converters: [$converter]);
        $id = self::id();

        $store->set($id, ['price'], new Money(5, 'EUR'));
        $store->set($id, ['due'], new Deadline('2026-07-06'));

        self::assertEquals(new Money(5, 'EUR'), $store->get($id, ['price']));
        self::assertSame(['__class' => Deadline::class, 'due' => '2026-07-06'], $this->stored($id, 'due'));
        self::assertSame([], $converter->calls);
    }

    public function testAConverterComesBeforeTheStoresOwnDatesAndEnums(): void
    {
        $store = $this->store(converters: [new BuiltInConverter()]);
        $id = self::id();

        $store->set($id, ['due'], new \DateTimeImmutable('2026-07-06 12:30:00', new \DateTimeZone('Europe/Vienna')));
        $store->set($id, ['trumps'], Suit::Hearts);

        self::assertSame(['__class' => \DateTimeImmutable::class, 'day' => '2026-07-06'], $this->stored($id, 'due'));
        self::assertSame(['__class' => Suit::class, 'suit' => 'hearts'], $this->stored($id, 'trumps'));
        self::assertEquals(new \DateTimeImmutable('2026-07-06 00:00:00', new \DateTimeZone('UTC')), $store->get($id, ['due']));
        self::assertSame(Suit::Hearts, $store->get($id, ['trumps']));
    }

    public function testAConverterIsHandedOnlyTheClassesItDeclared(): void
    {
        $converter = new PointConverter([SpacePoint::class => false]);
        $id = self::id();
        $planted = ['__class' => Point::class, 'x' => 1, 'y' => 2];
        $this->plantDocument($id, json_encode(['at' => $planted, 'shape' => ['__class' => Shape::class]], \JSON_THROW_ON_ERROR));

        self::assertSame($planted, $this->store(converters: [$converter])->get($id, ['at']));
        self::assertSame(['__class' => Shape::class], $this->store(converters: [$converter])->get($id, ['shape']));
        self::assertSame([], $converter->calls);
    }

    public function testAConverterThatRefusesAnObjectRefusesTheWrite(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy, converters: [new PointConverter([Point::class => false], mode: 'refuse')]);

        try {
            $store->set(self::id(), ['ns', 'at'], ['first' => new Point(1, 2)]);
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertSame(['ns', 'at', 'first'], $e->path);
            self::assertSame(Point::class, $e->class);
            self::assertStringContainsString('this converter takes no such point', $e->getMessage());
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }

        self::assertSame([], $spy->commands);
    }

    /**
     * @return iterable<string, array{object, list<PointConverter>}>
     */
    public static function objectsWithAClassKey(): iterable
    {
        yield 'through StorableInterface' => [new ClassKeyHolder(), []];
        yield 'through a converter' => [new Point(1, 2), [new PointConverter([Point::class => false], mode: 'class-key')]];
    }

    /**
     * @param list<PointConverter> $converters
     */
    #[DataProvider('objectsWithAClassKey')]
    public function testAnObjectWhoseDataUsesTheClassKeyIsRefusedBeforeAnythingIsSent(object $object, array $converters): void
    {
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy, converters: $converters);
        $id = self::id();

        foreach (['set' => static fn () => $store->set($id, ['o'], [$object]), 'append' => static fn () => $store->append($id, ['l'], $object)] as $write => $call) {
            try {
                $call();
                self::fail($write.' stored it');
            } catch (UnstorableValueException $e) {
                self::assertSame($object::class, $e->class, $write);
                self::assertStringContainsString('"__class"', $e->getMessage(), $write);
            }
        }

        self::assertSame([], $spy->commands);
        self::assertFalse($this->exists($this->documentKey($id)));
    }

    public function testTheStoreTakesNoListOfClassesToRestore(): void
    {
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Unknown named parameter $allowedClasses');

        (new \ReflectionClass(RedisJsonSessionStore::class))->newInstanceArgs(['redis' => $this->redis, 'allowedClasses' => true]);
    }

    public function testAConverterMustImplementTheInterface(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must implement');

        // the store hands its converters to the codec as they are
        new ValueCodec([new PointConverter([Point::class => false]), new \stdClass()]);
    }

    /**
     * @return iterable<string, array{array<string, bool>}>
     */
    public static function namesThatAreNoClassNames(): iterable
    {
        yield 'a leading backslash' => [['\\'.Point::class => false]];
        yield 'a path' => [['../Point' => false]];
        yield 'a space' => [['Point Three' => false]];
        yield 'empty' => [['' => true]];
    }

    /**
     * @param array<string, bool> $classes
     */
    #[DataProvider('namesThatAreNoClassNames')]
    public function testAConverterMustNameClassesAsPhpSpellsThem(array $classes): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must name classes');

        new RedisJsonSessionStore($this->redis, $this->prefix, converters: [new PointConverter($classes)]);
    }
}
