<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Attribute;

use Artigo\Session\Attribute\RealtimeAttributeBag;
use Artigo\Session\Converter\AuthenticationExceptionConverter;
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Note;
use Artigo\Session\Tests\RecordingStore;
use Artigo\Session\Tests\SessionTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Symfony's AttributeBagTest on RealtimeAttributeBag. The data its setUp()
 * hands to initialize() is written to the store instead, under the storage
 * key "_sf".
 *
 * Left out: the cases of AttributeBag's isolation option (its "isolated"
 * cases and testGetDoesNotIsolateValuesByDefault). This bag returns a fresh
 * copy on every read, so a value is never the object that was set, and two
 * reads never return the same object; testValuesAreCopies below says so.
 */
final class AttributeBagTest extends SessionTestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $array = [];

    private RealtimeAttributeBag $bag;

    private RealtimeSessionStorage $sessionStorage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->array = [
            'hello' => 'world',
            'always' => 'be happy',
            'user.login' => 'someone',
            'csrf.token' => [
                'a' => '1234',
                'b' => '4321',
            ],
            'category' => [
                'fishing' => [
                    'first' => 'cod',
                    'second' => 'sole',
                ],
            ],
        ];
        $this->sessionStorage = $this->storage();
        $this->bag = new RealtimeAttributeBag($this->sessionStorage, '_sf');

        foreach ($this->array as $name => $value) {
            $this->bag->set($name, $value);
        }
    }

    public function testInitialize(): void
    {
        $bag = new RealtimeAttributeBag($this->sessionStorage);
        $bag->set('stored', 'value');
        $array = ['should' => 'change'];
        $bag->initialize($array);

        // the bag reads the store, not the array
        self::assertEquals(['stored' => 'value'], $bag->all());
    }

    public function testGetStorageKey(): void
    {
        self::assertEquals('_sf', $this->bag->getStorageKey());
        $attributeBag = new RealtimeAttributeBag($this->sessionStorage, 'test');
        self::assertEquals('test', $attributeBag->getStorageKey());
    }

    public function testGetSetName(): void
    {
        self::assertEquals('attributes', $this->bag->getName());
        $this->bag->setName('foo');
        self::assertEquals('foo', $this->bag->getName());
    }

    #[DataProvider('attributesProvider')]
    public function testHas(string $key, mixed $value, bool $exists): void
    {
        self::assertEquals($exists, $this->bag->has($key));
    }

    #[DataProvider('attributesProvider')]
    public function testGet(string $key, mixed $value): void
    {
        self::assertEquals($value, $this->bag->get($key));
    }

    public function testGetDefaults(): void
    {
        self::assertNull($this->bag->get('user2.login'));
        self::assertEquals('default', $this->bag->get('user2.login', 'default'));
    }

    /**
     * As AttributeBag::get(): the default is for a name that is not set.
     */
    public function testGetOfAStoredNullAnswersNullAndNotTheDefault(): void
    {
        $this->bag->set('nothing', null);

        self::assertTrue($this->bag->has('nothing'));
        self::assertNull($this->bag->get('nothing', 'default'));
        self::assertSame('default', $this->bag->get('missing', 'default'));
    }

    /**
     * Symfony's login page reads the error of a failed login there and takes
     * an error or null, nothing else.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function valuesThatAreNoLoginError(): iterable
    {
        yield 'the map of an error that was not rebuilt' => [['__class' => 'App\Security\GoneException', 'message' => 'm', 'code' => 0]];
        yield 'an empty map' => [[]];
        yield 'text' => ['Invalid credentials.'];
        yield 'a number' => [0];
        yield 'false' => [false];
    }

    #[DataProvider('valuesThatAreNoLoginError')]
    public function testAStoredLoginErrorThatIsNoErrorReadsAsNotSet(mixed $value): void
    {
        $this->bag->set('_security.last_error', $value);
        $this->bag->set('_security.last_error.kept', $value);

        self::assertNull($this->bag->get('_security.last_error'));
        self::assertSame('default', $this->bag->get('_security.last_error', 'default'));
        self::assertTrue($this->bag->has('_security.last_error'), 'it is still there');
        self::assertSame($value, $this->bag->all()['_security.last_error'] ?? null);
        self::assertSame($value, $this->bag->get('_security.last_error.kept'), 'another name answers it');
        self::assertSame($value, $this->bag->remove('_security.last_error'));
        self::assertFalse($this->bag->has('_security.last_error'));
    }

    public function testAStoredLoginErrorAndAStoredNullAreAnsweredAsTheyAre(): void
    {
        $store = new RedisJsonSessionStore($this->redis, $this->prefix, 60, converters: [new AuthenticationExceptionConverter()]);
        $bag = new RealtimeAttributeBag($this->storage($store));

        $bag->set('_security.last_error', new BadCredentialsException('The presented password is invalid.'));
        $error = $bag->get('_security.last_error', 'default');
        $bag->set('_security.last_error', null);

        self::assertInstanceOf(BadCredentialsException::class, $error);
        self::assertSame('The presented password is invalid.', $error->getMessage());
        self::assertNull($bag->get('_security.last_error', 'default'));
    }

    public function testSymfonysLoginPageReadsADamagedErrorAsNoneAndRemovesIt(): void
    {
        $session = $this->session();
        $session->set('_security.last_error', ['message' => 'm']);
        $request = new Request();
        $request->setSession($session);
        $requests = new RequestStack();
        $requests->push($request);
        $utils = new AuthenticationUtils($requests);

        self::assertNull($utils->getLastAuthenticationError(false));
        self::assertTrue($session->has('_security.last_error'), 'kept when the page asks to keep it');
        self::assertNull($utils->getLastAuthenticationError());
        self::assertFalse($session->has('_security.last_error'), 'removed as it is read');
    }

    public function testTheNameIsTheOneSymfonysSecurityUses(): void
    {
        self::assertSame(SecurityRequestAttributes::AUTHENTICATION_ERROR, new \ReflectionClassConstant(RealtimeAttributeBag::class, 'LAST_ERROR')->getValue());
    }

    #[DataProvider('attributesProvider')]
    public function testSet(string $key, mixed $value): void
    {
        $this->bag->set($key, $value);
        self::assertEquals($value, $this->bag->get($key));
    }

    public function testAll(): void
    {
        self::assertEquals($this->array, $this->bag->all());

        $this->bag->set('hello', 'everyone');
        $array = $this->array;
        $array['hello'] = 'everyone';
        self::assertEquals($array, $this->bag->all());
    }

    public function testReplace(): void
    {
        $array = [];
        $array['name'] = 'someone';
        $array['foo.bar'] = 'beep';
        $this->bag->replace($array);
        self::assertEquals($array, $this->bag->all());
        self::assertNull($this->bag->get('hello'));
        self::assertNull($this->bag->get('always'));
        self::assertNull($this->bag->get('user.login'));
    }

    public function testRemove(): void
    {
        self::assertEquals('world', $this->bag->get('hello'));
        $this->bag->remove('hello');
        self::assertNull($this->bag->get('hello'));

        self::assertEquals('be happy', $this->bag->get('always'));
        $this->bag->remove('always');
        self::assertNull($this->bag->get('always'));

        self::assertEquals('someone', $this->bag->get('user.login'));
        $this->bag->remove('user.login');
        self::assertNull($this->bag->get('user.login'));
    }

    public function testClear(): void
    {
        $this->bag->clear();
        self::assertEquals([], $this->bag->all());
    }

    /**
     * @return list<array{string, mixed, bool}>
     */
    public static function attributesProvider(): array
    {
        return [
            ['hello', 'world', true],
            ['always', 'be happy', true],
            ['user.login', 'someone', true],
            ['csrf.token', ['a' => '1234', 'b' => '4321'], true],
            ['category', ['fishing' => ['first' => 'cod', 'second' => 'sole']], true],
            ['user2.login', null, false],
            ['never', null, false],
            ['bye', null, false],
            ['bye/for/now', null, false],
        ];
    }

    public function testGetIterator(): void
    {
        $i = 0;

        foreach ($this->bag as $key => $val) {
            self::assertEquals($this->array[$key], $val);
            ++$i;
        }

        self::assertEquals(\count($this->array), $i);
    }

    public function testCount(): void
    {
        self::assertCount(\count($this->array), $this->bag);
    }

    public function testNumericKeysAreExposedAsStrings(): void
    {
        $bag = new RealtimeAttributeBag($this->sessionStorage);
        $bag->set('123', 'foo');
        $bag->set('bar', 'baz');

        $keys = [];

        foreach ($bag as $key => $value) {
            $keys[] = $key;
        }

        self::assertSame(['123', 'bar'], $keys);
        self::assertSame(['123', 'bar'], $bag->keys());
    }

    public function testValuesAreCopies(): void
    {
        $object = new Note('bar');
        $this->bag->set('obj', $object);
        $object->text = 'baz';

        $copy = $this->bag->get('obj');
        self::assertInstanceOf(Note::class, $copy);
        self::assertSame('bar', $copy->text);
        self::assertNotSame($copy, $this->bag->get('obj'));

        $copy->text = 'changed';
        self::assertEquals(new Note('bar'), $this->bag->get('obj'));
    }

    public function testNamesAreTakenWhole(): void
    {
        $this->bag->set('a.b', 1);
        $this->bag->set('a"b\\c[0]', 2);
        $this->bag->set('$..x', 3);

        self::assertSame(1, $this->bag->get('a.b'));
        self::assertSame(2, $this->bag->get('a"b\\c[0]'));
        self::assertSame(3, $this->bag->get('$..x'));
        self::assertSame(1, $this->storedAttributes($this->sessionStorage->getId(), '_sf')['a.b'] ?? null);
    }

    public function testRemoveReturnsTheOldValue(): void
    {
        self::assertSame('world', $this->bag->remove('hello'));
        self::assertNull($this->bag->remove('hello'));
    }

    public function testClearReturnsWhatWasThere(): void
    {
        self::assertEquals($this->array, $this->bag->clear());
        self::assertSame([], $this->bag->clear());
    }

    public function testEachOperationIsOneCallOfTheStore(): void
    {
        $id = $this->sessionStorage->getId();
        $store = new RecordingStore($this->store());
        $storage = $this->storage($store);
        $storage->setId($id);
        $bag = new RealtimeAttributeBag($storage, '_sf');
        $storage->start();
        self::assertSame(['touch'], $store->drain());

        self::assertSame('world', $bag->get('hello'));
        self::assertSame(['get'], $store->drain());

        $bag->set('hello', 'again');
        self::assertSame(['set'], $store->drain());

        self::assertTrue($bag->has('hello'));
        self::assertSame(['has'], $store->drain());

        self::assertSame('again', $bag->remove('hello'));
        self::assertSame(['take'], $store->drain());
    }

    public function testReplaceWritesNothingWhileAnotherRequestHoldsTheBag(): void
    {
        $id = $this->sessionStorage->getId();
        // as another request's replace() holds it
        $other = $this->store();
        $other->lock($id, ['_sf']);
        $storage = $this->storage($this->store(lockTtlMs: 100));
        $storage->setId($id);
        $bag = new RealtimeAttributeBag($storage, '_sf');

        try {
            $bag->replace(['name' => 'someone']);
            self::fail('replace() wrote while another request held the bag');
        } catch (StoreException) {
        }

        self::assertEquals($this->array, $this->storedAttributes($id, '_sf'));
    }

    /**
     * The bag stays locked from the removal to the last write: another
     * request's replace() in between is refused, and the bag holds what the
     * first one wrote and nothing else.
     */
    public function testAReplaceBetweenTheStepsOfAnotherIsRefused(): void
    {
        $id = $this->sessionStorage->getId();
        $store = new RecordingStore($this->store());
        $storage = $this->storage($store);
        $storage->setId($id);
        $bag = new RealtimeAttributeBag($storage, '_sf');
        $refused = [];
        $store->after = function (string $call) use ($id, &$refused): void {
            $other = $this->storage($this->store(lockTtlMs: 100));
            $other->setId($id);

            try {
                (new RealtimeAttributeBag($other, '_sf'))->replace(['other' => $call]);
            } catch (LockException) {
                $refused[] = $call;
            }
        };

        $bag->replace(['first' => 1, 'second' => 2]);

        self::assertSame(['remove', 'set', 'set'], $refused);
        self::assertSame(['first' => 1, 'second' => 2], $this->storedAttributes($id, '_sf'));
    }

    /**
     * @param \Closure(RealtimeAttributeBag): mixed $operation
     */
    #[DataProvider('operationsOnAPath')]
    public function testAnEmptyPathIsRefused(\Closure $operation): void
    {
        try {
            $operation($this->bag);
            self::fail('the empty path was taken');
        } catch (\InvalidArgumentException) {
        }

        self::assertEquals($this->array, $this->storedAttributes($this->sessionStorage->getId(), '_sf'));
    }

    /**
     * @param \Closure(RealtimeAttributeBag): mixed $operation
     */
    #[DataProvider('operationsOnAPath')]
    public function testAnEmptyPathIsRefusedOnAnEndedIdAndOnAnUnknownOne(\Closure $operation): void
    {
        $ended = $this->sessionStorage->getId();
        $this->session($ended)->invalidate();

        foreach ([$ended, self::unusedId()] as $id) {
            $storage = $this->storage();
            $storage->setId($id);
            $bag = new RealtimeAttributeBag($storage, '_sf');

            try {
                $operation($bag);
                self::fail('the empty path was taken');
            } catch (\InvalidArgumentException) {
            }

            self::assertSame($id, $storage->getId(), 'no id was issued');
        }
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeAttributeBag): mixed}>
     */
    public static function operationsOnAPath(): iterable
    {
        yield 'update' => [static fn (RealtimeAttributeBag $bag): mixed => $bag->update([], static fn (): string => 'replaced')];
        yield 'increment' => [static fn (RealtimeAttributeBag $bag): mixed => $bag->increment([])];
        yield 'append' => [static function (RealtimeAttributeBag $bag): mixed {
            $bag->append([], 'entry');

            return null;
        }];
        yield 'getLocked' => [static fn (RealtimeAttributeBag $bag): mixed => $bag->getLocked([])];
        yield 'release' => [static function (RealtimeAttributeBag $bag): mixed {
            $bag->release([]);

            return null;
        }];
    }
}
