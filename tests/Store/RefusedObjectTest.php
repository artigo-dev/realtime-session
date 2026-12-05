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
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An object the store has no way to store as data is refused on write, with
 * the path and the class, before anything is sent.
 */
final class RefusedObjectTest extends StoreTestCase
{
    /**
     * @return iterable<string, array{\Closure(): object}>
     */
    public static function unstorableObjects(): iterable
    {
        yield 'a closure' => [static fn (): object => static fn (): int => 1];
        yield 'an anonymous class' => [static fn (): object => new class {
            public int $x = 1;
        }];
        yield 'a class with the methods but not the interface' => [static fn (): object => new Recorder()];
        yield 'an exception' => [static fn (): object => new \RuntimeException('m')];
        yield 'a time zone' => [static fn (): object => new \DateTimeZone('UTC')];
        yield 'an interval' => [static fn (): object => new \DateInterval('P1D')];
        yield 'an iterator over an array' => [static fn (): object => new \ArrayIterator([1])];
        yield 'an object storage' => [static fn (): object => new \SplObjectStorage()];
        yield 'an anonymous date' => [static fn (): object => new class extends \DateTimeImmutable {
        }];
    }

    /**
     * @param \Closure(): object $make
     */
    #[DataProvider('unstorableObjects')]
    public function testAnUnstorableObjectIsRefusedOnEveryWriteBeforeAnythingIsSent(\Closure $make): void
    {
        $object = $make();
        $id = self::id();
        $fresh = self::id();
        $this->store()->set($id, ['ns'], ['kept' => true]);
        $before = $this->document($id);
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy);

        $writes = [
            [['ns', 'v'], static fn (string $target) => $store->set($target, ['ns', 'v'], $object)],
            [['ns', 'v', 'a', 'b', '1'], static fn (string $target) => $store->set($target, ['ns', 'v'], ['a' => ['b' => [1, $object]]])],
            [['ns', 'l'], static fn (string $target) => $store->append($target, ['ns', 'l'], $object)],
            [['ns', 'l', '0'], static fn (string $target) => $store->append($target, ['ns', 'l'], [$object])],
            [['ns', 'box', 'content', 'in'], static fn (string $target) => $store->set($target, ['ns', 'box'], new Box(['in' => $object]))],
            [['ns', 'v'], static fn (string $target) => $store->validate(['ns', 'v'], $object)],
        ];

        foreach ([$id, $fresh] as $target) {
            foreach ($writes as $index => [$path, $write]) {
                try {
                    $write($target);
                    self::fail('write '.$index.' went ahead');
                } catch (UnstorableValueException $e) {
                    self::assertSame($path, $e->path, 'write '.$index);
                    self::assertSame($object::class, $e->class, 'write '.$index);
                    self::assertStringContainsString(json_encode($path, \JSON_THROW_ON_ERROR), $e->getMessage());
                    self::assertStringContainsString(\sprintf('"%s"', $object::class), $e->getMessage());
                }
            }
        }

        self::assertSame([], $spy->commands, 'nothing was sent');
        self::assertSame($before, $this->document($id));
        self::assertFalse($this->exists($this->documentKey($fresh)));
    }

    public function testTheMessageSaysWhatToDo(): void
    {
        try {
            $this->store()->set(self::id(), ['cart'], new Point(1, 2));
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertSame('The object of class "Artigo\Session\Tests\Store\Point" at ["cart"] cannot be stored in the session: give it Artigo\Session\StorableInterface, or register an Artigo\Session\ConverterInterface for it.', $e->getMessage());
        }
    }

    public function testAnAnonymousClassIsRefusedForHavingNoName(): void
    {
        $this->expectException(UnstorableValueException::class);
        $this->expectExceptionMessage('an anonymous class has no name it could be rebuilt by');

        $this->store(converters: [new PointConverter([Shape::class => true])])->set(self::id(), ['v'], new class implements Shape {
        });
    }

    public function testAValueThatHoldsItselfIsRefusedBeforeAnythingIsSent(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $loop = ['x' => 1];
        $loop['self'] = &$loop;

        try {
            $this->store(redis: $spy)->set(self::id(), ['v'], $loop);
            self::fail('stored');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('levels deep', $e->getMessage());
        }

        self::assertSame([], $spy->commands);
    }

    public function testAStoredObjectCountsTowardsTheDepthLimit(): void
    {
        $store = $this->store();
        $value = new Box(null);

        // one box a level: with the path's own, one level more than a document holds
        for ($level = 1; $level < RedisJsonSessionStore::MAX_DEPTH; ++$level) {
            $value = new Box($value);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('levels deep');

        $store->set(self::id(), ['v'], $value);
    }
}
