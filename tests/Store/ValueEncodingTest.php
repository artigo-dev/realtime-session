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
 * What a value is stored as and comes back as, and which paths address it.
 */
final class ValueEncodingTest extends StoreTestCase
{
    /**
     * @return iterable<string, array{mixed}>
     */
    public static function jsonValues(): iterable
    {
        yield 'int' => [42];
        yield 'negative int' => [-7];
        yield 'largest int' => [\PHP_INT_MAX];
        yield 'float' => [1.5];
        yield 'float with no fraction' => [1.0];
        yield 'negative zero' => [-0.0];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'unicode string' => ['täxt ✓ 日本 🙂'];
        yield 'string with controls' => ["line\nbreak\ttab\0nul"];
        yield 'list' => [[1, 'two', 3.0, null, false]];
        yield 'empty array' => [[]];
        yield 'map' => [['x' => 'y', 'n' => 1]];
        yield 'map with int keys' => [[3 => 'c', 7 => 'g']];
        yield 'nested maps' => [['a' => ['b' => ['c' => ['d' => [1, ['e' => 'f']]]]]]];
    }

    #[DataProvider('jsonValues')]
    public function testAJsonValueComesBackAsItWasStored(mixed $value): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['v'], $value);

        self::assertSame($value, $store->get($id, ['v']));
        self::assertSame(['v' => $value], $store->all($id));
    }

    public function testMapsAndListsAreStoredAsJsonAndAddressable(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['ns'], ['user' => ['id' => 18, 'roles' => ['admin']]]);

        self::assertSame(['user' => ['id' => 18, 'roles' => ['admin']]], $this->document($id)['ns'] ?? null);
        self::assertSame(18, $store->get($id, ['ns', 'user', 'id']));
        self::assertSame(['admin'], $store->get($id, ['ns', 'user', 'roles']));
    }

    public function testAStringThatIsNotUtf8IsAStoredLeaf(): void
    {
        $store = $this->store();
        $id = self::id();
        $binary = "\x00\x01\xff\xfe";

        $store->set($id, ['token'], $binary);
        $store->set($id, ['ns'], ['raw' => $binary, 'text' => 'plain']);

        self::assertSame($binary, $store->get($id, ['token']));
        self::assertSame($binary, $store->get($id, ['ns', 'raw']), 'the map around it stays addressable');
        self::assertSame(['raw' => $binary, 'text' => 'plain'], $store->get($id, ['ns']));
        $stored = $this->document($id)['token'] ?? null;
        self::assertIsString($stored);
        self::assertStringStartsWith(RedisJsonSessionStore::LEAF_MARKER, $stored);
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function objects(): iterable
    {
        yield 'DateTimeImmutable' => [new \DateTimeImmutable('2026-07-06 12:00:00', new \DateTimeZone('Europe/Vienna')), 'timezone'];
        yield 'an enum case' => [Suit::Hearts, 'case'];
        yield 'class of an application' => [new Wallet('first', [new Money(1, 'EUR'), new Money(2, 'USD')]), 'owner'];
    }

    #[DataProvider('objects')]
    public function testAnObjectIsAStoredMapAndComesBackAsItsClass(object $object, string $field): void
    {
        $store = $this->store();
        $id = self::id();

        $store->set($id, ['o'], $object);
        $store->set($id, ['ns'], ['inside' => $object]);
        $store->append($id, ['list'], $object);

        $read = $store->get($id, ['o']);
        self::assertInstanceOf($object::class, $read);
        self::assertEquals($object, $read);
        self::assertEquals($object, $store->get($id, ['ns', 'inside']));
        self::assertEquals([$object], $store->get($id, ['list']));
        self::assertTrue($store->has($id, ['o', $field]), 'a field is addressable inside');
        self::assertSame($object::class, $this->stored($id, 'o', '__class'));
    }

    public function testAFloatJsonCannotHoldIsAStoredLeaf(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['inf'], \INF);
        $store->set($id, ['-inf'], -\INF);
        $store->set($id, ['nan'], \NAN);

        self::assertSame(\INF, $store->get($id, ['inf']));
        self::assertSame(-\INF, $store->get($id, ['-inf']));
        $nan = $store->get($id, ['nan']);
        self::assertIsFloat($nan);
        self::assertNan($nan);
    }

    /**
     * @return iterable<string, array{\Closure(): mixed, list<string>}>
     */
    public static function keysThatAreNotUtf8(): iterable
    {
        yield 'a map' => [static fn (): array => ["\xff" => 1, 'ok' => 2], ['m']];
        yield 'a map in a map' => [static fn (): array => ['ok' => ['in' => ["a\xff" => 1]]], ['m', 'ok', 'in']];
        yield 'a map in a list' => [static fn (): array => [['a' => 1], ["\xc3" => 1]], ['m', '1']];
        yield 'a map holding a map with such a key' => [static fn (): array => ["\xfe" => ["\xff" => 1]], ['m']];
        yield 'a stdClass' => [static fn (): object => (object) ["\xff" => 1], ['m']];
        yield 'an ArrayObject' => [static fn (): object => new \ArrayObject(['ok' => ["\xff" => 1]]), ['m', 'ok']];
    }

    /**
     * A JSON object holds UTF-8 keys only, and the map's other forms grew
     * with each level: such a map is refused, naming where it sits, and
     * nothing is sent.
     *
     * @param \Closure(): mixed $make
     * @param list<string>      $path
     */
    #[DataProvider('keysThatAreNotUtf8')]
    public function testAMapWithAKeyThatIsNotUtf8IsRefusedBeforeAnythingIsSent(\Closure $make, array $path): void
    {
        $id = self::id();
        $this->store()->set($id, ['kept'], 1);
        $before = $this->document($id);
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy);

        foreach ([static fn () => $store->set($id, ['m'], $make()), static fn () => $store->append($id, ['m'], $make())] as $index => $write) {
            try {
                $write();
                self::fail('write '.$index.' went ahead');
            } catch (UnstorableValueException $e) {
                self::assertSame($path, $e->path, 'write '.$index);
                self::assertSame('array', $e->class);
                self::assertStringStartsWith('The map at ', $e->getMessage());
                self::assertMatchesRegularExpression('/: its key "(?:a)?\\\\x(?:FF|FE|C3)" is not UTF-8\.$/', $e->getMessage());
            }
        }

        self::assertSame([], $spy->commands, 'nothing was sent');
        self::assertSame($before, $this->document($id));
    }

    public function testTheKeyIsShownWithEveryByteThatIsNoCharacterEscaped(): void
    {
        $key = "caf\xc3\xa9 \\ \xff\x01\xe2\x82";

        try {
            $this->store()->set(self::id(), ['m'], [$key => 1]);
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertSame('The map at ["m"] cannot be stored in the session: its key "café \\\\ \xFF\x01\xE2\x82" is not UTF-8.', $e->getMessage());
        }

        try {
            $this->store()->set(self::id(), ['m'], [str_repeat('a', 70)."\xff" => 1]);
            self::fail('stored');
        } catch (UnstorableValueException $e) {
            self::assertStringContainsString('its key "'.str_repeat('a', 64).'..." is not UTF-8', $e->getMessage(), 'cut after 64 bytes');
        }
    }

    /**
     * A leaf of a map form, which the store does not write, reads back as
     * the string it is: no map, and no object inside it, is built.
     */
    public function testAMapLeafInADocumentReadsBackAsItsString(): void
    {
        $id = self::id();
        $entry = ['__class' => \DateTimeImmutable::class, 'time' => '2026-07-06T12:00:00.000000+02:00', 'timezone' => '+02:00'];
        $leaf = RedisJsonSessionStore::LEAF_MARKER.'a:'.json_encode([[base64_encode("\xff"), 1], ['b2s=', $entry]], \JSON_THROW_ON_ERROR);
        $this->plantDocument($id, json_encode(['m' => $leaf, 'in' => ['m' => $leaf]], \JSON_THROW_ON_ERROR));
        $store = $this->store();

        self::assertSame($leaf, $store->get($id, ['m']));
        self::assertSame(['m' => $leaf], $store->get($id, ['in']));
        self::assertSame(['m' => $leaf, 'in' => ['m' => $leaf]], $store->all($id));
    }

    /**
     * Only keys are refused: a string value that is not UTF-8 is stored, in
     * a map or a data object too.
     */
    public function testAValueThatIsNotUtf8IsStoredInAMapOrADataObject(): void
    {
        $store = $this->store();
        $id = self::id();
        $binary = "\xff\x00\xfe";

        $store->set($id, ['m'], ['raw' => $binary, 'list' => [$binary]]);
        $store->set($id, ['o'], (object) ['raw' => $binary]);
        $store->set($id, ['a'], new \ArrayObject([$binary]));

        self::assertSame(['raw' => $binary, 'list' => [$binary]], $store->get($id, ['m']));
        self::assertSame(['raw' => $binary], $store->get($id, ['o']));
        self::assertSame([$binary], $store->get($id, ['a']));
    }

    public function testAStringThatLooksLikeALeafComesBackAsItWasWritten(): void
    {
        $store = $this->store();
        $id = self::id();
        $lookalike = RedisJsonSessionStore::LEAF_MARKER.'s:'.base64_encode("forged \xff");

        $store->set($id, ['s'], $lookalike);
        $store->set($id, ['m'], ['s' => $lookalike]);
        $store->append($id, ['l'], $lookalike);

        self::assertSame($lookalike, $store->get($id, ['s']));
        self::assertSame(['s' => $lookalike], $store->get($id, ['m']));
        self::assertSame([$lookalike], $store->get($id, ['l']));
    }

    public function testALeafThatDoesNotRestoreComesBackAsStored(): void
    {
        $store = $this->store();
        $id = self::id();
        $broken = json_encode(['bad64' => RedisJsonSessionStore::LEAF_MARKER.'!!!', 'badPhp' => RedisJsonSessionStore::LEAF_MARKER.base64_encode('not serialized')], \JSON_THROW_ON_ERROR);
        $this->plantDocument($id, $broken);

        self::assertSame(RedisJsonSessionStore::LEAF_MARKER.'!!!', $store->get($id, ['bad64']));
        self::assertSame(RedisJsonSessionStore::LEAF_MARKER.base64_encode('not serialized'), $store->get($id, ['badPhp']));
    }

    public function testASerializedFalseReadsBackAsTheStringItIs(): void
    {
        $id = self::id();
        $leaf = RedisJsonSessionStore::LEAF_MARKER.base64_encode(serialize(false));
        $this->plantDocument($id, json_encode(['f' => $leaf], \JSON_THROW_ON_ERROR));

        self::assertSame($leaf, $this->store()->get($id, ['f']), 'nothing is unserialized');
    }

    public function testAStoredNullIsNotAnAbsentValue(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['n'], null);

        self::assertTrue($store->has($id, ['n']));
        self::assertFalse($store->has($id, ['absent']));
        self::assertSame(['n' => null], $store->all($id));
        self::assertArrayHasKey('n', $this->document($id) ?? []);
    }

    public function testAResourceCannotBeStored(): void
    {
        $resource = fopen('php://memory', 'r');

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->store()->set(self::id(), ['r'], $resource);
        } finally {
            if (\is_resource($resource)) {
                fclose($resource);
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function segments(): iterable
    {
        yield 'plain' => ['plain'];
        yield 'dot' => ['a.b'];
        yield 'dots only' => ['..'];
        yield 'double quote' => ['we"ird'];
        yield 'single quote' => ["it's"];
        yield 'backslash' => ['do\\ted'];
        yield 'backslash before a quote' => ['a\\"b'];
        yield 'lone backslash' => ['\\'];
        yield 'lone quote' => ['"'];
        yield 'brackets' => ['[0]'];
        yield 'closing bracket' => ['a]b'];
        yield 'braces' => ['{tag}'];
        yield 'jsonpath root' => ['$'];
        yield 'wildcard' => ['*'];
        yield 'colon' => ['lock:x'];
        yield 'digits' => ['0'];
        yield 'unicode' => ['ünïcödé ✓ 日本'];
        yield 'empty' => [''];
        yield 'line break' => ["new\nline"];
        yield 'control character' => ["ctl\x01x"];
        yield 'leaf marker' => [RedisJsonSessionStore::LEAF_MARKER];
    }

    #[DataProvider('segments')]
    public function testAnyStringIsASegment(string $segment): void
    {
        $store = $this->store();
        $id = self::id();

        self::assertTrue($store->set($id, ['ns', $segment, 'leaf'], 'v'));

        self::assertSame('v', $store->get($id, ['ns', $segment, 'leaf']));
        self::assertTrue($store->has($id, ['ns', $segment]));
        self::assertSame([$segment => ['leaf' => 'v']], $this->document($id)['ns'] ?? null, 'stored under exactly that key');
        self::assertSame(2, $store->increment($id, [$segment], 2));
        self::assertTrue($store->append($id, ['lists', $segment], 'e'));
        self::assertSame(['e'], $store->take($id, ['lists', $segment]));
        self::assertTrue($store->remove($id, ['ns', $segment]));
        self::assertFalse($store->has($id, ['ns', $segment]));

        $store->lock($id, ['ns', $segment]);
        self::assertTrue($store->set($id, ['ns', $segment], 'locked and written'));
        self::assertFalse($this->exists($this->lockKey($id, ['ns', $segment])), 'the write gave the lock back');
    }

    public function testADottedSegmentIsNotTwoLevels(): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['a.b'], 'one key');
        $store->set($id, ['a', 'b'], 'two levels');

        self::assertSame('one key', $store->get($id, ['a.b']));
        self::assertSame('two levels', $store->get($id, ['a', 'b']));
        self::assertSame(['a.b' => 'one key', 'a' => ['b' => 'two levels']], $store->all($id));
    }

    public function testASegmentThatIsNotUtf8IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store()->set(self::id(), ['ns', "\xff"], 1);
    }

    /**
     * What PHP makes of a numeric map key, as in replace() of an attribute
     * bag, is an integer: the store takes it as its digits.
     */
    public function testAnIntegerSegmentIsTakenAsItsDigits(): void
    {
        $store = $this->store();
        $id = self::id();

        self::assertTrue($store->set($id, ['items', 7], 'seven'));

        self::assertSame('seven', $store->get($id, ['items', '7']));
        self::assertSame('seven', $store->get($id, ['items', 7]));
        self::assertTrue($store->has($id, ['items', 7]));
        self::assertSame(['7' => 'seven'], $this->document($id)['items'] ?? null);
        self::assertSame(1, $store->increment($id, [0]));
        self::assertSame(1, $store->get($id, ['0']));

        $store->lock($id, ['items', 7]);
        self::assertTrue($this->exists($this->lockKey($id, ['items', '7'])), 'one lock for both spellings');
        $store->release($id, ['items', '7']);
        self::assertFalse($this->exists($this->lockKey($id, ['items', '7'])));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function noSegments(): iterable
    {
        yield 'float' => [1.5];
        yield 'null' => [null];
        yield 'true' => [true];
        yield 'list' => [['a']];
    }

    #[DataProvider('noSegments')]
    public function testASegmentThatIsNeitherAStringNorAnIntegerIsRefused(mixed $segment): void
    {
        $this->expectException(\InvalidArgumentException::class);

        /** @var list<string> $path */
        $path = ['items', $segment];
        $this->store()->get(self::id(), $path);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function segmentsWithALeadingSpace(): iterable
    {
        yield 'one space' => [' a'];
        yield 'two spaces' => ['  a'];
        yield 'a space alone' => [' '];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function leadingSpaceCalls(): iterable
    {
        foreach (self::segmentsWithALeadingSpace() as $name => [$segment]) {
            foreach (['set', 'get', 'has', 'getMany', 'remove', 'take', 'increment', 'append', 'lock', 'release'] as $call) {
                yield $call.' with '.$name => [$segment, $call];
            }
        }
    }

    /**
     * RedisJSON drops spaces at the start of a key in a path, so " a" would
     * reach "a".
     */
    #[DataProvider('leadingSpaceCalls')]
    public function testASegmentThatBeginsWithASpaceIsRefusedAndNothingIsSent(string $segment, string $call): void
    {
        $id = self::id();
        $this->store()->set($id, ['ns', 'a'], 'reached');
        $spy = Connection::connect(new SpyRedis());
        $store = $this->store(redis: $spy);
        $path = ['ns', $segment];
        $failure = null;

        try {
            match ($call) {
                'set' => $store->set($id, $path, 1),
                'get' => $store->get($id, $path),
                'has' => $store->has($id, $path),
                'getMany' => $store->getMany($id, [['a'], $path]),
                'remove' => $store->remove($id, $path),
                'take' => $store->take($id, $path),
                'increment' => $store->increment($id, $path),
                'append' => $store->append($id, $path, 'e'),
                'lock' => $store->lock($id, $path),
                default => $store->release($id, $path),
            };
        } catch (\InvalidArgumentException $e) {
            $failure = $e;
        }

        self::assertInstanceOf(\InvalidArgumentException::class, $failure);
        self::assertSame([], $spy->commands);
        self::assertSame(['a' => 'reached'], $this->store()->get($id, ['ns']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherLeadingCharacters(): iterable
    {
        yield 'tab' => ["\ta"];
        yield 'line break' => ["\na"];
        yield 'carriage return' => ["\ra"];
        yield 'no-break space' => ["\u{00A0}a"];
        yield 'ideographic space' => ["\u{3000}a"];
        yield 'byte order mark' => ["\u{FEFF}a"];
        yield 'trailing space' => ['a '];
        yield 'space inside' => ['a b'];
    }

    #[DataProvider('otherLeadingCharacters')]
    public function testEveryOtherCharacterAtTheStartOfASegmentIsKept(string $segment): void
    {
        $store = $this->store();
        $id = self::id();
        $store->set($id, ['ns', 'a'], 'plain');

        self::assertTrue($store->set($id, ['ns', $segment], 'own'));

        self::assertSame('own', $store->get($id, ['ns', $segment]));
        self::assertSame(['a' => 'plain', $segment => 'own'], $this->document($id)['ns'] ?? null);
    }

    public function testAMapWhoseKeysBeginWithASpaceIsStoredAndReadBackWhole(): void
    {
        $store = $this->store();
        $id = self::id();
        $map = [' a' => 1, '  a' => 2, ' ' => 3, 'a' => 4, 'inner' => [' b' => [' c' => 5]]];

        self::assertTrue($store->set($id, ['m'], $map));

        self::assertSame($map, $store->get($id, ['m']));
        self::assertSame(['m' => $map], $store->all($id));
        self::assertSame($map, $this->document($id)['m'] ?? null);
        self::assertSame($map, $store->take($id, ['m']));
    }

    public function testAMetadataKeyThatBeginsWithASpaceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedisJsonSessionStore($this->redis, $this->prefix, metaKey: ' _meta');
    }

    /**
     * A list or a map of $levels levels, its innermost one holding 1.
     *
     * @return array<mixed>
     */
    private static function nested(int $levels, bool $map = false): array
    {
        $value = $map ? ['k' => 1] : [1];

        for ($level = 1; $level < $levels; ++$level) {
            $value = $map ? ['k' => $value] : [$value];
        }

        return $value;
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function nestings(): iterable
    {
        yield 'lists' => [false];
        yield 'maps' => [true];
    }

    #[DataProvider('nestings')]
    public function testAValueExactlyAtTheDepthLimitRoundTrips(bool $map): void
    {
        $store = $this->store();
        $id = self::id();
        $deep = self::nested(RedisJsonSessionStore::MAX_DEPTH - 1, $map);
        $entry = self::nested(RedisJsonSessionStore::MAX_DEPTH - 3, $map);

        self::assertTrue($store->set($id, ['v'], $deep));
        self::assertTrue($store->append($id, ['l', 'm'], $entry));

        self::assertSame($deep, $store->get($id, ['v']));
        self::assertSame([$entry], $store->get($id, ['l', 'm']));
        self::assertSame(['v' => $deep, 'l' => ['m' => [$entry]]], $store->all($id));
    }

    public function testAPathExactlyAtTheDepthLimitRoundTrips(): void
    {
        $store = $this->store();
        $id = self::id();
        $path = array_map(static fn (int $level): string => 'p'.$level, range(1, RedisJsonSessionStore::MAX_DEPTH));

        self::assertTrue($store->set($id, $path, 'deepest'));
        self::assertSame('deepest', $store->get($id, $path));
        self::assertSame(2, $store->increment($id, [...\array_slice($path, 0, -1), 'n'], 2));
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore, string): mixed}>
     */
    public static function writesTooDeep(): iterable
    {
        yield 'a value too deep' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->set($id, ['p', 'v'], self::nested(RedisJsonSessionStore::MAX_DEPTH - 1))];
        yield 'a far too deep value' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->set($id, ['p', 'v'], self::nested(600, true))];
        yield 'a path too deep' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->set($id, ['p', ...array_fill(0, RedisJsonSessionStore::MAX_DEPTH, 'x')], 1)];
        yield 'an increment too deep' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->increment($id, ['p', ...array_fill(0, RedisJsonSessionStore::MAX_DEPTH, 'x')])];
        yield 'an entry too deep' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->append($id, ['p', 'l'], self::nested(RedisJsonSessionStore::MAX_DEPTH - 2))];
    }

    /**
     * @param \Closure(RedisJsonSessionStore, string): mixed $write
     */
    #[DataProvider('writesTooDeep')]
    public function testAWriteTooDeepIsRefusedBeforeItIsSentAndChangesNothing(\Closure $write): void
    {
        $id = self::id();
        $fresh = self::id();
        $this->store()->set($id, ['p'], ['k' => 1]);
        $before = $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$');
        $spy = Connection::connect(new SpyRedis());

        foreach ([$id, $fresh] as $target) {
            try {
                $write($this->store(redis: $spy), $target);
                self::fail('written');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('levels deep', $e->getMessage());
            }
        }

        self::assertSame([], $spy->commands, 'nothing was sent');
        self::assertSame($before, $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$'), 'the parent is as it was');
        self::assertFalse($this->exists($this->documentKey($fresh)), 'no document was created');
    }

    /**
     * Past the store's own check, the server function takes a write that
     * RedisJSON did not store for an error, never for a write.
     */
    public function testTheServerFunctionAnswersAnErrorForAWriteRedisJsonDidNotStore(): void
    {
        $id = self::id();
        $this->store()->set($id, ['p'], ['k' => 1]);
        $before = $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$');
        $value = json_encode(self::nested(RedisJsonSessionStore::MAX_DEPTH - 1), \JSON_THROW_ON_ERROR);

        $this->redis->clearLastError();
        $reply = $this->redis->rawCommand('FCALL', RedisJsonSessionStore::libraryName().'_set', '3', $this->documentKey($id), $this->markKey($id), $this->lockKey($id, []), '0', '0', '60000', '"_meta"', '0', '', $value, '$["p"]', '$["p"]["v"]');

        self::assertFalse($reply);
        self::assertStringContainsString('JSON.SET wrote nothing', (string) $this->redis->getLastError());
        self::assertSame($before, $this->redis->rawCommand('JSON.GET', $this->documentKey($id), '$'));

        // on a new id the document is created first, with its lifetime, so
        // the failure after it leaves none that lives on
        $fresh = self::id();
        $this->redis->clearLastError();
        $reply = $this->redis->rawCommand('FCALL', RedisJsonSessionStore::libraryName().'_set', '3', $this->documentKey($fresh), $this->markKey($fresh), $this->lockKey($fresh, []), '0', '0', '60000', '"_meta"', '0', '', $value, '$["p"]', '$["p"]["v"]');

        self::assertFalse($reply);
        self::assertStringContainsString('JSON.SET wrote nothing', (string) $this->redis->getLastError());
        $ttl = $this->redis->pttl($this->documentKey($fresh));
        self::assertIsInt($ttl);
        self::assertTrue(-2 === $ttl || $ttl > 0, 'no document without a lifetime');
    }
}
