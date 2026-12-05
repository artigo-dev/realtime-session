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
use Artigo\Session\Store\SessionState;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An id another request ended (a logout, or an id change) while this one
 * still runs on it: it reads as an id without data, takes no write and
 * cannot be moved. Once its mark expires it is an unused id again for a
 * store that never saw its document; a store that saw it takes it as ended
 * for good.
 *
 * Where ending deletes the document, a rule about the mark cannot show by
 * itself; those tests plant a document beside a mark.
 */
final class EndedIdTest extends StoreTestCase
{
    /**
     * How long a mark lives and how many ids an end follows after its own,
     * as the contract sets them, so a changed constant shows here.
     */
    private const MARK_MS = 300_000;

    private const STEPS = 5;

    /**
     * @return iterable<string, array{string}>
     */
    public static function writes(): iterable
    {
        foreach (['set', 'remove', 'take', 'increment', 'append'] as $write) {
            yield $write => [$write];
        }
    }

    #[DataProvider('writes')]
    public function testAWriteToAnEndedIdChangesNothingAndSaysSo(string $write): void
    {
        $id = self::id();
        $this->store()->set($id, ['v'], 'old');
        $late = $this->store();

        $this->store()->end($id);

        self::assertSame(self::refusal($write), $this->writeOn($late, $id, $write));
        self::assertFalse($this->exists($this->documentKey($id)), 'the document did not come back');
    }

    #[DataProvider('writes')]
    public function testTheMarkRefusesAWriteEvenBesideADocument(string $write): void
    {
        $id = self::id();
        $this->plantDocument($id, '{"_meta":{"c":1,"u":1},"v":"kept","n":1,"l":[]}');
        $this->plantMark($id);

        self::assertSame(self::refusal($write), $this->writeOn($this->store(), $id, $write));

        self::assertSame(['_meta' => ['c' => 1, 'u' => 1], 'v' => 'kept', 'n' => 1, 'l' => []], $this->document($id));
    }

    #[DataProvider('writes')]
    public function testAWriteThatWaitedForALockIsDroppedWhenTheIdEndedMeanwhile(string $write): void
    {
        $id = self::id();
        $this->store()->set($id, ['v'], 'old');
        $holder = $this->store();
        $holder->lock($id, ['v']);

        $client = $this->client('write', $id, 3_000, $write);
        self::assertTrue($this->waitForSubscriber($this->channel($id, ['v'])), 'the writer waits for the lock');

        $this->store()->end($id);
        $holder->release($id, ['v']);
        $result = $client->result();

        self::assertArrayHasKey('result', $result);
        self::assertSame(self::refusal($write), $result['result'], 'the second attempt was dropped');
        self::assertFalse($this->exists($this->documentKey($id)));
    }

    public function testAReadOfAnEndedIdAnswersAsForAnAbsentValue(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $late = $this->store();

        $store->end($id);

        self::assertNull($late->get($id, ['a']));
        self::assertFalse($late->has($id, ['a']));
        self::assertSame([null, null], $late->getMany($id, [['a'], ['b']]));
        self::assertSame([], $late->all($id));
    }

    public function testTheMarkHidesADocumentBesideIt(): void
    {
        $id = self::id();
        $this->plantDocument($id, '{"_meta":{"c":1,"u":1},"a":1}');
        $this->plantMark($id);
        $store = $this->store();

        self::assertNull($store->get($id, ['a']));
        self::assertFalse($store->has($id, ['a']));
        self::assertSame([null], $store->getMany($id, [['a']]));
        self::assertSame([], $store->all($id));
        self::assertSame(SessionState::Ended, $store->touch($id)->state);
    }

    public function testAReadOfAnEndedIdDoesNotWaitForALock(): void
    {
        $id = self::id();
        $this->plantMark($id);
        $this->plantLock($id, ['a'], 2_000);

        $elapsed = self::timed(fn () => $this->store()->get($id, ['a']));

        self::assertLessThan(0.5, $elapsed);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function lockedPaths(): iterable
    {
        yield 'the value' => [['v']];
        yield 'the whole session' => [[]];
    }

    /**
     * @param list<string> $lockedPath
     */
    #[DataProvider('lockedPaths')]
    public function testAWriteToAnEndedIdIsDroppedWithoutWaitingForALock(array $lockedPath): void
    {
        $id = self::id();
        $this->store()->set($id, ['v'], 'old');
        $late = $this->store();
        $this->store()->end($id);
        $this->plantLock($id, $lockedPath, 1_500);

        $written = true;
        $elapsed = self::timed(static function () use ($late, $id, &$written): void {
            $written = $late->set($id, ['v'], 'late');
        });

        self::assertFalse($written);
        self::assertLessThan(0.5, $elapsed, 'the mark is checked before the locks');
        self::assertTrue($this->exists($this->lockKey($id, $lockedPath)), 'the lock was still held');
    }

    public function testASetOnAnEndedIdGivesBackTheLockOnItsPath(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['v'], 'old');
        $store->lock($id, ['v']);
        $this->plantMark($id);

        self::assertFalse($store->set($id, ['v'], 'late'));

        self::assertFalse($this->exists($this->lockKey($id, ['v'])));
    }

    public function testTouchOfAnEndedIdSaysEndedAndCreatesNothing(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $store->end($id);
        $status = $store->touch($id);

        self::assertSame(SessionState::Ended, $status->state);
        self::assertTrue($status->isEnded());
        self::assertNull($status->created);
        self::assertFalse($this->exists($this->documentKey($id)));
    }

    public function testAnEndedIdIsNotRenamedOrCopied(): void
    {
        $id = self::id();
        $this->store()->set($id, ['a'], 1);
        $late = $this->store();
        $this->store()->end($id);
        $this->redis->pExpire($this->markKey($id), 100_000);
        $renamedTo = self::id();
        $copiedTo = self::id();

        self::assertFalse($late->rename($id, $renamedTo));
        self::assertFalse($late->copy($id, $copiedTo));

        self::assertFalse($this->exists($this->documentKey($renamedTo)));
        self::assertFalse($this->exists($this->documentKey($copiedTo)));
        self::assertFalse($this->exists($this->markKey($renamedTo)));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($id)), 'the mark keeps its value');
        $ttl = $this->redis->pttl($this->markKey($id));
        self::assertIsInt($ttl);
        self::assertLessThanOrEqual(100_000, $ttl, 'and its lifetime');
    }

    public function testTheMarkRefusesAMoveEvenBesideADocument(): void
    {
        $id = self::id();
        $this->plantDocument($id, '{"_meta":{"c":1,"u":1},"a":1}');
        $this->plantMark($id);
        $store = $this->store();
        $renamedTo = self::id();
        $copiedTo = self::id();

        self::assertFalse($store->rename($id, $renamedTo));
        self::assertFalse($store->copy($id, $copiedTo));

        self::assertFalse($this->exists($this->documentKey($renamedTo)));
        self::assertFalse($this->exists($this->documentKey($copiedTo)));
        self::assertSame(1, $this->document($id)['a'] ?? null);
    }

    public function testEndDeletesTheDocumentAndMarksTheIdForItsLifetime(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $store->end($id);

        self::assertFalse($this->exists($this->documentKey($id)));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($id)));
        $this->assertMarkLivesItsLifetime($id);
    }

    public function testEndMarksAnIdThatWasNeverWritten(): void
    {
        $id = self::id();
        $store = $this->store();

        $store->end($id);

        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($id)));
        self::assertFalse($store->set($id, ['a'], 1));
    }

    public function testEndGivesBackTheLocksTheStoreHeldOnTheId(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->lock($id, ['a']);
        $store->lock($id, []);

        $store->end($id);

        self::assertFalse($this->exists($this->lockKey($id, ['a'])));
        self::assertFalse($this->exists($this->lockKey($id, [])));
    }

    public function testTheMarkExpiresAndTheIdIsAnUnusedIdAgainForAnotherHolder(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->end($id);
        $this->assertMarkLivesItsLifetime($id);

        // the mark gone, as after its lifetime
        $this->redis->del($this->markKey($id));
        $other = $this->store();

        self::assertSame(SessionState::Empty, $other->touch($id)->state);
        self::assertNull($other->get($id, ['a']), 'the data stays gone');
        self::assertTrue($other->set($id, ['b'], 2));
        self::assertSame(2, $other->get($id, ['b']));
        self::assertSame(SessionState::Live, $other->touch($id)->state);
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore, string): mixed}>
     */
    public static function sightings(): iterable
    {
        yield 'a touch' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->touch($id)];
        yield 'a read' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->get($id, ['a'])];
        yield 'a set' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->set($id, ['b'], 2)];
        yield 'an increment' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->increment($id, ['n'])];
        yield 'an append' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->append($id, ['l'], 'x')];
        yield 'a copy' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->copy($id, self::id())];
    }

    /**
     * A store that has seen the document never brings it back: once the
     * session is gone, ended elsewhere and its mark run out, every call of
     * that store answers as on an ended id, and nothing is created.
     *
     * @param \Closure(RedisJsonSessionStore, string): mixed $sight
     */
    #[DataProvider('sightings')]
    public function testAStoreThatSawTheDocumentNeverBringsItBack(\Closure $sight): void
    {
        $id = self::id();
        $this->store()->set($id, ['a'], 1);
        $late = $this->store();
        $sight($late, $id);
        self::assertFalse($late->isKnownEnded($id));

        $this->store()->end($id);
        // the mark gone, as after its lifetime
        $this->redis->del($this->markKey($id));

        foreach (['set', 'remove', 'take', 'increment', 'append'] as $write) {
            self::assertSame(self::refusal($write), $this->writeOn($late, $id, $write), $write);
        }

        self::assertTrue($late->isKnownEnded($id));
        self::assertNull($late->get($id, ['a']));
        self::assertSame([], $late->all($id));
        self::assertSame(SessionState::Ended, $late->touch($id)->state);
        self::assertFalse($late->copy($id, self::id()));
        self::assertFalse($late->rename($id, self::id()));
        $late->lock($id, ['a']);
        self::assertSame([], $this->redis->keys($this->documentKey($id).'*'), 'no document, mark or lock was created');
    }

    /**
     * The same for a session that expired while the request ran.
     */
    public function testAStoreThatSawTheDocumentTakesAnExpiredSessionForEnded(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $this->redis->del($this->documentKey($id));

        self::assertFalse($store->set($id, ['a'], 2));
        self::assertTrue($store->isKnownEnded($id));
        self::assertFalse($this->exists($this->documentKey($id)));
    }

    /**
     * Each read finds the id ended, and the store says so from then on.
     *
     * @param \Closure(RedisJsonSessionStore, string): mixed $read
     */
    #[DataProvider('reads')]
    public function testAReadThatMeetsTheMarkLeavesTheIdKnownEnded(\Closure $read): void
    {
        $id = self::id();
        $this->store()->set($id, ['a'], 1);
        $late = $this->store();
        $this->store()->end($id);

        self::assertFalse($late->isKnownEnded($id));
        $read($late, $id);

        self::assertTrue($late->isKnownEnded($id));
        self::assertFalse($this->store()->isKnownEnded($id), 'what one store found is its own');
    }

    /**
     * Each read finds the session gone that the store had seen, with no
     * mark left, and the store says so from then on.
     *
     * @param \Closure(RedisJsonSessionStore, string): mixed $read
     */
    #[DataProvider('reads')]
    public function testAReadThatFindsASeenDocumentGoneLeavesTheIdKnownEnded(\Closure $read): void
    {
        $id = self::id();
        $this->store()->set($id, ['a'], 1);
        $late = $this->store();
        $late->touch($id);
        // the document gone, as at its expiry, or after an end whose mark ran out
        $this->redis->del($this->documentKey($id));

        $read($late, $id);

        self::assertTrue($late->isKnownEnded($id));
        self::assertSame([], $this->redis->keys($this->documentKey($id).'*'), 'nothing was created');
    }

    /**
     * @return iterable<string, array{\Closure(RedisJsonSessionStore, string): mixed}>
     */
    public static function reads(): iterable
    {
        yield 'get' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->get($id, ['a'])];
        yield 'has' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->has($id, ['a'])];
        yield 'getMany' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->getMany($id, [['a'], ['b']])];
        yield 'all' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->all($id)];
        yield 'touch' => [static fn (RedisJsonSessionStore $store, string $id): mixed => $store->touch($id)];
        yield 'lock' => [static function (RedisJsonSessionStore $store, string $id): mixed {
            $store->lock($id, ['a']);

            return null;
        }];
    }

    public function testForgetAndResetDropWhatTheStoreLearnt(): void
    {
        $id = self::id();
        $other = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->set($other, ['a'], 1);
        $this->store()->end($id);
        $store->get($id, ['a']);
        $this->redis->del($this->markKey($id), $this->documentKey($other));
        self::assertTrue($store->isKnownEnded($id));

        $store->forget($id);

        self::assertFalse($store->isKnownEnded($id));
        self::assertTrue($store->set($id, ['b'], 2), 'an id taken up anew gets a document');
        self::assertFalse($store->set($other, ['b'], 2), 'the other is still known');

        $store->lock($id, ['b']);
        $store->reset();

        self::assertFalse($this->exists($this->lockKey($id, ['b'])), 'the locks are given back');
        self::assertTrue($store->set($other, ['b'], 2), 'and nothing is known any more');
    }

    public function testEndKeepsAMarkThatNamesASuccessorAndEndsTheSuccessor(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $late = $this->store();
        $store->rename($id, $newId);

        // a logout from a request still on the old id, after the id change
        $late->end($id);

        self::assertSame($newId, $this->redis->get($this->markKey($id)), 'the old mark still names the new id');
        self::assertFalse($this->exists($this->documentKey($newId)), 'the new id lost its document');
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($newId)));
        self::assertFalse($store->set($newId, ['b'], 2), 'and takes no write');
        self::assertFalse($store->rename($newId, self::id()), 'nor a move');
        $this->assertMarkLivesItsLifetime($id);
    }

    public function testEndFollowsEveryIdTheSessionMovedThrough(): void
    {
        $first = self::id();
        $second = self::id();
        $third = self::id();
        $store = $this->store();
        $store->set($first, ['a'], 1);
        $late = $this->store();
        $store->rename($first, $second);
        $store->rename($second, $third);

        $late->end($first);

        self::assertFalse($this->exists($this->documentKey($third)));
        self::assertTrue($this->exists($this->markKey($second)));
        self::assertTrue($this->exists($this->markKey($third)));
        self::assertFalse($store->set($third, ['b'], 2));
    }

    public function testAnIdChangeBetweenTwoStepsOfAnEndIsFollowed(): void
    {
        $first = self::id();
        $second = self::id();
        $third = self::id();
        $store = $this->store();
        $store->set($first, ['a'], 1);
        $store->rename($first, $second);

        // the ending's first step, as end() takes it: it answers the next id
        $next = $this->fcall('end', [$this->documentKey($first), $this->markKey($first), $this->documentKey($first).':moving'], [(string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), RedisJsonSessionStore::NO_SUCCESSOR]);
        self::assertSame($second, $next);

        // another request moves the session on before the next step
        self::assertTrue($store->rename($second, $third));

        $this->store()->end($second);

        self::assertFalse($this->exists($this->documentKey($third)));
        self::assertTrue($this->exists($this->markKey($third)));
    }

    public function testEndFollowsAtMostTheStepLimit(): void
    {
        $store = $this->store();
        $ids = [];

        // one id more than an end reaches, each with a document
        for ($step = 0; $step <= self::STEPS + 1; ++$step) {
            $ids[$step] = self::id();
            $store->set($ids[$step], ['a'], $step);
        }

        // each mark names the next id, as a chain of id changes leaves them
        for ($step = 0; $step <= self::STEPS; ++$step) {
            $this->plantMark($ids[$step], $ids[$step + 1]);
        }

        $store->end($ids[0]);

        $lastReached = $ids[self::STEPS];
        $beyond = $ids[self::STEPS + 1];
        self::assertFalse($this->exists($this->documentKey($lastReached)), 'the last id within the limit is ended');
        self::assertTrue($this->exists($this->markKey($lastReached)));
        self::assertFalse($this->exists($this->markKey($beyond)), 'the id beyond the limit is not ended');
        self::assertTrue($this->exists($this->documentKey($beyond)));
        self::assertSame(1 + self::STEPS, $store->get($beyond, ['a']));
    }

    public function testEndFollowsTheChainToItsLastIdWithinTheLimit(): void
    {
        $store = $this->store();
        $ids = [];

        for ($step = 0; $step <= self::STEPS; ++$step) {
            $ids[$step] = self::id();
        }

        for ($step = 0; $step < self::STEPS; ++$step) {
            $this->plantMark($ids[$step], $ids[$step + 1]);
        }

        $last = $ids[self::STEPS];
        $store->set($last, ['a'], 1);

        $store->end($ids[0]);

        self::assertFalse($this->exists($this->documentKey($last)));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($last)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function marksThatNameNoId(): iterable
    {
        $id = str_repeat('a1', 16);

        yield 'too short' => [substr($id, 0, 21)];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'with a brace' => ['{'.substr($id, 2).'}'];
        yield 'with a line break' => [$id."\n"];
        yield 'with a colon' => [$id.':x'];
        yield 'with a space' => [substr($id, 1).' '];
    }

    #[DataProvider('marksThatNameNoId')]
    public function testAMarkThatNamesNoIdIsNotFollowed(string $value): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $this->plantMark($id, $value);
        $planted = $this->prefix.':{'.$value.'}';
        $this->redis->rawCommand('JSON.SET', $planted, '$', '{"p":1}');

        $store->end($id);

        self::assertTrue($this->exists($planted), 'no key is built from it');
        self::assertFalse($this->exists($this->markKey($value)));
        $this->redis->del($planted);
    }

    public function testASecondEndOfAnIdFollowsNothing(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->end($id);

        $value = $this->redis->get($this->markKey($id));
        self::assertIsString($value);
        self::assertSame(0, preg_match(RedisJsonSessionStore::ID_PATTERN, $value), 'the mark names no id');

        $store->end($id);

        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->redis->get($this->markKey($id)));
        $this->assertMarkLivesItsLifetime($id);
    }

    public function testAnEndingWhoseReplyCannotBeReadThrows(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        // a mark of the wrong type makes the ending fail
        $this->redis->hSet($this->markKey($id), 'x', '1');

        try {
            $store->end($id);
            self::fail('a failed ending passed for done');
        } catch (StoreException) {
        }

        self::assertTrue($this->exists($this->documentKey($id)), 'nothing was ended');
    }

    public function testAnEndingThatAnswersNoMarkThrows(): void
    {
        $id = self::id();
        $this->store()->touch($id);
        // a library of the store's name whose ending answers a number
        $name = RedisJsonSessionStore::libraryName();
        Connection::dropLibrary($this->redis);

        try {
            $this->redis->clearLastError();
            self::assertSame($name, $this->redis->rawCommand(
                'FUNCTION',
                'LOAD',
                '#!lua name='.$name."\nredis.register_function('".$name."_end', function() return 1 end)",
            ), (string) $this->redis->getLastError());

            $this->expectException(StoreException::class);
            $this->store()->end($id);
        } finally {
            Connection::dropLibrary($this->redis);
        }
    }

    private function assertMarkLivesItsLifetime(string $id): void
    {
        $ttl = $this->redis->pttl($this->markKey($id));
        self::assertIsInt($ttl);
        self::assertGreaterThan(self::MARK_MS - 10_000, $ttl);
        self::assertLessThanOrEqual(self::MARK_MS, $ttl);
    }

    /**
     * What a write answers when it was dropped.
     */
    private static function refusal(string $write): mixed
    {
        return match ($write) {
            'take', 'increment' => null,
            default => false,
        };
    }

    private function writeOn(RedisJsonSessionStore $store, string $id, string $write): mixed
    {
        return match ($write) {
            'set' => $store->set($id, ['v'], 'late'),
            'remove' => $store->remove($id, ['v']),
            'take' => $store->take($id, ['v']),
            'increment' => $store->increment($id, ['n']),
            'append' => $store->append($id, ['l'], 'late'),
            default => throw new \LogicException($write),
        };
    }
}
