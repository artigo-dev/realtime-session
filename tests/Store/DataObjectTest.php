<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Store;

use Artigo\Session\ConverterInterface;
use Artigo\Session\Store\PathConflictException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\UnstorableValueException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A stdClass, an ArrayObject and a JsonSerializable object are stored as
 * data, one way: a stdClass as the array of its properties, an ArrayObject
 * as the array of its entries, a JsonSerializable object as what
 * jsonSerialize() returns. They read back as that data, never as the object.
 * The array is stored as any other: a JSON list when it is empty or numbered
 * 0, 1, ..., else a JSON object.
 */
final class DataObjectTest extends StoreTestCase
{
    /**
     * Each object, the JSON the document holds for it, and what reads back.
     *
     * @return iterable<string, array{\Closure(): object, string, mixed}>
     */
    public static function dataObjects(): iterable
    {
        yield 'a stdClass' => [static fn (): object => (object) ['id' => 18, 'tags' => ['a', 'b']], '{"id":18,"tags":["a","b"]}', ['id' => 18, 'tags' => ['a', 'b']]];
        yield 'an empty stdClass' => [static fn (): object => new \stdClass(), '[]', []];
        yield 'a stdClass with numbered properties' => [static fn (): object => (object) ['a', 'b'], '["a","b"]', ['a', 'b']];
        yield 'a stdClass numbered out of order' => [static fn (): object => (object) [1 => 'b', 0 => 'a'], '{"1":"b","0":"a"}', [1 => 'b', 0 => 'a']];
        yield 'a subclass of stdClass' => [static fn (): object => new class extends \stdClass {
            public int $x = 1;
        }, '{"x":1}', ['x' => 1]];
        yield 'an ArrayObject' => [static fn (): object => new \ArrayObject(['a' => 1, 'b' => [1, 2]]), '{"a":1,"b":[1,2]}', ['a' => 1, 'b' => [1, 2]]];
        yield 'an empty ArrayObject' => [static fn (): object => new \ArrayObject(), '[]', []];
        yield 'an ArrayObject shaped as a list' => [static fn (): object => new \ArrayObject([1, 2]), '[1,2]', [1, 2]];
        yield 'a subclass of ArrayObject with a property of its own' => [static fn (): object => new class(['a' => 1]) extends \ArrayObject {
            public string $left = 'out';
        }, '{"a":1}', ['a' => 1]];
        yield 'a JsonSerializable object answering a map' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['when' => 'now', 'n' => 1.5];
            }
        }, '{"when":"now","n":1.5}', ['when' => 'now', 'n' => 1.5]];
        yield 'a JsonSerializable object answering a list' => [static fn (): object => \SplFixedArray::fromArray([1, 2]), '[1,2]', [1, 2]];
        yield 'a JsonSerializable object answering an empty list' => [static fn (): object => new \SplFixedArray(), '[]', []];
        yield 'a JsonSerializable object answering text' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return 'text';
            }
        }, '"text"', 'text'];
        yield 'a JsonSerializable object answering null' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return null;
            }
        }, 'null', null];
        yield 'a JsonSerializable object answering itself' => [static fn (): object => new class implements \JsonSerializable {
            public int $a = 1;
            protected int $b = 2;
            private int $c = 3;

            public function jsonSerialize(): mixed
            {
                // the hidden properties are there to be left out
                return 5 === $this->b + $this->c ? $this : null;
            }
        }, '{"a":1}', ['a' => 1]];
        yield 'a JsonSerializable object answering an empty object' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return new \stdClass();
            }
        }, '[]', []];
        yield 'a JsonSerializable object answering another' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return new \ArrayObject(['inner' => \SplFixedArray::fromArray(['x'])]);
            }
        }, '{"inner":["x"]}', ['inner' => ['x']]];
    }

    /**
     * @param \Closure(): object $make
     */
    #[DataProvider('dataObjects')]
    public function testADataObjectIsStoredAsItsDataAndReadsBackAsThatData(\Closure $make, string $json, mixed $read): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['v'], $make());

        self::assertSame('['.$json.']', $this->raw($id, 'v'));
        self::assertSame($read, $store->get($id, ['v']));
        self::assertSame(['v' => $read], $store->all($id));
        self::assertSame('['.$json.']', $this->raw($id, 'v'), 'a read changes nothing');
    }

    /**
     * @param \Closure(): object $make
     */
    #[DataProvider('dataObjects')]
    public function testADataObjectIsStoredTheSameWhereverItIs(\Closure $make, string $json, mixed $read): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['v'], ['in' => [$make()], 'box' => new Box($make())]);
        $store->append($id, ['l'], $make());

        self::assertSame('[{"in":['.$json.'],"box":{"__class":"'.addslashes(Box::class).'","content":'.$json.'}}]', $this->raw($id, 'v'));
        self::assertEquals(['in' => [$read], 'box' => new Box($read)], $store->get($id, ['v']));
        self::assertSame([$read], $store->get($id, ['l']));
    }

    public function testTheValuesInsideFollowTheSameRules(): void
    {
        $store = $this->store();
        $id = self::id();
        $date = new \DateTimeImmutable('2026-07-06 12:00:00', new \DateTimeZone('Europe/Vienna'));

        $store->set($id, ['v'], (object) [
            'when' => $date,
            'box' => new Box(1),
            'suit' => Suit::Hearts,
            '__class' => 'mine',
            'bytes' => "\xff",
            'list' => new \ArrayObject([new \ArrayObject(), (object) []]),
        ]);

        $stored = $this->stored($id, 'v');
        self::assertIsArray($stored);
        self::assertSame('mine', $stored['___class'] ?? null, 'the application\'s "__class" is escaped');
        self::assertArrayNotHasKey('__class', $stored, 'no class name is stored for the data object');
        self::assertEquals([
            'when' => $date,
            'box' => new Box(1),
            'suit' => Suit::Hearts,
            '__class' => 'mine',
            'bytes' => "\xff",
            'list' => [[], []],
        ], $store->get($id, ['v']));
    }

    public function testAMapReadBackIsWrittenBackAsItWas(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['v'], new \ArrayObject(['__class' => 'mine', 'x' => 1]));
        $before = $this->raw($id, 'v');

        $store->set($id, ['v'], $store->get($id, ['v']));

        self::assertSame($before, $this->raw($id, 'v'));
    }

    /**
     * @return iterable<string, array{\Closure(): object, list<string>}>
     */
    public static function dataObjectsHoldingARefusedObject(): iterable
    {
        yield 'a stdClass' => [static fn (): object => (object) ['ok' => 1, 'bad' => new \DateTimeZone('UTC')], ['v', 'bad']];
        yield 'an ArrayObject' => [static fn (): object => new \ArrayObject([1, ['bad' => new \DateTimeZone('UTC')]]), ['v', '1', 'bad']];
        yield 'a JsonSerializable object' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return ['bad' => new \DateTimeZone('UTC')];
            }
        }, ['v', 'bad']];
        yield 'a JsonSerializable object answering a refused one' => [static fn (): object => new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return new \DateTimeZone('UTC');
            }
        }, ['v']];
    }

    /**
     * @param \Closure(): object $make
     * @param list<string>       $path
     */
    #[DataProvider('dataObjectsHoldingARefusedObject')]
    public function testAnObjectInsideThatTheStoreRefusesRefusesTheWrite(\Closure $make, array $path): void
    {
        $spy = Connection::connect(new SpyRedis());

        try {
            $this->store(redis: $spy)->set(self::id(), ['v'], $make());
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertSame($path, $e->path);
            self::assertSame(\DateTimeZone::class, $e->class);
        }

        self::assertSame([], $spy->commands, 'nothing was sent');
    }

    /**
     * A path write goes into a stored data object as into the array it
     * holds: into an empty one or a map, and not into a list.
     */
    public function testAPathWritesIntoAStoredDataObjectAsIntoItsArray(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['empty'], new \stdClass());
        $store->set($id, ['map'], new \ArrayObject(['a' => 1]));
        $store->set($id, ['list'], new \ArrayObject([1, 2]));
        $store->set($id, ['plain'], [1, 2]);

        $store->set($id, ['empty', 'a'], 1);
        $store->set($id, ['map', 'b'], 2);

        self::assertSame(['a' => 1], $store->get($id, ['empty']));
        self::assertSame(['a' => 1, 'b' => 2], $store->get($id, ['map']));

        foreach (['list', 'plain'] as $key) {
            try {
                $store->set($id, [$key, '2'], 3);
                self::fail('a path write into the list at '.$key);
            } catch (PathConflictException) {
                // a list holds no keys
            }

            self::assertSame([1, 2], $store->get($id, [$key]));
        }
    }

    public function testADataObjectCountsTowardsTheDepthLimit(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $value = new \ArrayObject([null]);

        // one object a level: with the path's own, one level more than a document holds
        for ($level = 1; $level < RedisJsonSessionStore::MAX_DEPTH; ++$level) {
            $value = new \ArrayObject([$value]);
        }

        try {
            $this->store(redis: $spy)->set(self::id(), ['v'], $value);
            self::fail('stored');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('levels deep', $e->getMessage());
        }

        self::assertSame([], $spy->commands, 'nothing was sent');
    }

    public function testObjectsThatAnswerEachOtherEndAtTheDepthLimit(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $loop = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                return clone $this;
            }
        };

        try {
            $this->store(redis: $spy)->set(self::id(), ['v'], $loop);
            self::fail('stored');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('levels deep', $e->getMessage());
        }

        self::assertSame([], $spy->commands, 'nothing was sent');
    }

    public function testAStorableObjectIsStoredThroughItsInterfaceNotAsData(): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['v'], new Ticket('A1'));

        self::assertSame(['__class' => Ticket::class, 'code' => 'A1'], $this->stored($id, 'v'));
        self::assertEquals(new Ticket('A1'), $store->get($id, ['v']));
    }

    public function testAConverterOfADataClassIsAskedFirst(): void
    {
        $converter = new class implements ConverterInterface {
            public function getClasses(): array
            {
                return [\ArrayObject::class => true];
            }

            public function toSession(object $object): array
            {
                return $object instanceof \ArrayObject ? ['entries' => $object->getArrayCopy()] : throw new \InvalidArgumentException('no ArrayObject');
            }

            public function fromSession(string $class, array $data): object
            {
                return new \ArrayObject(\is_array($data['entries'] ?? null) ? $data['entries'] : throw new \InvalidArgumentException('no entries'));
            }
        };
        $store = $this->store(converters: [$converter]);
        $id = self::id();

        $store->set($id, ['v'], new \ArrayObject(['a' => 1]));

        self::assertSame(['__class' => \ArrayObject::class, 'entries' => ['a' => 1]], $this->stored($id, 'v'));
        self::assertEquals(new \ArrayObject(['a' => 1]), $store->get($id, ['v']));
    }

    public function testADateAndAnEnumCaseAreStoredAsSuchEvenWhenJsonSerializable(): void
    {
        $store = $this->store();
        $id = self::id();
        $date = new JsonDate('2026-07-06 12:00:00', new \DateTimeZone('UTC'));

        $store->set($id, ['date'], $date);
        $store->set($id, ['suit'], JsonSuit::Clubs);

        self::assertSame(\DateTimeImmutable::class, $this->stored($id, 'date', '__class'));
        self::assertEquals(\DateTimeImmutable::createFromInterface($date), $store->get($id, ['date']));
        self::assertSame(['__class' => JsonSuit::class, 'case' => 'Clubs'], $this->stored($id, 'suit'));
        self::assertSame(JsonSuit::Clubs, $store->get($id, ['suit']));
    }

    /**
     * The JSON the document holds at a top-level key, as RedisJSON answers
     * it: a list of the one match.
     */
    private function raw(string $id, string $key): mixed
    {
        return $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$.'.$key);
    }
}
