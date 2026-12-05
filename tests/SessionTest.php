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
use Artigo\Session\Flash\RealtimeFlashBag;
use Artigo\Session\RealtimeSession;
use Artigo\Session\Storage\RealtimeSessionStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\SessionBagProxy;
use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

/**
 * Symfony's SessionTest, on RealtimeSession and its storage.
 *
 * Left out: the cases of AttributeBag's deprecation of changes saved without
 * set(); this session saves nothing at the end, so such a change is never
 * saved, and a case below checks that save() reports nothing.
 */
final class SessionTest extends SessionTestCase
{
    private RealtimeSessionStorage $storage;

    private RealtimeSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = $this->storage(name: 'MOCKSESSID');
        $this->session = new RealtimeSession($this->storage, new RealtimeAttributeBag($this->storage), new RealtimeFlashBag($this->storage));
    }

    public function testStart(): void
    {
        self::assertEquals('', $this->session->getId());
        self::assertTrue($this->session->start());
        self::assertNotEquals('', $this->session->getId());
    }

    public function testIsStarted(): void
    {
        self::assertFalse($this->session->isStarted());
        $this->session->start();
        self::assertTrue($this->session->isStarted());
    }

    public function testSetId(): void
    {
        // an id the store holds a session for; an unknown one is not taken over
        $id = $this->liveId();

        self::assertEquals('', $this->session->getId());
        $this->session->setId($id);
        $this->session->start();
        self::assertEquals($id, $this->session->getId());
    }

    public function testSetIdAfterStart(): void
    {
        $this->session->start();
        $id = $this->session->getId();

        $e = null;

        try {
            $this->session->setId($id);
        } catch (\Exception $e) {
        }

        self::assertNull($e);

        try {
            $this->session->setId(self::unusedId());
        } catch (\Exception $e) {
        }

        self::assertInstanceOf(\LogicException::class, $e);
    }

    public function testSetName(): void
    {
        self::assertEquals('MOCKSESSID', $this->session->getName());
        $this->session->setName('session.test.com');
        $this->session->start();
        self::assertEquals('session.test.com', $this->session->getName());
    }

    public function testGet(): void
    {
        // tests defaults
        self::assertNull($this->session->get('foo'));
        self::assertEquals(1, $this->session->get('foo', 1));
    }

    #[DataProvider('setProvider')]
    public function testSet(string $key, mixed $value): void
    {
        $this->session->set($key, $value);
        self::assertEquals($value, $this->session->get($key));
    }

    #[DataProvider('setProvider')]
    public function testHas(string $key, mixed $value): void
    {
        $this->session->set($key, $value);
        self::assertTrue($this->session->has($key));
        self::assertFalse($this->session->has($key.'non_value'));
    }

    public function testReplace(): void
    {
        $this->session->replace(['happiness' => 'be good', 'symfony' => 'awesome']);
        self::assertEquals(['happiness' => 'be good', 'symfony' => 'awesome'], $this->session->all());
        $this->session->replace([]);
        self::assertEquals([], $this->session->all());
    }

    /**
     * @param array<string, mixed> $result
     */
    #[DataProvider('setProvider')]
    public function testAll(string $key, mixed $value, array $result): void
    {
        $this->session->set($key, $value);
        self::assertEquals($result, $this->session->all());
    }

    #[DataProvider('setProvider')]
    public function testClear(string $key, mixed $value): void
    {
        $this->session->set('hi', 'everyone');
        $this->session->set($key, $value);
        $this->session->clear();
        self::assertEquals([], $this->session->all());
    }

    /**
     * @return list<array{string, string, array<string, string>}>
     */
    public static function setProvider(): array
    {
        return [
            ['foo', 'bar', ['foo' => 'bar']],
            ['foo.bar', 'too much beer', ['foo.bar' => 'too much beer']],
            ['great', 'symfony is great', ['great' => 'symfony is great']],
        ];
    }

    #[DataProvider('setProvider')]
    public function testRemove(string $key, mixed $value): void
    {
        $this->session->set('hi.world', 'have a nice day');
        $this->session->set($key, $value);
        $this->session->remove($key);
        self::assertEquals(['hi.world' => 'have a nice day'], $this->session->all());
    }

    public function testInvalidate(): void
    {
        $this->session->set('invalidate', 123);
        $this->session->invalidate();
        self::assertEquals([], $this->session->all());
    }

    public function testMigrate(): void
    {
        $this->session->set('migrate', 321);
        $this->session->migrate();
        self::assertEquals(321, $this->session->get('migrate'));
    }

    public function testMigrateDestroy(): void
    {
        $this->session->set('migrate', 333);
        $this->session->migrate(true);
        self::assertEquals(333, $this->session->get('migrate'));
    }

    public function testSave(): void
    {
        $this->session->start();
        $this->session->save();

        self::assertFalse($this->session->isStarted());
    }

    public function testGetId(): void
    {
        self::assertEquals('', $this->session->getId());
        $this->session->start();
        self::assertNotEquals('', $this->session->getId());
    }

    public function testGetFlashBag(): void
    {
        self::assertInstanceOf(FlashBagInterface::class, $this->session->getFlashBag());
    }

    public function testGetIterator(): void
    {
        $attributes = ['hello' => 'world', 'symfony' => 'rocks'];

        foreach ($attributes as $key => $val) {
            $this->session->set($key, $val);
        }

        $i = 0;

        foreach ($this->session as $key => $val) {
            self::assertEquals($attributes[$key], $val);
            ++$i;
        }

        self::assertEquals(\count($attributes), $i);
    }

    public function testGetCount(): void
    {
        $this->session->set('hello', 'world');
        $this->session->set('symfony', 'rocks');

        self::assertCount(2, $this->session);
    }

    public function testGetMeta(): void
    {
        self::assertInstanceOf(MetadataBag::class, $this->session->getMetadataBag());
    }

    public function testIsEmpty(): void
    {
        self::assertTrue($this->session->isEmpty());

        $this->session->set('hello', 'world');
        self::assertFalse($this->session->isEmpty());

        $this->session->remove('hello');
        self::assertTrue($this->session->isEmpty());

        $flash = $this->session->getFlashBag();
        $flash->set('hello', 'world');
        self::assertFalse($this->session->isEmpty());

        $flash->get('hello');
        self::assertTrue($this->session->isEmpty());
    }

    public function testGetBagWithBagImplementingGetBag(): void
    {
        $bag = new AttributeBag();
        $bag->setName('foo');

        $storage = $this->storage();
        $storage->registerBag($bag);

        self::assertSame($bag, (new RealtimeSession($storage))->getBag('foo'));
    }

    public function testGetBagWithBagNotImplementingGetBag(): void
    {
        $data = [];
        $usageIndex = null;

        $bag = new AttributeBag();
        $bag->setName('foo');

        $storage = $this->storage();
        $storage->registerBag(new SessionBagProxy($bag, $data, $usageIndex, null));

        self::assertSame($bag, (new RealtimeSession($storage))->getBag('foo'));
    }

    public function testSaveReportsNothingForChangesMadeWithoutCallingSet(): void
    {
        $object = new Note('bar');
        $this->session->set('set_then_changed', $object);
        $object->text = 'baz';

        $this->session->set('nested', ['list' => [new Note()]]);
        $nested = $this->session->get('nested');
        self::assertIsArray($nested);
        self::assertIsArray($nested['list']);
        self::assertInstanceOf(Note::class, $nested['list'][0]);
        $nested['list'][0]->text = 'bar';

        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $this->session->save();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);

        // only what went through set() is stored
        $stored = $this->session->get('set_then_changed');
        self::assertInstanceOf(Note::class, $stored);
        self::assertSame('bar', $stored->text);
        self::assertEquals(['list' => [new Note()]], $this->session->get('nested'));
    }
}
