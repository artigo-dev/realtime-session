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
use Artigo\Session\Store\SessionStatus;
use Artigo\Session\Store\SlowIdChangeException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\TestLogger;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An id change whose second step fails: the session goes back to the old id,
 * at once or on a later touch of it, and is never under two ids, lost, or
 * brought back after an end. A lost connection is a RedisException thrown
 * before the command is sent; the server never sees that try.
 */
final class UndoneIdChangeTest extends StoreTestCase
{
    private const LOCK_TTL_MS = 3_000;

    /**
     * The mark of a new id that never got the session.
     */
    private const SHUT = '0';

    /**
     * What a change undone because it was too slow throws.
     */
    private const UNDONE = 'The session id could not be changed in time, so the change was undone; the session stays on its id.';

    public function testAnIdChangeWhoseSecondStepWentUnansweredPutsTheSessionBack(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        self::lose($spy, 'arrive');
        $store = $this->store(redis: $spy);

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e);
            self::assertStringStartsWith('The session id could not be changed; the session stays on its id: ', $e->getMessage());
            self::assertStringContainsString('read error on connection', $e->getMessage());
        }

        self::assertSame(3, self::calls($spy, 'arrive'), 'asked as often as a lost answer is');
        self::assertSame(1, $this->document($id)['a'] ?? null);
        self::assertFalse($this->exists($this->markKey($id)));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertFalse($store->isKnownEnded($id));
        self::assertSame(SessionState::Live, $this->store()->touch($id)->state);
        self::assertSame(1, $store->get($id, ['a']));
        // a try of the second step that reaches the server late stores nothing
        self::assertFalse($this->exists($this->documentKey($newId)));
        self::assertSame(self::SHUT, $this->mark($newId));
        self::assertSame(-1, $this->arrive($newId, '[{"a":1}]', true));
        self::assertFalse($this->exists($this->documentKey($newId)));
    }

    /**
     * The server ran the second step, and no answer of any try reached the
     * store: the move is done, and nothing is put back.
     */
    public function testASecondStepThatRanWithEveryAnswerLostCountsAsDone(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments): void {
            if (self::isCall($command, $arguments, 'arrive')) {
                $this->redis->rawCommand($command, ...$arguments);

                throw new \RedisException('read error on connection');
            }
        };
        $store = $this->store(redis: $spy);

        self::assertTrue($store->rename($id, $newId));

        self::assertSame(1, $this->document($newId)['a'] ?? null);
        self::assertNull($this->document($id));
        self::assertSame($newId, $this->mark($id));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertFalse($this->exists($this->markKey($newId)));
        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
        self::assertSame(SessionState::Live, $this->store()->touch($newId)->state);
    }

    public function testWhenThePutBackFailsTooALaterTouchPutsTheSessionBack(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        self::lose($spy, 'arrive', 'shut', 'restore');
        $store = $this->store(redis: $spy);

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e, 'a change still aside is not tried again');
            self::assertStringStartsWith('The session id could not be changed, and the session is kept aside until a later request puts it back on its id: ', $e->getMessage());
        }

        self::assertTrue($this->exists($this->movingKey($id)), 'the copy stays');
        self::assertSame($newId, $this->mark($id));
        self::assertNull($this->document($id));
        self::assertFalse($this->exists($this->markKey($newId)));

        // a request at once: the change may still be at work for as long as
        // a lock lives, and is waited for
        $logger = new TestLogger();
        $next = new RedisJsonSessionStore($this->redis, $this->prefix, 60, lockTtlMs: 400, logger: $logger);
        $status = null;
        $took = self::timed(static function () use ($next, $id, &$status): void {
            $status = $next->touch($id);
        });

        self::assertGreaterThan(0.3, $took);
        self::assertLessThan(2.0, $took);
        self::assertInstanceOf(SessionStatus::class, $status);
        self::assertSame(SessionState::Live, $status->state);
        self::assertFalse($next->isKnownEnded($id));
        self::assertSame(1, $next->get($id, ['a']));
        self::assertSame(['An id change that did not finish was undone: the session is back on its id.'], $logger->messages('warning'));
        self::assertFalse($this->exists($this->markKey($id)));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertSame(self::SHUT, $this->mark($newId));
        self::assertSame(-1, $this->arrive($newId, '[{"a":1}]', true), 'no try of the second step lands afterwards');
        self::assertTrue($next->set($id, ['b'], 2), 'the id is written again');
        self::assertSame(['a' => 1, 'b' => 2], $this->store()->all($id));
    }

    /**
     * Another request of the same browser while the change is between its
     * steps waits for the change, and finds the old id ended once it is
     * over; the session is under the new id only.
     */
    public function testARequestBetweenTheStepsWaitsForTheChangeAndFindsTheIdEnded(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $other = null;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($id, &$other): void {
            if (null === $other && self::isCall($command, $arguments, 'arrive')) {
                $other = $this->client('touch', $id, self::LOCK_TTL_MS);
                self::assertTrue($this->waitForKey($this->signalKey('touching', $id)));
                // the other request finds the change at work
                usleep(300_000);
            }
        };

        self::assertTrue($this->store(redis: $spy)->rename($id, $newId));

        self::assertInstanceOf(Process::class, $other);
        $result = $other->result();
        self::assertSame('Ended', $result['state'] ?? null);
        self::assertIsNumeric($result['ms'] ?? null);
        self::assertGreaterThan(200, $result['ms'], 'it waited');
        self::assertLessThan(self::LOCK_TTL_MS, $result['ms'], 'until the change was over');
        self::assertSame(1, $this->document($newId)['a'] ?? null);
        self::assertNull($this->document($id));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertFalse($this->exists($this->markKey($newId)));
    }

    /**
     * A change that takes longer than a lock lives is taken for failed by a
     * request meanwhile, and undone: its second step finds the new id shut,
     * so the session is on the old id only, and the change throws as a
     * failed one does. The old id is not ended for the store that tried.
     */
    public function testAChangeOvertakenByItsUndoingThrowsAndLeavesTheSessionOnTheOldId(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $other = $this->store();
        $seen = null;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($other, $id, &$seen): void {
            if (null === $seen && self::isCall($command, $arguments, 'arrive')) {
                $this->age($id);
                $seen = $other->touch($id)->state;
            }
        };
        $store = $this->store(redis: $spy);

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertInstanceOf(SlowIdChangeException::class, $e, 'a change to another id may be tried');
            self::assertSame(self::UNDONE, $e->getMessage());
        }

        self::assertSame(SessionState::Live, $seen);
        self::assertSame(1, $this->document($id)['a'] ?? null);
        self::assertFalse($this->exists($this->markKey($id)));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertNull($this->document($newId));
        self::assertSame(self::SHUT, $this->mark($newId));
        self::assertFalse($store->isKnownEnded($id));
        self::assertSame(1, $store->get($id, ['a']));
        self::assertTrue($store->set($id, ['b'], 2), 'the id is written again');
    }

    /**
     * A request undoing the change shut the new id, and has not put the
     * session back yet, when the second step comes: the step stores nothing,
     * the change puts the session back itself, and a put-back after it finds
     * the session there.
     */
    public function testASecondStepAfterTheNewIdWasShutPutsTheSessionBack(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($newId): void {
            if (self::isCall($command, $arguments, 'arrive')) {
                self::assertTrue($this->redis->set($this->markKey($newId), self::SHUT, ['PX' => 60_000]));
            }
        };
        $store = $this->store(redis: $spy);

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertInstanceOf(SlowIdChangeException::class, $e, 'a change to another id may be tried');
            self::assertSame(self::UNDONE, $e->getMessage());
        }

        self::assertSame(1, $this->document($id)['a'] ?? null);
        self::assertFalse($this->exists($this->markKey($id)));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertNull($this->document($newId));
        self::assertFalse($store->isKnownEnded($id));
        self::assertSame('back', $this->fcall('restore', [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)], [$newId, '60000']));
        self::assertSame(SessionState::Live, $this->store()->touch($id)->state);
    }

    /**
     * The new id was shut by a request undoing the change, and the change
     * cannot put the session back itself either: the copy stays aside, the
     * old id is ended for the store that tried, and a later touch of the old
     * id puts the session back.
     */
    public function testAShutNewIdWhoseSessionCannotBePutBackLeavesItForALaterTouch(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($newId): void {
            if (self::isCall($command, $arguments, 'arrive')) {
                self::assertTrue($this->redis->set($this->markKey($newId), self::SHUT, ['PX' => 60_000]));
            }

            if (self::isCall($command, $arguments, 'restore')) {
                throw new \RedisException('read error on connection');
            }
        };
        $store = $this->store(redis: $spy);

        try {
            $store->rename($id, $newId);
            self::fail('the id change went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e, 'a change still aside is not tried again');
            self::assertStringStartsWith('The session id could not be changed, and the session is kept aside until a later request puts it back on its id: ', $e->getMessage());
        }

        self::assertTrue($store->isKnownEnded($id));
        self::assertTrue($this->exists($this->movingKey($id)), 'the copy stays');
        self::assertSame($newId, $this->mark($id));
        $this->age($id);
        self::assertSame(SessionState::Live, $this->store()->touch($id)->state);
        self::assertSame(1, $this->document($id)['a'] ?? null);
        self::assertFalse($this->exists($this->movingKey($id)));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function endsBetweenTheSteps(): iterable
    {
        yield 'by a logout that follows the mark' => [false];
        yield 'by a logout after another request undid the change' => [true];
    }

    /**
     * A logout of the old id between the steps, without any failure: the
     * second step finds the new id ended, and the change answers false,
     * with nothing put back and nothing left aside.
     */
    #[DataProvider('endsBetweenTheSteps')]
    public function testAnIdEndedBetweenTheStepsAnswersFalse(bool $undoneFirst): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $other = $this->store();
        $done = false;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($other, $id, $undoneFirst, &$done): void {
            if (!$done && self::isCall($command, $arguments, 'arrive')) {
                $done = true;

                if ($undoneFirst) {
                    $this->age($id);
                    self::assertSame(SessionState::Live, $other->touch($id)->state);
                }

                $other->end($id);
            }
        };
        $store = $this->store(redis: $spy);

        self::assertFalse($store->rename($id, $newId));

        self::assertTrue($store->isKnownEnded($id));
        self::assertNull($this->document($id));
        self::assertNull($this->document($newId));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertSame($undoneFirst ? RedisJsonSessionStore::NO_SUCCESSOR : $newId, $this->mark($id));
        self::assertSame($undoneFirst ? self::SHUT : RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($newId));
        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
    }

    /**
     * The new id has the session and the copy was left behind: a touch of
     * the old id deletes the copy and finds the id ended.
     */
    public function testACopyLeftBehindBesideAnArrivedSessionIsDeleted(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $this->arrive($newId, $this->leave($id, $newId));
        $this->age($id);

        $store = $this->store();

        self::assertSame(SessionState::Ended, $store->touch($id)->state);
        self::assertTrue($store->isKnownEnded($id));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertNull($this->document($id));
        self::assertSame(1, $this->document($newId)['a'] ?? null);
        self::assertFalse($this->exists($this->markKey($newId)));
    }

    /**
     * A logout on the new id, after the session got there, ends it: the copy
     * the change left behind never brings it back on the old id.
     */
    public function testASessionEndedAfterItArrivedIsNeverBroughtBack(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $this->arrive($newId, $this->leave($id, $newId));
        $this->store()->end($newId);
        $this->age($id);

        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertNull($this->document($id));
        self::assertNull($this->document($newId));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($newId));
    }

    /**
     * A logout of the old id while its change fails: the put-back finds the
     * session ended and leaves it so.
     */
    public function testALogoutDuringAFailedChangeStaysALogout(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($id): void {
            if (self::isCall($command, $arguments, 'arrive')) {
                $this->store()->end($id);

                throw new \RedisException('read error on connection');
            }
        };

        self::assertFalse($this->store(redis: $spy)->rename($id, $newId));

        self::assertNull($this->document($id));
        self::assertNull($this->document($newId));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
        self::assertSame(SessionState::Ended, $this->store()->touch($newId)->state);
    }

    /**
     * A stranded change of an id that was ended since is not undone.
     */
    public function testAStrandedChangeOfAnEndedIdIsNotUndone(): void
    {
        $id = self::id();
        $newId = self::id();
        $this->store()->set($id, ['a'], 1);
        $this->leave($id, $newId);
        $this->store()->end($id);
        $this->age($id);

        self::assertSame(SessionState::Ended, $this->store()->touch($id)->state);
        self::assertNull($this->document($id));
        self::assertFalse($this->exists($this->movingKey($id)));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($newId));
    }

    /**
     * The copy aside lives at most as long as the session would: one that
     * expired under the new id is never put back from it.
     */
    public function testTheCopyAsideLivesNoLongerThanTheSession(): void
    {
        $id = self::id();
        $this->store()->set($id, ['a'], 1);
        $left = null;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($id, &$left): void {
            if (null === $left && self::isCall($command, $arguments, 'arrive')) {
                $left = $this->redis->pttl($this->movingKey($id));
            }
        };
        $store = new RedisJsonSessionStore($spy, $this->prefix, 30);

        self::assertTrue($store->rename($id, self::id()));

        self::assertIsInt($left);
        self::assertGreaterThan(25_000, $left);
        self::assertLessThanOrEqual(30_000, $left);
    }

    /**
     * Makes every function call of the step fail the way a lost connection
     * does, before it is sent.
     */
    private static function lose(SpyRedis $spy, string ...$steps): void
    {
        $spy->before = static function (string $command, mixed ...$arguments) use ($steps): void {
            foreach ($steps as $step) {
                if (self::isCall($command, $arguments, $step)) {
                    throw new \RedisException('read error on connection');
                }
            }
        };
    }

    /**
     * @param array<mixed> $arguments
     */
    private static function isCall(string $command, array $arguments, string $step): bool
    {
        $function = array_values($arguments)[0] ?? null;

        return 'FCALL' === $command && \is_string($function) && str_ends_with($function, '_'.$step);
    }

    private static function calls(SpyRedis $spy, string $step): int
    {
        return \count(array_filter($spy->commands, static fn (array $command): bool => \is_string($command[0]) && self::isCall($command[0], \array_slice($command, 1), $step)));
    }

    /**
     * Makes the first step of an id change look older than a lock lives, by
     * the time its mark has left.
     */
    private function age(string $id): void
    {
        self::assertTrue($this->redis->pexpire($this->markKey($id), RedisJsonSessionStore::ENDED_SECONDS * 1000 - self::LOCK_TTL_MS - 1_000));
    }

    private function mark(string $id): ?string
    {
        $mark = $this->redis->get($this->markKey($id));

        return \is_string($mark) ? $mark : null;
    }

    /**
     * The first step, as rename() takes it; answers the document it read.
     */
    private function leave(string $id, string $newId): string
    {
        $reply = $this->fcall('leave', [$this->documentKey($id), $this->markKey($id), $this->movingKey($id)], [(string) (RedisJsonSessionStore::ENDED_SECONDS * 1000), $newId, '0', '240000']);

        self::assertIsArray($reply);
        self::assertSame('left', $reply[0] ?? null);
        self::assertIsString($reply[1] ?? null);

        return $reply[1];
    }

    /**
     * The second step, as rename() takes it; $again for a later try.
     */
    private function arrive(string $newId, string $document, bool $again = false): mixed
    {
        return $this->fcall('arrive', [$this->documentKey($newId), $this->markKey($newId)], ['60000', $document, $again ? '1' : '0']);
    }

    private function movingKey(string $id): string
    {
        return $this->documentKey($id).':moving';
    }
}
