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
use Artigo\Session\Store\SlowIdChangeException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An id change in two steps, "leave" on the old id and "arrive" on the new
 * one, which may sit on two nodes of a cluster. The invariant: no write is
 * accepted on the old id after its data was read for the move.
 *
 * The tests that need something to happen between the two steps call the
 * functions themselves, with the keys and arguments the store passes.
 */
final class IdChangeTest extends StoreTestCase
{
    /**
     * How long the old document is kept aside: as long as a move may take.
     */
    private const ASIDE_SECONDS = 240;

    public function testRenameMovesTheDocumentAndEndsTheOldId(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $created = $store->touch($id)->created;

        self::assertTrue($store->rename($id, $newId));

        // before any touch, which would set the lifetime itself
        $documentTtl = $this->redis->pttl($this->documentKey($newId));
        self::assertIsInt($documentTtl);
        self::assertGreaterThan(55_000, $documentTtl, 'the moved document has the session lifetime');
        self::assertLessThanOrEqual(60_000, $documentTtl);
        // the contract's 300 s
        $markTtl = $this->redis->pttl($this->markKey($id));
        self::assertIsInt($markTtl);
        self::assertGreaterThan(290_000, $markTtl);
        self::assertLessThanOrEqual(300_000, $markTtl);

        self::assertSame(['a' => 1], $store->all($newId));
        self::assertSame($created, $store->touch($newId)->created, 'the session keeps its creation time');
        self::assertFalse($this->exists($this->documentKey($id)));
        self::assertFalse($this->exists($this->movingKey($id)), 'nothing is left aside');
        self::assertSame($newId, $this->redis->get($this->markKey($id)), 'the mark names the new id');
        self::assertSame(SessionState::Ended, $store->touch($id)->state);
    }

    public function testRenameOfAnUnwrittenSessionMarksTheOldIdAndCreatesNothing(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();

        self::assertTrue($store->rename($id, $newId), 'the id changes all the same');

        self::assertSame($newId, $this->redis->get($this->markKey($id)));
        self::assertFalse($this->exists($this->documentKey($newId)));
        self::assertFalse($store->set($id, ['late'], 1), 'the old id takes no write');
        self::assertTrue($store->set($newId, ['a'], 1), 'the new one does');
    }

    public function testAWriteToTheOldIdAfterARenameIsDroppedAndNotMoved(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $late = $this->store();

        $store->rename($id, $newId);

        self::assertFalse($late->set($id, ['b'], 2));
        self::assertNull($store->get($newId, ['b']));
        self::assertSame(1, $store->get($newId, ['a']));
    }

    public function testAWriteToTheOldIdBetweenTheStepsIsDropped(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $left = $this->leave($id, $newId);

        // a request still on the old id writes after the read for the move
        foreach ([
            static fn (): mixed => $store->set($id, ['late'], 'x'),
            static fn (): mixed => $store->remove($id, ['a']),
            static fn (): mixed => $store->take($id, ['a']),
            static fn (): mixed => $store->increment($id, ['n']),
            static fn (): mixed => $store->append($id, ['l'], 'x'),
        ] as $write) {
            self::assertContains($write(), [false, null]);
        }

        self::assertFalse($this->exists($this->documentKey($id)), 'nothing came back under the old id');
        self::assertSame(1, $this->arrive($newId, $left), 'stored');
        self::assertSame(['a' => 1], $store->all($newId), 'the late writes are not in the move');
    }

    public function testWhatAMissingSecondStepLeaves(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $this->leave($id, $newId);

        self::assertSame(SessionState::Empty, $store->touch($newId)->state);
        // a read finds the old id ended; a touch would put the session back
        // once the change is a lock's lifetime old
        self::assertNull($store->get($id, ['a']));
        self::assertNull($store->get($newId, ['a']), 'not readable under two ids');
        self::assertSame($newId, $this->redis->get($this->markKey($id)));
        self::assertFalse($this->exists($this->documentKey($newId)));
        // kept for a second try of the move, and no longer than a move may take
        $asideTtl = $this->redis->pttl($this->movingKey($id));
        self::assertIsInt($asideTtl);
        self::assertGreaterThan((self::ASIDE_SECONDS - 5) * 1000, $asideTtl);
        self::assertLessThanOrEqual(self::ASIDE_SECONDS * 1000, $asideTtl);
    }

    public function testALeaveAskedAgainAnswersWhatItsFirstTryMovedAside(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $first = $this->leave($id, $newId);
        $again = $this->leave($id, $newId);

        self::assertIsString($first);
        self::assertSame($first, $again);
        self::assertSame(1, $this->arrive($newId, $again));
        self::assertSame(['a' => 1], $store->all($newId));
    }

    public function testALeaveTowardsAnotherIdFindsTheOldIdEnded(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $this->leave($id, self::id());

        $reply = $this->fcall('leave', [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)], [(string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), self::id(), '0', (string) (self::ASIDE_SECONDS * 1000)]);

        self::assertSame(['ended'], $reply, 'the copy aside goes to the id the mark names only');
    }

    public function testAnEndRemovesWhatAMoveKeptAside(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $this->leave($id, $newId);

        $store->end($id);

        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertNull($this->leave($id, $newId), 'a second try of the move finds nothing to bring');
    }

    public function testAnArriveAskedAgainTakesTheDocumentItsFirstTryStored(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $left = $this->leave($id, $newId);
        self::assertSame(1, $this->arrive($newId, $left));

        self::assertSame(1, $this->arrive($newId, $left, true));
        self::assertSame(0, $this->arrive($newId, $left), 'a first try never takes a document that is there');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function steps(): iterable
    {
        yield 'the answer of the first step' => ['_leave'];
        yield 'the answer of the second step' => ['_arrive'];
    }

    /**
     * The step's answer does not come within the client's read timeout: the
     * step is asked again, once, and the session arrives all the same.
     */
    #[DataProvider('steps')]
    public function testARenameWhoseAnswerWasLostIsAskedAgain(string $step): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $spy->setOption(\Redis::OPT_READ_TIMEOUT, 0.5);
        $paused = false;
        $spy->before = function (string $command, mixed ...$arguments) use ($step, &$paused): void {
            $function = $arguments[0] ?? null;

            if (!$paused && 'FCALL' === $command && \is_string($function) && str_ends_with($function, $step)) {
                $paused = true;
                // past the first try's timeout of 0.5 s and over within the
                // second's, which is sent at about 0.5 s: 0.25 s either way
                $this->pauseWrites(750);
            }
        };
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60);

        self::assertTrue($store->rename($id, $newId));

        self::assertTrue($paused, 'the server held the step');
        self::assertSame(['a' => 1], $this->store()->all($newId));
        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
        self::assertFalse($this->exists($this->movingKey($id)), 'nothing is left aside');
        $calls = array_column($spy->functionCalls(), 0);
        self::assertSame(2, \count(array_keys($calls, RedisJsonSessionStore::libraryName().$step, true)), 'asked twice');
    }

    /**
     * The same without a timeout: the server runs the step, and its answer
     * is lost on the way back, as a dropped connection loses it. The step is
     * asked once more, and the session arrives all the same.
     */
    #[DataProvider('steps')]
    public function testAStepThatRanAndWhoseAnswerWasLostIsAskedOnceMore(string $step): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $ran = false;
        $spy->before = function (string $command, mixed ...$arguments) use ($step, &$ran): void {
            $function = $arguments[0] ?? null;

            if (!$ran && 'FCALL' === $command && \is_string($function) && str_ends_with($function, $step)) {
                $ran = true;
                // the very same call, on a connection of its own
                $this->redis->clearLastError();
                $this->redis->rawCommand($command, ...$arguments);
                self::assertNull($this->redis->getLastError(), 'the server ran the step');

                throw new \RedisException('read error on connection');
            }
        };
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60);

        self::assertTrue($store->rename($id, $newId));

        self::assertTrue($ran, 'the answer of the step was lost');
        self::assertSame(['a' => 1], $this->store()->all($newId));
        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
        self::assertFalse($this->exists($this->movingKey($id)), 'nothing is left aside');
        $calls = array_column($spy->functionCalls(), 0);
        self::assertSame(2, \count(array_keys($calls, RedisJsonSessionStore::libraryName().$step, true)), 'asked twice');
    }

    /**
     * @return iterable<string, array{string, int, bool}>
     */
    public static function slowMoves(): iterable
    {
        foreach (['rename', 'copy'] as $move) {
            yield $move.' within 240 s' => [$move, 239, true];
            yield $move.' after 240 s' => [$move, 241, false];
        }
    }

    /**
     * An end() after the read marks the new id for 300 s; a move that is
     * slower than that could bring an ended session back, so one that took
     * longer than 240 s from its read writes nothing. The store's clock
     * moves on while the read is sent; the copy a rename kept aside expires
     * in that time.
     */
    #[DataProvider('slowMoves')]
    public function testAMoveThatTookTooLongSinceItsReadWritesNothing(string $move, int $seconds, bool $arrives): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $now = 1_000_000_000;
        $read = false;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use (&$now, &$read, $seconds, $id): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command || 'FCALL_RO' === $command) {
                if (\is_string($function) && (str_ends_with($function, '_leave') || str_ends_with($function, '_snapshot'))) {
                    $now += $seconds * 1_000_000_000;
                    $read = true;
                } elseif ($read && $seconds > self::ASIDE_SECONDS) {
                    $this->redis->del($this->movingKey($id));
                }
            }
        };
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, clock: static function () use (&$now): int {
            return $now;
        });

        $moved = 'rename' === $move ? $store->rename($id, $newId) : $store->copy($id, $newId);

        self::assertSame($arrives, $moved);
        self::assertSame($arrives, \in_array(RedisJsonSessionStore::libraryName().'_arrive', array_column($spy->functionCalls(), 0), true));
        self::assertSame($arrives ? ['a' => 1] : [], $this->store()->all($newId));
        self::assertSame('rename' === $move ? SessionState::Ended : SessionState::Live, $this->store()->touch($id)->state);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function tooSlowRenames(): iterable
    {
        yield 'undone by another request meanwhile' => [true];
        yield 'with the copy still aside' => [false];
    }

    /**
     * A rename that took longer than 240 s from its read, while the old id
     * was not ended: another request of the browser undid it meanwhile, or
     * the copy is still aside. Nothing is written to the new id, the session
     * is back on the old id, and the rename throws as a failed one does.
     */
    #[DataProvider('tooSlowRenames')]
    public function testATooSlowRenameOfALiveIdThrowsAndLeavesTheSessionOnIt(bool $undoneMeanwhile): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $now = 1_000_000_000;
        $read = false;
        $seen = null;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use (&$now, &$read, &$seen, $id, $undoneMeanwhile): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' !== $command || !\is_string($function)) {
                return;
            }

            if (str_ends_with($function, '_leave')) {
                $now += 241 * 1_000_000_000;
                $read = true;
            } elseif ($read && $undoneMeanwhile && null === $seen) {
                // the change is older than a lock lives for the other request
                self::assertTrue($this->redis->pexpire($this->markKey($id), (RedisJsonSessionStore::ENDED_SECONDS - 241) * 1000));
                $seen = $this->store()->touch($id)->state;
            }
        };
        $store = new RedisJsonSessionStore($spy, $this->prefix, 60, clock: static function () use (&$now): int {
            return $now;
        });

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertInstanceOf(SlowIdChangeException::class, $e);
            self::assertSame('The session id could not be changed in time, so the change was undone; the session stays on its id.', $e->getMessage());
        }

        self::assertSame($undoneMeanwhile ? SessionState::Live : null, $seen);
        self::assertNotContains(RedisJsonSessionStore::libraryName().'_arrive', array_column($spy->functionCalls(), 0));
        self::assertSame(['a' => 1], $this->store()->all($id));
        self::assertFalse($this->exists($this->markKey($id)));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertNull($this->document($newId));
        self::assertFalse($store->isKnownEnded($id));
        self::assertSame(SessionState::Live, $this->store()->touch($id)->state);
    }

    public function testArriveDoesNotOverwriteADocument(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 'moved');
        $store->set($newId, ['a'], 'there before');

        $left = $this->leave($id, $newId);

        self::assertSame(0, $this->arrive($newId, $left));
        self::assertSame(['a' => 'there before'], $store->all($newId));
    }

    public function testARenameOntoAnIdWithADocumentAnswersFalseAndLeavesItAlone(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 'moved');
        $store->set($newId, ['a'], 'there before');

        self::assertFalse($store->rename($id, $newId));

        self::assertSame(['a' => 'there before'], $store->all($newId));
        self::assertSame(SessionState::Ended, $store->touch($id)->state, 'the old id is ended all the same');
    }

    public function testArriveRefusesAnEndedId(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $this->plantMark($newId);

        $left = $this->leave($id, $newId);

        self::assertSame(-1, $this->arrive($newId, $left));
        self::assertFalse($this->exists($this->documentKey($newId)));
    }

    public function testARenameOntoAnEndedIdAnswersFalse(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->end($newId);

        self::assertFalse($store->rename($id, $newId));

        self::assertFalse($this->exists($this->documentKey($newId)));
    }

    public function testAnEndBetweenTheStepsEndsTheNewIdBeforeItArrives(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $left = $this->leave($id, $newId);

        // a logout from a request still on the old id follows its mark
        $this->store()->end($id);

        self::assertSame(-1, $this->arrive($newId, $left), 'the session does not come back');
        self::assertFalse($this->exists($this->documentKey($newId)));
    }

    public function testCopyKeepsTheOldIdLive(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        self::assertTrue($store->copy($id, $newId));

        self::assertSame(['a' => 1], $store->all($newId));
        self::assertSame(['a' => 1], $store->all($id));
        self::assertFalse($this->exists($this->markKey($id)));
        self::assertTrue($store->set($id, ['b'], 2));
        self::assertNull($store->get($newId, ['b']), 'the two ids are two sessions now');
        $ttl = $this->redis->pttl($this->documentKey($newId));
        self::assertIsInt($ttl);
        self::assertGreaterThan(55_000, $ttl);
    }

    public function testAWriteToTheOldIdAfterTheReadOfACopyIsNotInTheCopy(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);

        $read = $this->fcall('snapshot', [$this->documentKey($id), $this->markKey($id)], []);
        self::assertIsArray($read);
        self::assertSame('read', $read[0] ?? null);
        self::assertTrue($store->set($id, ['b'], 2));
        self::assertSame(1, $this->arrive($newId, $read[1] ?? null));

        self::assertSame(['a' => 1], $store->all($newId));
        self::assertSame(['a' => 1, 'b' => 2], $store->all($id));
    }

    public function testCopyOfAnUnwrittenSessionCreatesNothing(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();

        self::assertTrue($store->copy($id, $newId));

        self::assertFalse($this->exists($this->documentKey($newId)));
        self::assertFalse($this->exists($this->markKey($id)));
    }

    public function testACopyOntoAnIdWithADocumentAnswersFalseAndLeavesItAlone(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 'copied');
        $store->set($newId, ['a'], 'there before');

        self::assertFalse($store->copy($id, $newId));

        self::assertSame(['a' => 'there before'], $store->all($newId));
        self::assertSame(['a' => 'copied'], $store->all($id));
    }

    public function testAMovedIdCanMoveAgainButTheOldOneCannot(): void
    {
        $id = self::id();
        $second = self::id();
        $third = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->rename($id, $second);

        self::assertFalse($store->rename($id, self::id()));
        self::assertTrue($store->rename($second, $third));
        self::assertSame(['a' => 1], $store->all($third));
    }

    public function testRenameGivesBackTheLocksTheStoreHeldOnTheOldId(): void
    {
        $id = self::id();
        $newId = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->lock($id, ['a']);

        $store->rename($id, $newId);

        self::assertFalse($this->exists($this->lockKey($id, ['a'])));
    }

    public function testCopyKeepsTheLocksOnTheOldId(): void
    {
        $id = self::id();
        $store = $this->store();
        $store->set($id, ['a'], 1);
        $store->lock($id, ['a']);

        $store->copy($id, self::id());

        self::assertTrue($this->exists($this->lockKey($id, ['a'])));
    }

    public function testTheSameIdIsNoChange(): void
    {
        $id = self::id();

        $this->expectException(\InvalidArgumentException::class);

        $this->store()->rename($id, $id);
    }

    /**
     * The first step, as rename() takes it; answers the document it read.
     */
    private function leave(string $id, string $newId): mixed
    {
        $reply = $this->fcall('leave', [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)], [(string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), $newId, '0', (string) (self::ASIDE_SECONDS * 1000)]);

        self::assertIsArray($reply);
        self::assertSame('left', $reply[0] ?? null);

        return $reply[1] ?? null;
    }

    /**
     * The second step, as rename() takes it; $again for a second try.
     */
    private function arrive(string $newId, mixed $document, bool $again = false): mixed
    {
        self::assertIsString($document);

        return $this->fcall('arrive', [$this->documentKey($newId), $this->markKey($newId)], ['60000', $document, $again ? '1' : '0']);
    }

    /**
     * Where an id change keeps the old document until the new id has it.
     */
    private function movingKey(string $id): string
    {
        return $this->documentKey($id).':moving';
    }
}
