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
use Artigo\Session\Storage\RealtimeSessionStorage;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Store\StoreException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;

/**
 * A request whose id is ended, told apart by the touch that starts the
 * session on it.
 *
 * Ended before the request came, the id is not taken over: reads answer the
 * defaults, the first write goes to a fresh id and every write after it is
 * kept there, and the id that replaced the old one is never reached.
 *
 * Ended by another request while this one runs, reads answer the defaults,
 * writes are dropped and logged at debug level, and no fresh id is taken.
 * Nothing throws and nothing is created. An error of the store is thrown.
 */
final class EndedSessionTest extends SessionTestCase
{
    public function testAnIdEndedBeforeTheRequestReadsAsNothing(): void
    {
        $id = $this->endedId();
        $session = $this->session($id);

        self::assertSame('default', $session->get('user', 'default'));
        self::assertFalse($session->has('user'));
        self::assertSame([], $session->all());
        self::assertSame(['none'], $this->flashes($session)->peek('notice', ['none']));
        self::assertSame([], $this->flashes($session)->peekAll());
        self::assertFalse($this->flashes($session)->has('notice'));
        self::assertTrue($session->isEmpty());
        self::assertFalse($session->isEnded(), 'the request starts anew rather than on an ended session');
        self::assertSame($id, $session->getId(), 'no id is issued by reading');
        self::assertSame([$this->markKey($id)], $this->keysOf($id));

        $session->save();
        self::assertTrue($session->getStorage()->getSavedStatus()?->isEmpty());
        self::assertTrue($session->getStorage()->wasEndedElsewhere(), 'the browser may hold a newer cookie');
    }

    public function testAnIdEndedBeforeTheRequestWritesToAFreshId(): void
    {
        $id = $this->endedId();
        $logger = new TestLogger();
        $session = $this->session($id, logger: $logger);

        $session->set('user', 'second-user');
        $fresh = $session->getId();
        self::assertNotSame($id, $fresh);
        $session->replace(['user' => 'second-user', 'cart' => ['sku-1' => 1]]);
        self::assertSame(1, $session->increment('visits'));
        $session->append('seen', 'page');
        self::assertSame(2, $session->update('visits', static fn (mixed $visits): int => (\is_int($visits) ? $visits : 0) + 1));
        $this->flashes($session)->add('notice', 'saved');
        self::assertSame(['second-user'], [$session->getLocked('user')]);
        $session->set('user', 'third-user');
        $session->save();

        self::assertSame($fresh, $session->getId(), 'one fresh id for every write');
        self::assertFalse($session->isEnded());
        self::assertTrue($session->getStorage()->getSavedStatus()?->isLive());
        self::assertSame(['user' => 'third-user', 'cart' => ['sku-1' => 1], 'visits' => 2, 'seen' => ['page']], $this->storedAttributes($fresh));
        self::assertSame(['notice' => ['saved']], $this->document($fresh)['_symfony_flashes'] ?? null);
        self::assertSame([$this->markKey($id)], $this->keysOf($id), 'nothing comes back under the ended id');
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($id));
        self::assertSame([], $logger->messages('debug'), 'nothing was dropped');
    }

    /**
     * A login moved the session on; a request with the cookie from before
     * the login never reaches the session it moved to, whatever it does.
     */
    public function testAnIdMovedOnBeforeTheRequestNeverLeadsToTheSessionThatReplacedIt(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $login = $this->session($id);
        $login->migrate(true);
        $login->set('_security_main', 'token');
        $login->save();
        $successor = $login->getId();
        $before = $this->storedAttributes($successor);

        $session = $this->session($id);
        self::assertNull($session->get('_security_main'));
        self::assertNull($session->get('user'));
        $session->set('cart', ['sku-1' => 1]);
        $session->save();

        self::assertNotContains($session->getId(), [$id, $successor]);
        self::assertSame(['cart' => ['sku-1' => 1]], $this->storedAttributes($session->getId()));
        self::assertSame($before, $this->storedAttributes($successor), 'the session that replaced it is as it was');
        self::assertSame($successor, $this->mark($id));
    }

    public function testTwoRequestsWithTheSameEndedIdEachWriteToAFreshIdOfTheirOwn(): void
    {
        $id = $this->endedId();
        $first = $this->session($id);
        $second = $this->session($id);
        self::assertNull($first->get('user'));
        self::assertNull($second->get('user'));

        $first->set('tab', 'first');
        $second->set('tab', 'second');
        $first->getFlashBag()->add('notice', 'first');
        $second->getFlashBag()->add('notice', 'second');
        $first->save();
        $second->save();

        self::assertNotContains($first->getId(), [$id, $second->getId()]);
        self::assertNotSame($id, $second->getId());
        self::assertSame(['tab' => 'first'], $this->storedAttributes($first->getId()));
        self::assertSame(['tab' => 'second'], $this->storedAttributes($second->getId()));
        self::assertSame(['notice' => ['second']], $this->document($second->getId())['_symfony_flashes'] ?? null);
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
    }

    /**
     * Where the line runs: the touch that starts the session on the id.
     * Ended after it, the request's writes are dropped and it keeps its id.
     */
    public function testWritesAfterTheIdWasEndedWhileTheRequestRanDoNothing(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $logger = new TestLogger();
        $session = $this->session($id, logger: $logger);
        $session->start();
        $this->session($id)->invalidate();

        $session->set('user', 'second-user');
        $session->replace(['user' => 'second-user']);
        self::assertNull($session->remove('user'));
        $session->clear();
        self::assertSame('result', $session->update('visits', static fn (mixed $visits): string => null === $visits ? 'result' : 'not null'));
        self::assertNull($session->increment('visits'));
        $session->append('seen', 'page');
        $session->release('user');
        $this->flashes($session)->add('notice', 'saved');
        $this->flashes($session)->set('notice', 'saved');
        $this->flashes($session)->setAll(['notice' => ['saved']]);
        self::assertSame([], $this->flashes($session)->get('notice'));
        self::assertSame([], $this->flashes($session)->all());
        $session->save();

        self::assertSame($id, $session->getId(), 'a dropped write takes no fresh id');
        self::assertTrue($session->isEnded());
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
        self::assertTrue($session->getStorage()->getSavedStatus()?->isEnded());
        self::assertSame([], $logger->messages('warning'));
        self::assertSame([], $logger->messages('error'));
        self::assertContains('The session id is ended; the set was dropped.', $logger->messages('debug'));
        self::assertContains('The session id is ended; the add was dropped.', $logger->messages('debug'));
    }

    /**
     * A session saved and used again in the same request starts again with
     * a touch; that touch finding the id ended still counts as while the
     * request ran.
     */
    public function testAnIdEndedBetweenTwoStartsDropsTheWritesAfter(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        self::assertSame('first-user', $session->get('user'));
        $session->save();
        $this->session($id)->invalidate();

        $session->set('user', 'second-user');
        $session->save();

        self::assertTrue($session->isEnded());
        self::assertSame($id, $session->getId());
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
    }

    public function testAnIdEndedWhileTheRequestRunsDropsTheWritesAfter(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $logger = new TestLogger();
        $session = $this->session($id, logger: $logger);
        self::assertSame('first-user', $session->get('user'));
        self::assertFalse($session->isEnded());

        // a logout in another request of the same browser
        $this->session($id)->invalidate();

        $session->set('user', 'second-user');

        self::assertTrue($session->isEnded());
        self::assertNull($this->document($id));
        self::assertSame('default', $session->get('user', 'default'));
        self::assertSame(['The session id is ended; the set was dropped.'], $logger->messages('debug'));

        $session->save();
        self::assertTrue($session->getStorage()->getSavedStatus()?->isEnded());
    }

    /**
     * @param \Closure(RealtimeSession): mixed $write
     */
    #[DataProvider('writes')]
    public function testEachWriteThatFindsTheIdEndedSaysSo(\Closure $write): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        $session->start();
        $this->session($id)->invalidate();
        self::assertFalse($session->isEnded());

        $write($session);

        self::assertTrue($session->isEnded());
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeSession): mixed}>
     */
    public static function writes(): iterable
    {
        yield 'set' => [static fn (RealtimeSession $session) => $session->set('user', 'second-user')];
        yield 'replace' => [static fn (RealtimeSession $session) => $session->replace(['user' => 'second-user'])];
        yield 'update' => [static fn (RealtimeSession $session): mixed => $session->update('visits', static fn (mixed $visits): int => 1)];
        yield 'increment' => [static fn (RealtimeSession $session): int|float|null => $session->increment('visits')];
        yield 'append' => [static fn (RealtimeSession $session) => $session->append('seen', 'page')];
        yield 'flash add' => [static fn (RealtimeSession $session) => $session->getFlashBag()->add('notice', 'saved')];
        yield 'flash set' => [static fn (RealtimeSession $session) => $session->getFlashBag()->set('notice', 'saved')];
        yield 'flash setAll' => [static fn (RealtimeSession $session) => $session->getFlashBag()->setAll(['notice' => ['saved']])];
        yield 'remove' => [static fn (RealtimeSession $session): mixed => $session->remove('user')];
        yield 'clear' => [static fn (RealtimeSession $session) => $session->clear()];
        yield 'flash get' => [static fn (RealtimeSession $session): array => $session->getFlashBag()->get('notice')];
        yield 'getLocked' => [static fn (RealtimeSession $session): mixed => $session->getLocked('user')];
    }

    /**
     * A request that ran on the session when another one ended it cannot
     * bring it back, however long it runs: the mark has run out, but the
     * store that served it had seen the document.
     *
     * @param \Closure(RealtimeSession): mixed $write
     */
    #[DataProvider('writes')]
    public function testAWriteLongAfterTheIdWasEndedBringsNothingBack(\Closure $write): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        $session->start();
        $this->session($id)->invalidate();
        // the mark gone, as after its lifetime
        $this->redis->del($this->markKey($id));

        $write($session);
        $session->save();

        self::assertTrue($session->isEnded());
        self::assertSame([], $this->keysOf($id), 'no document, mark or lock');
        self::assertSame($id, $session->getId());
        self::assertTrue($session->getStorage()->getSavedStatus()?->isEnded());
    }

    public function testAnIdChangeLongAfterTheIdWasEndedGivesAFreshEmptyId(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        $session->start();
        $this->session($id)->invalidate();
        $this->redis->del($this->markKey($id));

        self::assertTrue($session->migrate(true));

        self::assertNotSame($id, $session->getId());
        self::assertSame([], $session->all());
        self::assertFalse($this->exists($this->documentKey($id)));
        self::assertSame([], $this->keysOf($session->getId()), 'the fresh id has nothing yet');
        self::assertNotSame($session->getId(), $this->mark($id), 'the old id names no successor');
    }

    public function testASessionThatExpiredWhileTheRequestRanReadsAsEnded(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $logger = new TestLogger();
        $session = $this->session($id, logger: $logger);
        self::assertSame('first-user', $session->get('user'));

        // the document gone, as at its expiry
        $this->redis->del($this->documentKey($id));
        $session->set('user', 'second-user');

        self::assertTrue($session->isEnded());
        self::assertSame([], $this->keysOf($id));
        self::assertSame('default', $session->get('user', 'default'));
        self::assertSame(['The session id is ended; the set was dropped.'], $logger->messages('debug'));
    }

    /**
     * @param \Closure(RealtimeSession): mixed $read
     */
    #[DataProvider('reads')]
    public function testEachReadThatFindsTheIdEndedSaysSo(\Closure $read): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        $session->start();
        $this->session($id)->invalidate();
        self::assertFalse($session->isEnded());

        $read($session);

        self::assertTrue($session->isEnded());
        self::assertSame([$this->markKey($id)], $this->keysOf($id));
    }

    /**
     * @param \Closure(RealtimeSession): mixed $read
     */
    #[DataProvider('reads')]
    public function testEachReadThatFindsTheSessionExpiredSaysSo(\Closure $read): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        $session->start();
        // the document gone, as at its expiry
        $this->redis->del($this->documentKey($id));
        self::assertFalse($session->isEnded());

        $read($session);

        self::assertTrue($session->isEnded());
        self::assertSame([], $this->keysOf($id));
    }

    /**
     * Between two requests of a worker the store forgets the ids it saw, so
     * that they do not pile up and none counts for the next request.
     */
    public function testAResetMakesTheStoreForgetTheIdsItSaw(): void
    {
        $store = $this->store();
        $session = $this->session('', $store);
        $session->set('user', 'first-user');
        $id = $session->getId();
        $this->redis->del($this->documentKey($id));

        $session->getStorage()->reset();

        self::assertTrue($store->set($id, ['_sf2_attributes', 'user'], 'second-user'), 'the store takes the id as any other');
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeSession): mixed}>
     */
    public static function reads(): iterable
    {
        yield 'get' => [static fn (RealtimeSession $session): mixed => $session->get('user')];
        yield 'has' => [static fn (RealtimeSession $session): bool => $session->has('user')];
        yield 'all' => [static fn (RealtimeSession $session): array => $session->all()];
        yield 'getLocked' => [static fn (RealtimeSession $session): mixed => $session->getLocked('user')];
        yield 'flash peek' => [static fn (RealtimeSession $session): array => $session->getFlashBag()->peekAll()];
    }

    /**
     * Another storage on the same store takes the id up as a request of its
     * own would: an id without a document is not taken over, and its first
     * write goes to a fresh id.
     */
    public function testWhatTheStoreLearntForOneStorageIsNotAnothers(): void
    {
        $store = $this->store();
        $first = $this->session('', $store);
        $first->set('user', 'first-user');
        $id = $first->getId();
        $first->save();
        // the document gone, as at its expiry
        $this->redis->del($this->documentKey($id));

        $second = $this->session($id, $store);
        $second->set('user', 'second-user');

        self::assertFalse($second->isEnded());
        self::assertNotSame($id, $second->getId());
        self::assertSame('second-user', $this->storedAttributes($second->getId())['user'] ?? null);
        self::assertSame([], $this->keysOf($id));
    }

    public function testAnUpdateAfterTheIdWasEndedWritesNothing(): void
    {
        $id = $this->liveId(['visits' => 1]);
        $session = $this->session($id);
        $session->start();
        $this->session($id)->invalidate();

        self::assertSame(1, $session->update('visits', static fn (mixed $visits): int => null === $visits ? 1 : 99));
        self::assertTrue($session->isEnded());
        self::assertNull($this->document($id));
        self::assertSame([$this->markKey($id)], $this->keysOf($id), 'no lock is left');
    }

    public function testAnIdEndedBetweenTwoStartsIsSeenAtTheSecond(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        self::assertSame('first-user', $session->get('user'));
        $session->save();

        $this->session($id)->invalidate();

        self::assertNull($session->get('user'));
        self::assertTrue($session->isEnded());
    }

    public function testASaveSeesAnIdEndedWithoutAnyUseAfter(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $session = $this->session($id);
        self::assertSame('first-user', $session->get('user'));
        $this->session($id)->invalidate();

        $session->save();

        self::assertTrue($session->getStorage()->getSavedStatus()?->isEnded());
        self::assertTrue($session->isEnded());
    }

    /**
     * @param \Closure(RealtimeSession): mixed $operation
     */
    #[DataProvider('operations')]
    public function testAnErrorOfTheStoreIsThrown(\Closure $operation): void
    {
        $session = new RealtimeSession(new RealtimeSessionStorage(new FailingStore($this->store())));
        $session->setId($this->liveId());
        $session->start();

        $this->expectException(StoreException::class);
        $operation($session);
    }

    /**
     * @return iterable<string, array{\Closure(RealtimeSession): mixed}>
     */
    public static function operations(): iterable
    {
        yield 'get' => [static fn (RealtimeSession $session): mixed => $session->get('user')];
        yield 'set' => [static fn (RealtimeSession $session) => $session->set('user', 'first-user')];
        yield 'update' => [static fn (RealtimeSession $session): mixed => $session->update('user', static fn (mixed $user): mixed => $user)];
        yield 'flash' => [static fn (RealtimeSession $session) => $session->getFlashBag()->add('notice', 'saved')];
        yield 'migrate' => [static fn (RealtimeSession $session): bool => $session->migrate(true)];
        yield 'invalidate' => [static fn (RealtimeSession $session): bool => $session->invalidate()];
        yield 'save' => [static fn (RealtimeSession $session) => $session->save()];
    }

    private function endedId(): string
    {
        $id = $this->liveId(['user' => 'first-user']);
        $this->session($id)->invalidate();
        self::assertNotNull($this->mark($id));

        return $id;
    }

    private function flashes(RealtimeSession $session): FlashBagInterface
    {
        return $session->getFlashBag();
    }

    protected function session(string $id = '', ?SessionStoreInterface $store = null, ?TestLogger $logger = null): RealtimeSession
    {
        $storage = $this->storage($store, logger: $logger);
        $storage->setId($id);

        return new RealtimeSession($storage);
    }
}
