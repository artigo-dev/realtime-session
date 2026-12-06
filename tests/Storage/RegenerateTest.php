<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Storage;

use Artigo\Session\Tests\RecordingStore;
use Artigo\Session\Tests\SessionTestCase;

/**
 * How migrate() and invalidate() map onto the store, each row checked in
 * Redis: copy, rename, end and a fresh id.
 */
final class RegenerateTest extends SessionTestCase
{
    public function testMigrateCopiesAndTheOldIdStaysLive(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);

        self::assertTrue($session->migrate());

        $new = $session->getId();
        self::assertNotSame($old, $new);
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($new));
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($old));
        self::assertNull($this->mark($old));
        self::assertSame('first-user', $session->get('user'));
    }

    public function testMigrateDestroyMovesAndTheOldIdNamesTheNewOne(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);

        self::assertTrue($session->migrate(true));

        $new = $session->getId();
        self::assertNotSame($old, $new);
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($new));
        self::assertNull($this->document($old));
        self::assertSame($new, $this->mark($old));
    }

    public function testInvalidateEndsTheIdAndStartsAFreshOne(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);

        self::assertTrue($session->invalidate());

        $new = $session->getId();
        self::assertNotSame($old, $new);
        self::assertNull($this->document($old));
        self::assertSame('1', $this->mark($old), 'ended without a successor');
        self::assertSame([], $session->all());
        self::assertSame([], $this->keysOf($new), 'nothing is created for the fresh id');
    }

    public function testALoginWritesUnderTheNewId(): void
    {
        $old = $this->liveId(['_security.main.target_path' => '/account']);
        $session = $this->session($old);

        $session->migrate(true);
        $session->set('_security_main', 'token');
        $session->save();

        $new = $session->getId();
        self::assertSame(['_security.main.target_path' => '/account', '_security_main' => 'token'], $this->storedAttributes($new));
        self::assertNull($this->document($old));
        self::assertTrue($session->getStorage()->getSavedStatus()?->isLive());
    }

    public function testClearThenSetThenMigrateDestroyMovesTheSession(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);

        // a write after clear() makes the session worth moving again
        $session->getStorage()->clear();
        $session->set('fresh', 'start');
        $session->migrate(true);

        self::assertSame($session->getId(), $this->mark($old));
        self::assertSame(['fresh' => 'start'], $this->storedAttributes($session->getId()));
    }

    public function testMigrateOnAnEndedIdGivesAFreshEmptyIdAndLeavesTheSuccessorAlone(): void
    {
        foreach ([false, true] as $destroy) {
            [$old, $successor] = $this->movedSession();
            $session = $this->session($old);

            self::assertTrue($session->migrate($destroy));

            $new = $session->getId();
            self::assertNotContains($new, [$old, $successor]);
            self::assertSame([], $session->all());
            self::assertSame(['user' => 'first-user'], $this->storedAttributes($successor), 'the successor is left alone');
            self::assertNull($this->mark($successor));
            self::assertSame($successor, $this->mark($old));

            $session->set('again', 1);
            self::assertSame(['again' => 1], $this->storedAttributes($new));
        }
    }

    public function testInvalidateOnAnIdEndedBeforeTheRequestLeavesTheSuccessorAlone(): void
    {
        [$old, $successor] = $this->movedSession();
        $store = new RecordingStore($this->store());
        $session = $this->session($old, $store);

        self::assertTrue($session->invalidate());

        self::assertNotContains($session->getId(), [$old, $successor]);
        self::assertNotContains('end', $store->drain());
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($successor));
        self::assertNull($this->mark($successor));
        self::assertSame($successor, $this->mark($old));
        self::assertSame([], $this->keysOf($session->getId()));
    }

    public function testInvalidateEndsASessionMigratedTwice(): void
    {
        $first = $this->liveId(['user' => 'first-user']);
        $session = $this->session($first);
        $session->migrate(true);
        $second = $session->getId();
        $session->migrate(true);
        $third = $session->getId();

        $session->invalidate();

        foreach ([$first, $second, $third] as $id) {
            self::assertNull($this->document($id));
            self::assertNotNull($this->mark($id));
        }

        self::assertSame($second, $this->mark($first));
        self::assertSame($third, $this->mark($second));
        self::assertSame('1', $this->mark($third));
    }

    public function testAnOldCookieCannotEndTheSessionThatReplacedIt(): void
    {
        $first = $this->liveId(['user' => 'first-user']);

        // two logins in earlier requests moved the session twice
        $session = $this->session($first);
        $session->migrate(true);
        $session->save();
        $second = $session->getId();
        $session = $this->session($second);
        $session->migrate(true);
        $session->save();
        $third = $session->getId();

        // a request that still carries the first id logs out
        $stale = $this->session($first);
        self::assertTrue($stale->invalidate());

        self::assertSame(['user' => 'first-user'], $this->storedAttributes($third));
        self::assertNull($this->mark($third));
    }

    public function testInvalidateEndsTheIdsTheSessionMovedToWhileTheRequestRan(): void
    {
        $first = $this->liveId(['user' => 'first-user']);
        $logout = $this->session($first);
        self::assertSame('first-user', $logout->get('user'));

        // two logins in other requests move the session twice meanwhile
        $session = $this->session($first);
        $session->migrate(true);
        $session->save();
        $second = $session->getId();
        $session = $this->session($second);
        $session->migrate(true);
        $session->save();
        $third = $session->getId();

        self::assertTrue($logout->invalidate());

        foreach ([$first, $second, $third] as $id) {
            self::assertNull($this->document($id));
        }

        self::assertSame('1', $this->mark($third));
        self::assertNotContains($logout->getId(), [$first, $second, $third]);
    }

    public function testInvalidateAfterADroppedWriteStillEndsTheSessionThatMovedOn(): void
    {
        $first = $this->liveId(['user' => 'first-user']);
        $logout = $this->session($first);
        $logout->start();

        $session = $this->session($first);
        $session->migrate(true);
        $session->save();
        $second = $session->getId();

        // the write finds the id ended, so the storage knows it before invalidate()
        $logout->set('user', 'second-user');
        self::assertTrue($logout->isEnded());
        self::assertTrue($logout->invalidate());

        self::assertNull($this->document($second));
        self::assertSame('1', $this->mark($second));
    }

    public function testMigrateWithoutADocumentGivesAFreshId(): void
    {
        $unknown = self::unusedId();
        $session = $this->session($unknown);

        self::assertTrue($session->migrate(true));

        self::assertNotSame($unknown, $session->getId());
        self::assertSame([], $this->keysOf($unknown));
        self::assertSame([], $this->keysOf($session->getId()));
    }

    public function testMigrateAfterAnotherRequestEndedTheIdGivesAFreshId(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);
        $session->start();

        // a logout in another request, after this one started
        $this->session($old)->invalidate();

        self::assertTrue($session->migrate(true));
        self::assertNotSame($old, $session->getId());
        self::assertSame([], $session->all());

        $session->set('again', 1);
        self::assertSame(['again' => 1], $this->storedAttributes($session->getId()));
    }

    public function testAnIdChangeGivesBackTheLocks(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);
        $session->getLocked('user');
        self::assertTrue($this->exists($this->documentKey($old).':lock:["_sf2_attributes","user"]'));

        $session->migrate();

        self::assertFalse($this->exists($this->documentKey($old).':lock:["_sf2_attributes","user"]'));

        // another request takes the value at once
        $other = $this->session($old);
        $startedAt = hrtime(true);
        $other->update('user', static fn (mixed $user): string => 'second-user');
        self::assertLessThan(1.0, (hrtime(true) - $startedAt) / 1e9);
    }

    public function testTheCookieLifetimeOfAnIdChangeIsKept(): void
    {
        $session = $this->session($this->liveId());

        self::assertNull($session->getStorage()->getCookieLifetime());
        $session->migrate(true, 3600);
        self::assertSame(3600, $session->getStorage()->getCookieLifetime());
        self::assertSame(3600, $session->getStorage()->getMetadataBag()->getLifetime());
    }

    /**
     * An id whose session moved on to another id, which holds it.
     *
     * @return array{string, string}
     */
    private function movedSession(): array
    {
        $old = $this->liveId(['user' => 'first-user']);
        $session = $this->session($old);
        $session->migrate(true);
        $session->save();

        return [$old, $session->getId()];
    }
}
