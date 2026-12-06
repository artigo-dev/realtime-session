<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests;

use Artigo\Session\RealtimeSession;
use Artigo\Session\Store\LockException;
use Artigo\Session\Store\PathConflictException;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\App\Money;
use Artigo\Session\Tests\Store\SpyRedis;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What RealtimeSession adds to Symfony's Session: values below an attribute
 * by path, changes in one step, locks, and isEnded(). Each counts as use.
 */
final class RealtimeSessionTest extends SessionTestCase
{
    /**
     * A value four levels below an attribute.
     */
    private const DEEP = ['a', 'b', 'c', 'd'];

    /**
     * What the README's code about objects takes for granted.
     */
    private const USE_MONEY = 'use '.Money::class.';';

    /**
     * @param \Closure(RealtimeSession): mixed $operation
     */
    #[DataProvider('operations')]
    public function testEachOperationCountsAsUse(\Closure $operation): void
    {
        $reported = 0;
        $storage = $this->storage();
        $storage->setId($this->liveId(['counter' => 1]));
        $session = new RealtimeSession($storage, usageReporter: static function () use (&$reported): void {
            ++$reported;
        });
        $session->start();
        $usageIndex = $session->getUsageIndex();
        $reportedBefore = $reported;

        $operation($session);

        self::assertGreaterThan($usageIndex, $session->getUsageIndex());
        self::assertGreaterThan($reportedBefore, $reported);
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeSession): mixed}>
     */
    public static function operations(): iterable
    {
        yield 'update' => [static fn (RealtimeSession $session): mixed => $session->update('counter', static fn (mixed $counter): int => 2)];
        yield 'increment' => [static fn (RealtimeSession $session): int|float|null => $session->increment('counter')];
        yield 'append' => [static fn (RealtimeSession $session) => $session->append('seen', 'page')];
        yield 'getLocked' => [static fn (RealtimeSession $session): mixed => $session->getLocked('counter')];
        yield 'release' => [static fn (RealtimeSession $session) => $session->release('counter')];
        yield 'isEnded' => [static fn (RealtimeSession $session): bool => $session->isEnded()];
        yield 'isEmpty' => [static fn (RealtimeSession $session): bool => $session->isEmpty()];
        yield 'get' => [static fn (RealtimeSession $session): mixed => $session->get('counter')];
    }

    public function testAskingForTheStorageOrTheIdIsNoUse(): void
    {
        $session = $this->session($this->liveId());
        $session->start();
        $usageIndex = $session->getUsageIndex();

        self::assertSame($session->getStorage()->getId(), $session->getId());
        self::assertSame('PHPSESSID', $session->getName());
        self::assertTrue($session->isStarted());

        self::assertSame($usageIndex, $session->getUsageIndex());
    }

    public function testPathsReachBelowAnAttribute(): void
    {
        $session = $this->session();

        self::assertSame(['x'], $session->update(['cart', 'items'], static fn (mixed $items): array => ['x']));
        self::assertSame(2, $session->increment(['stats', 'visits'], 2));
        self::assertSame(2.5, $session->increment(['stats', 'visits'], 0.5));

        foreach (['a', 'b', 'c'] as $page) {
            $session->append(['history'], $page, 2);
        }

        self::assertSame([
            'cart' => ['items' => ['x']],
            'stats' => ['visits' => 2.5],
            'history' => ['b', 'c'],
        ], $this->storedAttributes($session->getId()));
        self::assertSame(['visits' => 2.5], $session->get('stats'));
    }

    /**
     * The README's example of a value deep inside an attribute, run as it is
     * written: each statement of its code in turn, its answer checked here
     * and against the comment after it, and the attribute it leaves.
     */
    public function testTheReadmeExampleOfADeepValue(): void
    {
        $example = self::readmeExample('### A value deep inside an attribute');
        $checkout = [
            'shipping' => ['address' => ['city' => 'Vienna', 'zip' => '1010']],
            'steps' => ['edits' => ['address' => 1], 'visited' => ['address']],
        ];
        $session = $this->session();

        $answers = self::runAsWritten($session, array_map(static fn (array $line): string => $line['statement'], $example));

        self::assertSame(['Vienna', '1010', 1, null, $checkout], $answers);
        self::assertSame(['checkout' => $checkout], $this->storedAttributes($session->getId()));
        self::assertSame([], $this->locks($session->getId()));

        $commented = array_filter($example, static fn (array $line): bool => null !== $line['comment']);
        self::assertSame([2, 4], array_keys($commented), 'the statements whose answer the README shows');

        foreach ($commented as $index => $line) {
            self::assertSame(eval('return '.$line['comment'].';'), $answers[$index], $line['statement']);
        }
    }

    /**
     * The README's example of changing a stored object, run as it is
     * written after the statement that stores the object: each answer, the
     * one its comment shows, and the JSON it leaves. The README's class is
     * the fixture, letter for letter.
     */
    public function testTheReadmeExampleOfChangingAStoredObject(): void
    {
        $blocks = self::readmeBlocks('### Objects');
        $class = strstr(str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/App/Money.php')), 'final class Money');
        self::assertIsString($class);
        $stores = "\$session->set('price', new Money(1999, 'EUR'));";
        self::assertSame("use Artigo\\Session\\StorableInterface;\n\n".$class."\n".$stores."\n", $blocks[0] ?? null, 'the class and the write the README shows');
        $example = self::readmeExample('### Objects', 1);
        $session = $this->session();

        $answers = self::runAsWritten($session, [$stores, ...array_map(static fn (array $line): string => $line['statement'], $example)], self::USE_MONEY);

        self::assertCount(5, $answers);
        self::assertNull($answers[0]);
        self::assertEquals(new Money(2000, 'EUR'), $answers[1], 'the closure got the object and made the one stored');
        self::assertSame([2500, 2600], [$answers[2], $answers[3]]);
        self::assertEquals(new Money(2600, 'EUR'), $answers[4]);
        $raw = $this->redis->rawCommand('JSON.GET', $this->documentKey($session->getId()), '$._sf2_attributes');
        self::assertSame('[{"price":{"__class":"Artigo\\\\Session\\\\Tests\\\\App\\\\Money","amount":2600,"currency":"EUR"}}]', $raw);
        self::assertSame([], $this->locks($session->getId()));

        $commented = array_filter($example, static fn (array $line): bool => null !== $line['comment']);
        self::assertSame([3], array_keys($commented), 'the statement whose answer the README shows');
        self::assertEquals(eval(self::USE_MONEY.'return '.$example[3]['comment'].';'), $answers[4]);
    }

    /**
     * update() of a stored object as a whole: the closure gets the object,
     * the one it returns is stored through its class, and meanwhile another
     * request's update() of the object, or of a field of it, waits.
     */
    public function testAnUpdateOfAStoredObjectGetsTheObjectAndHoldsUpItsFields(): void
    {
        $id = $this->liveId(['price' => new Money(1999, 'EUR')]);
        // waits 200 ms at most
        $other = $this->session($id, $this->store(lockTtlMs: 100));
        $seen = null;
        $meanwhile = [];

        $changed = $this->session($id)->update('price', static function (mixed $price) use ($other, &$seen, &$meanwhile): Money {
            $seen = $price;
            $writes = [
                'object' => static fn (): mixed => $other->update('price', static fn (): Money => new Money(1, 'USD')),
                'field' => static fn (): mixed => $other->update(['price', 'amount'], static fn (): int => 1),
            ];

            foreach ($writes as $what => $write) {
                try {
                    $write();
                    $meanwhile[$what] = 'written';
                } catch (LockException) {
                    $meanwhile[$what] = 'waited';
                }
            }

            return new Money(2000, 'EUR');
        });

        self::assertEquals(new Money(1999, 'EUR'), $seen);
        self::assertEquals(new Money(2000, 'EUR'), $changed);
        self::assertSame(['object' => 'waited', 'field' => 'waited'], $meanwhile);
        self::assertSame(['__class' => Money::class, 'amount' => 2000, 'currency' => 'EUR'], $this->storedAttributes($id)['price'] ?? null);
        self::assertSame([], $this->locks($id));
        self::assertSame(2001, $other->update(['price', 'amount'], static fn (mixed $amount): mixed => \is_int($amount) ? $amount + 1 : 'no number'), 'the field is free again');
    }

    /**
     * Where a stored object sits: an attribute of its own, or four levels
     * down in maps.
     *
     * @return iterable<string, array{non-empty-list<string>}>
     */
    public static function storedObjects(): iterable
    {
        yield 'an attribute' => [['price']];
        yield 'four levels down' => [['order', 'lines', 'sku-1', 'price']];
    }

    /**
     * update() and increment() by path into a stored object change the one
     * field in the stored map and leave its class name alone; the object
     * reads back rebuilt, with the new field.
     *
     * @param non-empty-list<string> $at
     */
    #[DataProvider('storedObjects')]
    public function testAWriteByPathChangesOneFieldOfAStoredObject(array $at): void
    {
        $id = $this->liveId(self::nested($at, new Money(1999, 'EUR')));
        $session = $this->session($id);

        self::assertSame(2499, $session->update([...$at, 'amount'], static fn (mixed $amount): mixed => \is_int($amount) ? $amount + 500 : 'no number'));
        self::assertSame(2599, $session->increment([...$at, 'amount'], 100));

        self::assertSame(['__class' => Money::class, 'amount' => 2599, 'currency' => 'EUR'], $this->storedAt($id, $at));
        self::assertEquals(self::nested($at, new Money(2599, 'EUR')), [$at[0] => $session->get($at[0])]);
        self::assertEquals(new Money(2599, 'EUR'), $session->getLocked($at));
        $session->release($at);
        self::assertSame([], $this->locks($id));
    }

    /**
     * A write by path goes around the class: a value fromSession() refuses
     * is stored, and the object reads back as its stored map, class name
     * included, with nothing thrown, until a write by path puts back a value
     * the class takes.
     */
    public function testAFieldOfAnotherTypeWrittenByPathLeavesTheObjectAMapUntilItIsRight(): void
    {
        $id = $this->liveId(['price' => new Money(1999, 'EUR')]);
        $session = $this->session($id);
        $map = ['__class' => Money::class, 'amount' => 'lots', 'currency' => 'EUR'];

        self::assertSame('lots', $session->update(['price', 'amount'], static fn (): string => 'lots'));

        self::assertSame($map, $this->storedAttributes($id)['price'] ?? null, 'stored');
        self::assertSame($map, $session->get('price'));
        self::assertSame($map, $session->getLocked('price'));
        $session->release('price');
        self::assertSame(2000, $session->update(['price', 'amount'], static fn (): int => 2000));
        self::assertEquals(new Money(2000, 'EUR'), $session->get('price'));
    }

    /**
     * Each call that takes a path, four levels down, from nothing and onto a
     * map whose other fields stay: what it answers and what it leaves.
     *
     * @return iterable<string, array{array<string, mixed>|null, \Closure(RealtimeSession): mixed, mixed, array<string, mixed>}>
     */
    public static function deepWrites(): iterable
    {
        $kept = static fn (mixed $value): array => ['a' => ['b' => ['c' => ['d' => $value, 'e' => 'kept'], 'f' => 'kept'], 'g' => 'kept']];
        $alone = static fn (mixed $value): array => ['a' => ['b' => ['c' => ['d' => $value]]]];

        yield 'update from nothing' => [null, static fn (RealtimeSession $session): mixed => $session->update(self::DEEP, static fn (mixed $d): string => null === $d ? 'first' : 'stored'), 'first', $alone('first')];
        yield 'update onto a value' => [$kept(1), static fn (RealtimeSession $session): mixed => $session->update(self::DEEP, static fn (mixed $d): mixed => \is_int($d) ? $d + 1 : 'not stored'), 2, $kept(2)];
        yield 'increment from nothing' => [null, static fn (RealtimeSession $session): mixed => $session->increment(self::DEEP, 2), 2, $alone(2)];
        yield 'increment onto a number' => [$kept(1), static fn (RealtimeSession $session): mixed => $session->increment(self::DEEP, 2), 3, $kept(3)];
        yield 'append from nothing' => [null, static function (RealtimeSession $session): mixed {
            $session->append(self::DEEP, 'x', limit: 5);

            return null;
        }, null, $alone(['x'])];
        yield 'append onto a list' => [$kept(['w']), static function (RealtimeSession $session): mixed {
            $session->append(self::DEEP, 'x', limit: 5);

            return null;
        }, null, $kept(['w', 'x'])];
    }

    /**
     * @param array<string, mixed>|null        $attributes
     * @param \Closure(RealtimeSession): mixed $write
     * @param array<string, mixed>             $left
     */
    #[DataProvider('deepWrites')]
    public function testAWriteFourLevelsDownMakesTheLevelsAboveAndKeepsTheirOtherFields(?array $attributes, \Closure $write, mixed $answer, array $left): void
    {
        $session = $this->session(null === $attributes ? '' : $this->liveId($attributes));

        self::assertSame($answer, $write($session));

        self::assertSame($left, $this->storedAttributes($session->getId()));
        self::assertSame($left['a'], $session->get('a'));
        self::assertSame([], $this->locks($session->getId()));
    }

    /**
     * getLocked() holds a value four levels down that is not there yet, and
     * release() gives it back without writing anything.
     */
    public function testGetLockedAndReleaseFourLevelsDownFromNothing(): void
    {
        $session = $this->session();

        self::assertNull($session->getLocked(self::DEEP));
        $id = $session->getId();
        self::assertSame([$this->lockKey($id, self::DEEP)], $this->locks($id));

        $session->release(self::DEEP);

        self::assertSame([], $this->locks($id));
        self::assertNull($this->document($id), 'nothing written');
    }

    /**
     * getLocked() holds a value four levels down that is not there yet:
     * another request's write of it waits, and the update() of the holder
     * makes the levels above it and gives the lock back.
     */
    public function testGetLockedFourLevelsDownFromNothingHoldsTheValueUntilItsWrite(): void
    {
        $id = $this->liveId();
        $session = $this->session($id);

        self::assertNull($session->getLocked(self::DEEP));

        try {
            // waits 200 ms at most
            $this->session($id, $this->store(lockTtlMs: 100))->update(self::DEEP, static fn (): string => 'other');
            self::fail('written while the value was held');
        } catch (LockException) {
        }

        self::assertSame('first', $session->update(self::DEEP, static fn (mixed $d): string => null === $d ? 'first' : 'not stored'));
        self::assertSame([], $this->locks($id));
        self::assertSame(['seed' => 'value', 'a' => ['b' => ['c' => ['d' => 'first']]]], $this->storedAttributes($id));
    }

    /**
     * getLocked() holds a stored value four levels down: another request's
     * write of it waits, and the update() of the holder writes it, gives the
     * lock back and keeps the map's other fields.
     */
    public function testGetLockedFourLevelsDownHoldsTheValueUntilItsWrite(): void
    {
        $id = $this->liveId(['a' => ['b' => ['c' => ['d' => 1, 'e' => 'kept'], 'f' => 'kept'], 'g' => 'kept']]);
        $session = $this->session($id);

        self::assertSame(1, $session->getLocked(self::DEEP));
        self::assertSame([$this->lockKey($id, self::DEEP)], $this->locks($id));

        try {
            // waits 200 ms at most
            $this->session($id, $this->store(lockTtlMs: 100))->update(self::DEEP, static fn (): int => 9);
            self::fail('written while the value was held');
        } catch (LockException) {
        }

        self::assertSame(2, $session->update(self::DEEP, static fn (mixed $d): mixed => \is_int($d) ? $d + 1 : 'not stored'));
        self::assertSame([], $this->locks($id));
        self::assertSame(['a' => ['b' => ['c' => ['d' => 2, 'e' => 'kept'], 'f' => 'kept'], 'g' => 'kept']], $this->storedAttributes($id));
    }

    /**
     * Two fields of one map four levels down are locked apart: a request
     * holding one holds up no write of the other, and every write of its
     * own until it gives it back.
     */
    public function testTwoFieldsOfADeepMapAreLockedApart(): void
    {
        $city = ['checkout', 'shipping', 'address', 'city'];
        $zip = ['checkout', 'shipping', 'address', 'zip'];
        $id = $this->liveId(['checkout' => ['shipping' => ['address' => ['city' => 'Vienna', 'zip' => '1010']]]]);
        $holder = $this->session($id);
        // waits 200 ms at most
        $other = $this->session($id, $this->store(lockTtlMs: 100));

        self::assertSame('Vienna', $holder->getLocked($city));
        self::assertSame('8010', $other->update($zip, static fn (): string => '8010'));

        try {
            $other->update($city, static fn (): string => 'Graz');
            self::fail('written while the field was held');
        } catch (LockException) {
        }

        $holder->release($city);

        self::assertSame('Graz', $other->update($city, static fn (): string => 'Graz'));
        self::assertSame(['checkout' => ['shipping' => ['address' => ['city' => 'Graz', 'zip' => '8010']]]], $this->storedAttributes($id));
    }

    /**
     * While update() changes one field of a map four levels down, another
     * request's update() of a second field goes through at once, and its
     * update() of the same field waits.
     */
    public function testAnUpdateOfADeepFieldHoldsUpThatFieldOnly(): void
    {
        $city = ['checkout', 'shipping', 'address', 'city'];
        $zip = ['checkout', 'shipping', 'address', 'zip'];
        $id = $this->liveId(['checkout' => ['shipping' => ['address' => ['city' => 'Vienna', 'zip' => '1010']]]]);
        // waits 200 ms at most
        $other = $this->session($id, $this->store(lockTtlMs: 100));
        $meanwhile = [];

        $this->session($id)->update($city, static function () use ($other, $city, $zip, &$meanwhile): string {
            $meanwhile['zip'] = $other->update($zip, static fn (): string => '8010');

            try {
                $other->update($city, static fn (): string => 'Linz');
                $meanwhile['city'] = 'written';
            } catch (LockException) {
                $meanwhile['city'] = 'waited';
            }

            return 'Graz';
        });

        self::assertSame(['zip' => '8010', 'city' => 'waited'], $meanwhile);
        self::assertSame([], $this->locks($id));
        self::assertSame(['checkout' => ['shipping' => ['address' => ['city' => 'Graz', 'zip' => '8010']]]], $this->storedAttributes($id));
    }

    /**
     * A value a path cannot go through, and each write by path through it.
     *
     * @return iterable<string, array{array<string, mixed>, list<string>, \Closure(RealtimeSession): mixed}>
     */
    public static function conflicts(): iterable
    {
        $cases = [
            'below a scalar' => [['flag' => true], ['flag', 'x'], ['_sf2_attributes', 'flag']],
            'into a list by an index' => [['rows' => [['n' => 1], ['n' => 2]]], ['rows', '1', 'n'], ['_sf2_attributes', 'rows']],
        ];

        foreach ($cases as $case => [$attributes, $path, $inTheWay]) {
            yield $case.', by update' => [$attributes, $inTheWay, static fn (RealtimeSession $session): mixed => $session->update($path, static fn (): int => 5)];
            yield $case.', by increment' => [$attributes, $inTheWay, static fn (RealtimeSession $session): mixed => $session->increment($path)];
            yield $case.', by append' => [$attributes, $inTheWay, static function (RealtimeSession $session) use ($path): mixed {
                $session->append($path, 'x');

                return null;
            }];
        }
    }

    /**
     * A path through a value that is no map: the write throws, names the
     * value in the way, changes nothing and leaves no lock behind.
     *
     * @param array<string, mixed>             $attributes
     * @param list<string>                     $inTheWay
     * @param \Closure(RealtimeSession): mixed $write
     */
    #[DataProvider('conflicts')]
    public function testAPathThroughAValueThatIsNoMapChangesNothing(array $attributes, array $inTheWay, \Closure $write): void
    {
        $id = $this->liveId($attributes);
        $session = $this->session($id);
        // the read that starts the session marks its use, in another second
        // than the session was made in at times
        $session->start();
        $before = $this->document($id);

        try {
            $write($session);
            self::fail('written through a value that is no map');
        } catch (PathConflictException $e) {
            self::assertSame($inTheWay, $e->path);
        }

        self::assertSame($before, $this->document($id));
        self::assertSame([], $this->locks($id));
        self::assertSame($attributes, $session->all());
    }

    /**
     * Each write by path, with the most keys it takes: a path to a number
     * has 126, one to a list 125, the list being a level of its own.
     *
     * @return iterable<string, array{string, int, mixed, mixed}>
     */
    public static function deepestWrites(): iterable
    {
        yield 'update of a number' => ['update', 126, 1, 1];
        yield 'increment' => ['increment', 126, 1, 1];
        yield 'append to a list' => ['append', 125, null, ['x']];
    }

    /**
     * The deepest write nests 127 levels with the attribute bag's own, all
     * a document holds; with one key more the write throws, writes nothing
     * and leaves no lock behind.
     */
    #[DataProvider('deepestWrites')]
    public function testAWriteNestsAsDeepAsADocumentHoldsAndNoDeeper(string $way, int $keys, mixed $answer, mixed $stored): void
    {
        $id = $this->liveId();
        $session = $this->session($id);
        $path = array_map(static fn (int $level): string => 'k'.$level, range(1, $keys));

        self::assertSame($answer, self::writeBy($session, $way, $path));
        self::assertSame($stored, $this->store()->get($id, ['_sf2_attributes', ...$path]));
        $before = $this->document($id);
        // beside the value just written, not through it
        $deeper = [...\array_slice($path, 0, -1), 'beside', 'below'];

        try {
            self::writeBy($session, $way, $deeper);
            self::fail('written deeper than a document nests');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('The write would nest 128 levels deep; a document holds 127.', $e->getMessage());
        }

        self::assertSame($before, $this->document($id));
        self::assertSame([], $this->locks($id));
    }

    public function testAnEmptyPathIsRefused(): void
    {
        $session = $this->session();

        $this->expectException(\InvalidArgumentException::class);
        $session->update([], static fn (mixed $value): mixed => $value);
    }

    public function testUpdateGivesBackTheLockWhenTheChangeThrows(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $session = $this->session($id);

        try {
            $session->update('counter', static function (mixed $counter): never {
                throw new \DomainException('No change.');
            });
            self::fail('The exception of the change was not thrown.');
        } catch (\DomainException) {
        }

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","counter"]'));
        self::assertSame(1, $this->storedAttributes($id)['counter'] ?? null);
    }

    /**
     * The write after the change throws, as a value in the way of the path
     * makes it: the lock is given back all the same.
     */
    public function testUpdateGivesBackTheLockWhenTheWriteThrows(): void
    {
        $id = $this->liveId(['cart' => 'no map']);
        $session = $this->session($id);

        try {
            $session->update(['cart', 'items'], static fn (mixed $items): array => ['sku-1']);
            self::fail('written below a value in the way');
        } catch (PathConflictException) {
        }

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","cart","items"]'));
        self::assertSame('no map', $this->storedAttributes($id)['cart'] ?? null);
    }

    /**
     * A lock above the path, taken by getLocked() earlier, ran out before the
     * write of an update: the write is refused, and the update's own lock is
     * given back.
     */
    public function testUpdateGivesBackItsLockWhenALockAboveRanOut(): void
    {
        $id = $this->liveId(['cart' => ['items' => []]]);
        $session = $this->session($id, $this->store(lockTtlMs: 200));
        $session->getLocked('cart');
        usleep(300_000);

        try {
            $session->update(['cart', 'items'], static fn (mixed $items): array => ['sku-1']);
            self::fail('written under a lock that ran out');
        } catch (LockException $e) {
            self::assertStringStartsWith('The lock on ["_sf2_attributes","cart"] ran out', $e->getMessage());
        }

        self::assertFalse($this->exists($this->documentKey($id).':lock:["_sf2_attributes","cart","items"]'));
        self::assertSame(['items' => []], $this->storedAttributes($id)['cart'] ?? null);
    }

    /**
     * When the lock cannot be given back either, the change's own exception
     * is the one thrown; the lock expires by itself.
     */
    public function testUpdateThrowsTheChangesExceptionWhenTheLockCannotBeGivenBack(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_release')) {
                throw new \RedisException('read error on connection');
            }
        };
        $session = $this->session($id, new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 3_000));

        try {
            $session->update('counter', static function (mixed $counter): never {
                throw new \DomainException('No change.');
            });
            self::fail('The exception of the change was not thrown.');
        } catch (\DomainException $e) {
            self::assertSame('No change.', $e->getMessage());
        }

        self::assertTrue($this->exists($this->documentKey($id).':lock:["_sf2_attributes","counter"]'), 'left to expire');
        self::assertSame(1, $this->storedAttributes($id)['counter'] ?? null);
    }

    public function testAWriteOfTheLockedValueGivesBackTheLock(): void
    {
        $id = $this->liveId(['counter' => 1]);
        $session = $this->session($id);
        $lock = $this->documentKey($id).':lock:["_sf2_attributes","counter"]';

        self::assertSame(1, $session->getLocked('counter'));
        self::assertTrue($this->exists($lock));
        $session->set('counter', 2);
        self::assertFalse($this->exists($lock));

        self::assertSame(2, $session->getLocked('counter'));
        $session->release('counter');
        self::assertFalse($this->exists($lock));

        $session->getLocked(['nested', 'value']);
        $session->save();
        self::assertSame([], array_values(array_filter($this->keysOf($id), static fn (string $key): bool => str_contains($key, ':lock:'))), 'save() gives back every lock');
    }

    /**
     * The lock ran out while the change ran, and another request may have
     * written the value meanwhile: the change is refused, not written over
     * that request's.
     */
    public function testAnUpdateWhoseLockRanOutWritesNothing(): void
    {
        $id = $this->liveId(['credits' => 10]);
        $session = $this->session($id, $this->store(lockTtlMs: 200));
        $other = $this->session($id);

        try {
            $session->update('credits', static function (mixed $credits) use ($other): int {
                usleep(300_000);
                $other->set('credits', 110);

                return (\is_int($credits) ? $credits : 0) - 1;
            });
            self::fail('written under a lock that ran out');
        } catch (LockException $e) {
            self::assertSame('The lock on ["_sf2_attributes","credits"] ran out before the write to ["_sf2_attributes","credits"]; nothing was written.', $e->getMessage());
        }

        self::assertSame(110, $this->storedAttributes($id)['credits'] ?? null);
    }

    public function testASetAfterGetLockedWhoseLockRanOutWritesNothing(): void
    {
        $id = $this->liveId(['credits' => 10]);
        $session = $this->session($id, $this->store(lockTtlMs: 200));

        self::assertSame(10, $session->getLocked('credits'));
        usleep(300_000);
        $this->session($id)->set('credits', 110);

        try {
            $session->set('credits', 9);
            self::fail('written under a lock that ran out');
        } catch (LockException) {
        }

        // nor by the save
        $session->save();
        self::assertSame(110, $this->storedAttributes($id)['credits'] ?? null);
    }

    public function testALiveSessionIsNotEnded(): void
    {
        self::assertFalse($this->session($this->liveId())->isEnded());
        self::assertFalse($this->session()->isEnded());
    }

    /**
     * The PHP blocks of the README's section under the heading, up to the
     * next heading.
     *
     * @return list<string>
     */
    private static function readmeBlocks(string $heading): array
    {
        $readme = str_replace("\r\n", "\n", (string) file_get_contents(\dirname(__DIR__).'/README.md'));
        $found = preg_match('/^'.preg_quote($heading, '/').'\n(.*?)(?=^#{2,} |\z)/ms', $readme, $section);
        self::assertSame(1, $found, 'the README has the section');
        preg_match_all('/^```php\n(.*?)^```$/ms', $section[1], $blocks);

        return $blocks[1];
    }

    /**
     * The lines of a PHP block of the README's section, its first unless
     * $block counts on: each statement, one per line, with the comment that
     * ends it or stands on the line after it.
     *
     * @return list<array{statement: string, comment: string|null}>
     */
    private static function readmeExample(string $heading, int $block = 0): array
    {
        $code = self::readmeBlocks($heading)[$block] ?? null;
        self::assertIsString($code, 'the README has the section and its code');
        $lines = [];

        foreach (explode("\n", $code) as $line) {
            $line = trim($line);

            if ('' === $line) {
                continue;
            }

            if (str_starts_with($line, '// ')) {
                self::assertNotSame([], $lines, 'a comment follows a statement');
                self::assertNull($lines[\count($lines) - 1]['comment']);
                $lines[\count($lines) - 1]['comment'] = substr($line, 3);

                continue;
            }

            if (1 !== preg_match('/^(.+;)(?:\s+\/\/ (.+))?$/', $line, $parts)) {
                self::fail('One statement a line: '.$line);
            }

            $lines[] = ['statement' => $parts[1], 'comment' => $parts[2] ?? null];
        }

        return $lines;
    }

    /**
     * Runs each statement in turn with $session in scope, as the README
     * writes them, after the imports the README takes for granted, and
     * answers what each one answered.
     *
     * @param list<string> $statements
     *
     * @return list<mixed>
     */
    private static function runAsWritten(RealtimeSession $session, array $statements, string $imports = ''): array
    {
        $answers = [];

        foreach ($statements as $statement) {
            // the statement as an expression, so its answer can be kept
            $answers[] = eval($imports.'return '.substr($statement, 0, -1).';');
        }

        return $answers;
    }

    /**
     * The value inside maps, one map per key.
     *
     * @param non-empty-list<string> $keys
     *
     * @return array<string, mixed>
     */
    private static function nested(array $keys, mixed $value): array
    {
        $nested = [array_pop($keys) => $value];

        foreach (array_reverse($keys) as $key) {
            $nested = [$key => $nested];
        }

        return $nested;
    }

    /**
     * What the attributes hold at the path as stored, null when nothing is
     * there.
     *
     * @param list<string> $path
     */
    private function storedAt(string $id, array $path): mixed
    {
        $value = $this->storedAttributes($id);

        foreach ($path as $key) {
            $value = \is_array($value) ? ($value[$key] ?? null) : null;
        }

        return $value;
    }

    /**
     * Writes 1 or the entry "x" at the path, the way named.
     *
     * @param list<string> $path
     */
    private static function writeBy(RealtimeSession $session, string $way, array $path): mixed
    {
        if ('append' === $way) {
            $session->append($path, 'x');

            return null;
        }

        return 'update' === $way ? $session->update($path, static fn (): int => 1) : $session->increment($path);
    }

    /**
     * The locks held on the id's values.
     *
     * @return list<string>
     */
    private function locks(string $id): array
    {
        return array_values(array_filter($this->keysOf($id), static fn (string $key): bool => str_contains($key, ':lock:')));
    }

    /**
     * @param list<string> $path
     */
    private function lockKey(string $id, array $path): string
    {
        return $this->documentKey($id).':lock:'.json_encode(['_sf2_attributes', ...$path], \JSON_THROW_ON_ERROR);
    }
}
