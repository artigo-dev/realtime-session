<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\StorableInterface;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Journal;
use Artigo\Session\Tests\SessionProcess;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a read rebuilds from a document written past the store, and what it
 * reads back as stored: a map that names a class is an object only when the
 * class is one the store rebuilds and the rebuild succeeds. No code of any
 * other class runs, and nothing is unserialized.
 */
final class RebuildTest extends StoreTestCase
{
    /**
     * An enum no file declares.
     */
    private const NEVER_LOADED = 'Artigo\\Session\\Tests\\Store\\NeverLoadedSuit';

    protected function setUp(): void
    {
        parent::setUp();
        Journal::take();
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function mapsThatNameNoClassTheStoreRebuilds(): iterable
    {
        yield 'a class that is neither storable nor converted' => [['__class' => Recorder::class, 'x' => 1]];
        yield 'such a class, with the field of an enum case' => [['__class' => Recorder::class, 'case' => 'x']];
        yield 'such a class, with the fields of a date' => [['__class' => Recorder::class, 'time' => '2026-07-06T12:00:00.000000+00:00', 'timezone' => 'UTC']];
        yield 'stdClass' => [['__class' => \stdClass::class, 'id' => 18]];
        yield 'ArrayObject' => [['__class' => \ArrayObject::class, 'storage' => [1]]];
        yield 'an exception' => [['__class' => \Exception::class, 'message' => 'm']];
        yield 'the interface itself' => [['__class' => StorableInterface::class, 'x' => 1]];
        yield 'an interface a class implements' => [['__class' => Shape::class, 'x' => 1, 'y' => 2]];
        yield 'an abstract storable class' => [['__class' => Pass::class, 'holder' => 'ada']];
        yield 'a class that does not exist' => [['__class' => 'Artigo\\Session\\Tests\\Store\\NoSuchClass', 'x' => 1]];
        yield 'a storable class with a leading backslash' => [['__class' => '\\'.Money::class, 'amount' => 1, 'currency' => 'EUR']];
        yield 'a storable class in other letters' => [['__class' => strtolower(Money::class), 'amount' => 1, 'currency' => 'EUR']];
        yield 'a date with a leading backslash' => [['__class' => '\\DateTimeImmutable', 'time' => '2026-07-06T12:00:00.000000+00:00', 'timezone' => 'UTC']];
        yield 'a date in other letters' => [['__class' => 'datetimeimmutable', 'time' => '2026-07-06T12:00:00.000000+00:00', 'timezone' => 'UTC']];
        yield 'a path' => [['__class' => '../../vendor/autoload', 'x' => 1]];
        yield 'an empty name' => [['__class' => '', 'x' => 1]];
        yield 'a number' => [['__class' => 7, 'x' => 1]];
        yield 'null' => [['__class' => null, 'x' => 1]];
        yield 'a list' => [['__class' => [Money::class], 'amount' => 1, 'currency' => 'EUR']];
        yield 'a map that names a storable class' => [['__class' => ['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR']]];
    }

    /**
     * @param array<mixed> $planted
     */
    #[DataProvider('mapsThatNameNoClassTheStoreRebuilds')]
    public function testAMapThatNamesNoClassTheStoreRebuildsReadsBackAsStored(array $planted): void
    {
        $store = $this->store(converters: [new PointConverter([Point::class => false])]);
        $id = self::id();
        $this->plantDocument($id, json_encode(['v' => $planted, 'm' => ['in' => $planted], 'l' => [$planted]], \JSON_THROW_ON_ERROR));

        $expected = $planted;

        // only a map inside is decoded: the one that names Money is rebuilt
        if (\is_array($planted['__class'] ?? null) && Money::class === ($planted['__class']['__class'] ?? null)) {
            $expected = ['__class' => new Money(1, 'EUR')];
        }

        self::assertEquals($expected, $store->get($id, ['v']));
        self::assertEquals(['in' => $expected], $store->get($id, ['m']));
        self::assertEquals([$expected], $store->get($id, ['l']));
        self::assertEquals([$expected, ['in' => $expected]], $store->getMany($id, [['v'], ['m']]));
        self::assertEquals(['v' => $expected, 'm' => ['in' => $expected], 'l' => [$expected]], $store->all($id));
        self::assertEquals($expected, $store->take($id, ['v']));

        gc_collect_cycles();
        self::assertSame([], Journal::take(), 'no code of the class ran');
    }

    /**
     * The subclass of an abstract storable class is rebuilt as any other:
     * only the class named, which no object can be of, is not.
     */
    public function testAConcreteSubclassOfAnAbstractStorableClassIsRebuilt(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['v'], new DayPass('ada'));

        self::assertSame(['__class' => DayPass::class, 'holder' => 'ada'], $this->stored($id, 'v'));
        self::assertEquals(new DayPass('ada'), $store->get($id, ['v']));
        self::assertSame(['fromSession of '.DayPass::class], Journal::take());
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function storedObjectsThatDoNotRebuild(): iterable
    {
        yield 'a field missing' => [['__class' => Money::class, 'amount' => 1]];
        yield 'a field of another type' => [['__class' => Money::class, 'amount' => '1', 'currency' => 'EUR']];
        yield 'a field too many' => [['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR', 'extra' => true]];
        yield 'a field its class refuses' => [['__class' => Money::class, 'amount' => 1, 'currency' => 'euro']];
        yield 'a converted class its converter refuses' => [['__class' => Point::class, 'x' => 'one', 'y' => 2]];
    }

    /**
     * @param array<mixed> $planted
     */
    #[DataProvider('storedObjectsThatDoNotRebuild')]
    public function testAnObjectWhoseRebuildFailsReadsBackAsStored(array $planted): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['v' => $planted], \JSON_THROW_ON_ERROR));

        self::assertSame($planted, $this->store(converters: [new PointConverter([Point::class => false])])->get($id, ['v']));
    }

    /**
     * A map read back as stored is a map of the application once it is
     * written back: its "__class" is escaped as any other, so it stays a map
     * even when its fields would rebuild.
     */
    public function testAMapThatDidNotRebuildStaysAMapOnceWrittenBack(): void
    {
        $store = $this->store();
        $id = self::id();
        $this->plantDocument($id, json_encode(['v' => ['__class' => Money::class, 'amount' => '1', 'currency' => 'EUR']], \JSON_THROW_ON_ERROR));

        $store->set($id, ['v'], $store->get($id, ['v']));
        $store->set($id, ['v', 'amount'], 1);

        self::assertSame(['___class' => Money::class, 'amount' => 1, 'currency' => 'EUR'], $this->stored($id, 'v'));
        self::assertSame(['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'], $store->get($id, ['v']));
    }

    public function testAConverterThatThrowsOrAnswersAnotherClassLeavesTheStoredMap(): void
    {
        $id = self::id();
        $planted = ['__class' => Point::class, 'x' => 1, 'y' => 2, 'by' => 'points'];
        $this->plantDocument($id, json_encode(['v' => $planted], \JSON_THROW_ON_ERROR));

        foreach (['throw', 'other'] as $mode) {
            $converter = new PointConverter([Point::class => false], mode: $mode);

            self::assertSame($planted, $this->store(converters: [$converter])->get($id, ['v']), $mode);
            self::assertSame(['from '.Point::class], $converter->calls, $mode);
        }
    }

    public function testAnObjectInsideIsRebuiltFirstAndStaysRebuiltWhenTheOneAroundItIsNot(): void
    {
        $store = $this->store();
        $id = self::id();
        $money = ['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'];
        $this->plantDocument($id, json_encode([
            'unknown' => ['__class' => Recorder::class, 'inside' => $money],
            'wallet' => ['__class' => Wallet::class, 'owner' => 'ada', 'coins' => [$money, ['__class' => Money::class, 'amount' => 'x', 'currency' => 'EUR']]],
        ], \JSON_THROW_ON_ERROR));

        self::assertEquals(['__class' => Recorder::class, 'inside' => new Money(1, 'EUR')], $store->get($id, ['unknown']));
        // a coin that did not rebuild leaves the wallet unbuilt, its other coin rebuilt
        self::assertEquals(
            ['__class' => Wallet::class, 'owner' => 'ada', 'coins' => [new Money(1, 'EUR'), ['__class' => Money::class, 'amount' => 'x', 'currency' => 'EUR']]],
            $store->get($id, ['wallet']),
        );
        gc_collect_cycles();
        self::assertSame([], Journal::take());
    }

    public function testTheDocumentItselfIsNeverAnObject(): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'], \JSON_THROW_ON_ERROR));

        self::assertSame(['__class' => Money::class, 'amount' => 1, 'currency' => 'EUR'], $this->store()->all($id));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function leavesOfOtherForms(): iterable
    {
        $object = \sprintf('O:%d:"%s":1:{s:1:"x";i:1;}', \strlen(Recorder::class), Recorder::class);
        $enum = \sprintf('E:%d:"%s:Hearts";', \strlen(Suit::class.':Hearts'), Suit::class);
        $unknownEnum = \sprintf('E:%d:"%s:Hearts";', \strlen(self::NEVER_LOADED.':Hearts'), self::NEVER_LOADED);

        yield 'a serialized object' => ["\0php-serialized:".base64_encode($object)];
        yield 'a serialized enum case' => ["\0php-serialized:".base64_encode($enum)];
        yield 'a serialized case of an enum not loaded' => ["\0php-serialized:".base64_encode($unknownEnum)];
        yield 'a serialized false' => ["\0php-serialized:".base64_encode(serialize(false))];
        yield 'a serialized object under the marker' => [RedisJsonSessionStore::LEAF_MARKER.base64_encode($object)];
        yield 'a serialized object as a leaf type' => [RedisJsonSessionStore::LEAF_MARKER.'O:'.$object];
        yield 'a string leaf that is no base64' => [RedisJsonSessionStore::LEAF_MARKER.'s:!!!'];
        yield 'a float leaf of no float' => [RedisJsonSessionStore::LEAF_MARKER.'d:1.5'];
        yield 'a map leaf that is no JSON' => [RedisJsonSessionStore::LEAF_MARKER.'a:{'];
        yield 'a map leaf of no pairs' => [RedisJsonSessionStore::LEAF_MARKER.'a:{"k":1}'];
        yield 'a map leaf with a key of no type' => [RedisJsonSessionStore::LEAF_MARKER.'a:[[1.5,1]]'];
        yield 'a map leaf with a key that is no base64' => [RedisJsonSessionStore::LEAF_MARKER.'a:[["!!",1]]'];
        yield 'the marker alone' => [RedisJsonSessionStore::LEAF_MARKER];
    }

    #[DataProvider('leavesOfOtherForms')]
    public function testALeafOfAnyOtherFormReadsBackAsTheStringItIsAndNothingIsUnserialized(string $leaf): void
    {
        $id = self::id();
        $this->plantDocument($id, json_encode(['v' => $leaf, 'm' => ['in' => $leaf]], \JSON_THROW_ON_ERROR));
        $store = $this->store();
        $asked = [];
        $autoloader = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $read = [$store->get($id, ['v']), $store->get($id, ['m']), $store->all($id)];
        } finally {
            spl_autoload_unregister($autoloader);
        }

        self::assertSame([$leaf, ['in' => $leaf], ['v' => $leaf, 'm' => ['in' => $leaf]]], $read);
        unset($read);
        gc_collect_cycles();
        self::assertSame([], Journal::take(), 'no code of the class ran');
        self::assertSame([], array_values(array_intersect($asked, [Recorder::class, Suit::class, self::NEVER_LOADED])), 'no class of the leaf was looked for');
    }

    /**
     * A name of the shape of a class name goes to the autoloader: the class
     * of a value an earlier request wrote is often not loaded yet. A name of
     * any other shape never does, so it cannot name a file.
     */
    public function testOnlyANameShapedAsAClassNameIsHandedToTheAutoloader(): void
    {
        $names = [
            'Artigo\\Session\\Tests\\Store\\NotThere',
            '\\Artigo\\Session\\Tests\\Store\\NotThereEither',
            'Artigo\\Session\\Tests\\Store\\',
            '../../vendor/autoload',
            'Artigo/Session/Tests/Store/NotThere',
            'phar://archive/NotThere',
            'Not There',
            'NotThere::class',
            "NotThere\0",
            '1NotThere',
            '',
        ];
        $id = self::id();
        $document = [];

        foreach ($names as $index => $name) {
            $document['v'.$index] = ['__class' => $name, 'x' => 1];
        }

        $this->plantDocument($id, json_encode($document, \JSON_THROW_ON_ERROR));
        $store = $this->store();
        $asked = [];
        $autoloader = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $read = $store->all($id);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        self::assertSame($document, $read);
        self::assertSame(['Artigo\\Session\\Tests\\Store\\NotThere'], array_values(array_intersect($asked, $names)));
    }

    public function testAnAutoloaderThatThrowsLeavesTheStoredMap(): void
    {
        $id = self::id();
        $planted = ['__class' => 'Artigo\\Session\\Tests\\Store\\Unloadable', 'x' => 1];
        $this->plantDocument($id, json_encode(['v' => $planted], \JSON_THROW_ON_ERROR));
        $store = $this->store();
        $autoloader = static function (string $class): void {
            if (str_ends_with($class, '\\Unloadable')) {
                throw new \RuntimeException('No file declares '.$class);
            }
        };
        spl_autoload_register($autoloader, true, true);

        try {
            $read = $store->get($id, ['v']);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        self::assertSame($planted, $read);
    }

    public function testAStorableClassNotLoadedYetIsLoadedAndRebuilt(): void
    {
        $id = self::id();
        $this->store()->set($id, ['late'], new LateLoaded('read in another process'));

        $result = SessionProcess::run(__DIR__.'/Fixtures/autoload.php', [], [$this->prefix, $id])->result();

        self::assertSame(['loadedBefore' => false, 'type' => LateLoaded::class, 'note' => 'read in another process'], $result);
    }
}
