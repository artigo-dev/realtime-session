<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\Storage;

use Artigo\Session\Attribute\RealtimeAttributeBag;
use Artigo\Session\RealtimeSession;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SessionState;
use Artigo\Session\Store\SessionStoreInterface;
use Artigo\Session\Store\SlowIdChangeException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Store\UnstorableValueException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\RecordingStore;
use Artigo\Session\Tests\SessionTestCase;
use Artigo\Session\Tests\Store\SpyRedis;
use Artigo\Session\Tests\TestLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A login whose id change fails, as the storage takes it: a change another
 * request undid because it was too slow is tried once more, to another new
 * id, and no other failure is; once the change failed for good, the request
 * writes nothing more, so the token the firewall stores at the response
 * never signs in the id that did not change.
 */
final class FailedIdChangeTest extends SessionTestCase
{
    /**
     * The lock lifetime of the stores of SessionTestCase.
     */
    private const LOCK_TTL_MS = 3_000;

    /**
     * What the storage logs at the first write it drops.
     */
    private const DROPPED = 'The session id could not be changed, so what this request writes to the session from now on is not stored.';

    private const RETRIED = 'The session id could not be changed in time; it is changed once more, to another id.';

    public function testALoginAnotherRequestOvertookIsTriedOnceMoreToAnotherIdAndGoesThrough(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = $this->overtaking($id, 1);
        $store = new RecordingStore($this->storeOn($spy));
        $logger = new TestLogger();
        $session = $this->sessionOn($store, $id, $logger);
        $session->start();

        try {
            self::assertTrue($session->migrate(true));
        } catch (StoreException $e) {
            self::fail('the login was not tried once more: '.$e->getMessage());
        }

        $new = $session->getId();
        self::assertSame(2, self::renames($store));
        $tried = $this->newIds($spy);
        self::assertCount(2, $tried);
        self::assertSame($new, $tried[1]);
        self::assertNotContains($tried[0], [$id, $new]);
        self::assertFalse($session->isReadOnly());
        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($new));
        self::assertNull($this->document($id));
        self::assertSame($new, $this->mark($id));
        self::assertNull($this->document($tried[0]));
        self::assertSame('0', $this->mark($tried[0]), 'the first new id is shut');
        self::assertSame([self::RETRIED], $logger->messages('info'));

        $session->set('_security_main', 'token');
        self::assertSame(['cart' => ['sku-1' => 2], '_security_main' => 'token'], $this->storedAttributes($new));
        self::assertSame([], $logger->messages('warning'));
    }

    /**
     * Overtaken at its second try too, the login throws, and is not tried a
     * third time. The request stays on its id and reads it, and every write
     * after it is dropped; the warning is logged once.
     */
    public function testALoginOvertakenTwiceThrowsAndTheRequestWritesNothingMore(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = $this->overtaking($id, \PHP_INT_MAX);
        $store = new RecordingStore($this->storeOn($spy));
        $logger = new TestLogger();
        $session = $this->sessionOn($store, $id, $logger);
        $session->start();

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException $e) {
            self::assertInstanceOf(SlowIdChangeException::class, $e);
            self::assertSame('The session id could not be changed in time, so the change was undone; the session stays on its id.', $e->getMessage());
        }

        self::assertSame(2, self::renames($store), 'tried once more, and no more');
        self::assertCount(2, $this->newIds($spy));
        self::assertSame($id, $session->getId());
        self::assertTrue($session->isReadOnly());
        self::assertFalse($session->isEnded());
        self::assertSame(['sku-1' => 2], $session->get('cart'));

        $session->set('_security_main', 'token');
        $session->getFlashBag()->add('notice', 'Welcome.');
        $calls = \count($store->calls);
        $session->save();

        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
        self::assertNull($this->document($id)['_symfony_flashes'] ?? null);
        self::assertSame([self::DROPPED], $logger->messages('warning'), 'logged once');
        self::assertSame(['The session id could not be changed in this request; the add was dropped.'], $logger->messages('debug'));
        self::assertNull($this->mark($id));
        self::assertSame(['releaseAll'], \array_slice($store->calls, $calls), 'save() gives the locks back and renews nothing');
        self::assertNull($session->getStorage()->getSavedStatus());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function logoutsBetweenTheSteps(): iterable
    {
        yield 'by a logout that follows the mark' => [false];
        yield 'by a logout after another request undid the change' => [true];
    }

    /**
     * The old id really ended between the steps: the login goes on on a
     * fresh, empty id, and is not tried again.
     */
    #[DataProvider('logoutsBetweenTheSteps')]
    public function testALoginWhoseIdALogoutEndedBetweenTheStepsIsNotTriedAgain(bool $undoneFirst): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $done = false;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($id, $undoneFirst, &$done): void {
            if ($done || !self::isCall($command, $arguments, 'arrive')) {
                return;
            }

            $done = true;

            if ($undoneFirst) {
                $this->age($id);
                self::assertSame(SessionState::Live, $this->store()->touch($id)->state);
            }

            $this->store()->end($id);
        };
        $store = new RecordingStore($this->storeOn($spy));
        $session = $this->sessionOn($store, $id);
        $session->start();

        self::assertTrue($session->migrate(true));

        self::assertSame(1, self::renames($store));
        self::assertNotSame($id, $session->getId());
        self::assertFalse($session->isReadOnly());
        self::assertSame([], $session->all());

        $session->set('_security_main', 'token');
        self::assertSame(['_security_main' => 'token'], $this->storedAttributes($session->getId()));
        self::assertNull($this->document($id));
    }

    /**
     * The change failed halfway and could not be put back: the session is
     * aside, the login is not tried again, and the request writes nothing
     * more; the next request has the session back, without the token.
     */
    public function testALoginKeptAsideIsNotTriedAgainAndWritesNothingMore(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        self::lose($spy, 'arrive', 'shut', 'restore');
        $store = new RecordingStore($this->storeOn($spy));
        $logger = new TestLogger();
        $session = $this->sessionOn($store, $id, $logger);
        $session->start();

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e);
            self::assertStringStartsWith('The session id could not be changed, and the session is kept aside', $e->getMessage());
        }

        self::assertSame(1, self::renames($store));
        self::assertSame($id, $session->getId());
        self::assertTrue($session->isReadOnly());

        $spy->before = null;
        $session->set('_security_main', 'token');
        $session->save();

        self::assertSame([self::DROPPED], $logger->messages('warning'));
        self::assertTrue($this->exists($this->documentKey($id).':moving'), 'the session is aside');
        $this->age($id);
        self::assertSame(['cart' => ['sku-1' => 2]], $this->session($id)->all(), 'back, without the token');
    }

    /**
     * The first step of the change went unanswered each time it was asked,
     * so the session never moved: the request still reads it, and the
     * token written after is not stored on it.
     */
    public function testALoginWhoseFirstStepWentUnansweredWritesNothingMore(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        self::lose($spy, 'leave');
        $store = new RecordingStore($this->storeOn($spy));
        $session = $this->sessionOn($store, $id);
        $session->start();

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException $e) {
            self::assertNotInstanceOf(SlowIdChangeException::class, $e);
            self::assertStringContainsString('read error on connection', $e->getMessage());
        }

        self::assertSame(1, self::renames($store));
        self::assertNull($this->mark($id), 'the session never moved');
        self::assertTrue($session->isReadOnly());
        self::assertSame(['sku-1' => 2], $session->get('cart'));

        $spy->before = null;
        $session->set('_security_main', 'token');
        $session->save();

        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
        self::assertSame(['cart' => ['sku-1' => 2]], $this->session($id)->all());
    }

    /**
     * Each write, and what it answers in a request whose login failed: a
     * removal answers what it leaves, update() hands its closure the stored
     * value, getLocked() reads it.
     *
     * @return iterable<string, array{\Closure(RealtimeSession): mixed, mixed}>
     */
    public static function writes(): iterable
    {
        yield 'set' => [static function (RealtimeSession $session): mixed {
            $session->set('cart', 'changed');

            return null;
        }, null];
        yield 'replace' => [static function (RealtimeSession $session): mixed {
            $session->replace(['cart' => 'changed']);

            return null;
        }, null];
        yield 'remove' => [static fn (RealtimeSession $session): mixed => $session->remove('cart'), ['sku-1' => 2]];
        yield 'clear of the bag' => [static fn (RealtimeSession $session): mixed => self::attributeBag($session)->clear(), ['cart' => ['sku-1' => 2]]];
        yield 'clear' => [static function (RealtimeSession $session): mixed {
            $session->clear();

            return null;
        }, null];
        yield 'increment' => [static fn (RealtimeSession $session): mixed => $session->increment(['cart', 'sku-1']), null];
        yield 'append' => [static function (RealtimeSession $session): mixed {
            $session->append('history', 'page');

            return null;
        }, null];
        yield 'update' => [static fn (RealtimeSession $session): mixed => $session->update('cart', static fn (mixed $cart): array => ['seen' => $cart]), ['seen' => ['sku-1' => 2]]];
        yield 'getLocked' => [static fn (RealtimeSession $session): mixed => $session->getLocked('cart'), ['sku-1' => 2]];
        yield 'flash add' => [static function (RealtimeSession $session): mixed {
            $session->getFlashBag()->add('notice', 'changed');

            return null;
        }, null];
        yield 'flash set' => [static function (RealtimeSession $session): mixed {
            $session->getFlashBag()->set('notice', ['changed']);

            return null;
        }, null];
        yield 'flash setAll' => [static function (RealtimeSession $session): mixed {
            $session->getFlashBag()->setAll(['notice' => ['changed']]);

            return null;
        }, null];
        yield 'flash get' => [static fn (RealtimeSession $session): mixed => $session->getFlashBag()->get('notice'), ['kept']];
        yield 'flash all' => [static fn (RealtimeSession $session): mixed => $session->getFlashBag()->all(), ['notice' => ['kept']]];
    }

    /**
     * @param \Closure(RealtimeSession): mixed $write
     */
    #[DataProvider('writes')]
    public function testEveryWriteOfARequestWhoseLoginFailedIsDroppedAndReadsAnswer(\Closure $write, mixed $answer): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $this->session($id)->getFlashBag()->add('notice', 'kept');
        $before = $this->values($id);
        $logger = new TestLogger();
        $session = $this->failedLogin($id, $logger);

        self::assertSame($answer, $write($session));

        self::assertSame($before, $this->values($id));
        self::assertSame([self::DROPPED], $logger->messages('warning'));
        self::assertSame(['sku-1' => 2], $session->get('cart'), 'reads answer the stored values');
        self::assertSame(['notice' => ['kept']], $session->getFlashBag()->peekAll());
        self::assertSame([$this->documentKey($id)], $this->keysOf($id), 'no lock, no mark');

        $session->save();

        self::assertSame($before, $this->values($id));
        self::assertNull($session->getStorage()->getSavedStatus());
    }

    /**
     * A bag that is not this package's is written back at save(); in a
     * request whose login failed it is not, and its value is not even
     * checked, which could throw on the way out.
     */
    public function testABagNotOfThisPackageIsNotWrittenBackAfterAFailedLogin(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $storage = $this->storage($this->storeOn($spy), logger: $logger);
        $storage->setId($id);
        $storage->registerBag(new RealtimeAttributeBag($storage));
        $app = new AttributeBag('_app');
        $app->setName('app');
        $storage->registerBag($app);
        $storage->start();
        self::lose($spy, 'leave');

        try {
            $storage->regenerate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        $app->set('token', 'token');
        $app->set('closure', static fn (): null => null);

        try {
            $storage->save();
        } catch (UnstorableValueException $e) {
            self::fail('the part was checked on the way out: '.$e->getMessage());
        }

        self::assertArrayNotHasKey('_app', $this->document($id) ?? []);
        self::assertSame([self::DROPPED], $logger->messages('warning'));
    }

    /**
     * A logout after the failed login still ends the session, and the
     * request writes again, to the fresh id it is on then.
     */
    public function testAnInvalidateAfterAFailedLoginEndsTheSessionAndTheRequestWritesAgain(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $session = $this->failedLogin($id);

        self::assertTrue($session->invalidate());

        self::assertFalse($session->isReadOnly());
        self::assertNull($this->document($id));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($id));
        $session->getFlashBag()->add('notice', 'You are signed out.');
        self::assertSame(['notice' => ['You are signed out.']], $this->document($session->getId())['_symfony_flashes'] ?? null);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function laterIdChanges(): iterable
    {
        yield 'a move' => [true];
        yield 'a copy' => [false];
    }

    /**
     * An id change tried again in the same request that goes through puts
     * the session on another id as any change does, and the request writes
     * again, to that id only.
     */
    #[DataProvider('laterIdChanges')]
    public function testAnIdChangeThatGoesThroughLaterInTheRequestEndsTheReadOnly(bool $destroy): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $session = $this->failedLogin($id);

        self::assertTrue($session->migrate($destroy));

        $new = $session->getId();
        self::assertNotSame($id, $new);
        self::assertFalse($session->isReadOnly());
        self::assertSame($destroy ? $new : null, $this->mark($id));
        $session->set('_security_main', 'token');
        self::assertSame(['cart' => ['sku-1' => 2], '_security_main' => 'token'], $this->storedAttributes($new));
        self::assertSame($destroy ? null : ['cart' => ['sku-1' => 2]], $this->storedAttributes($id), 'the old id took nothing');
    }

    /**
     * A copy that fails leaves the id as live as a copy would, and the
     * request goes on writing to it.
     */
    public function testACopyThatFailsLeavesTheRequestWriting(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        $session = $this->sessionOn($this->storeOn($spy), $id);
        $session->start();
        self::lose($spy, 'snapshot');

        try {
            $session->migrate();
            self::fail('the copy went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertFalse($session->isReadOnly());
        $session->set('note', 'kept');
        self::assertSame(['cart' => ['sku-1' => 2], 'note' => 'kept'], $this->storedAttributes($id));
    }

    /**
     * The listener resets its sessions between two requests of a worker,
     * through kernel.reset: a storage used again after it writes as any
     * other does.
     */
    public function testTheResetBetweenTwoRequestsOfAWorkerEndsTheReadOnly(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        $listener = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => $this->storeOn($spy)));
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = new Request();
        $request->cookies->set('PHPSESSID', $id);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $session = $request->getSession();
        self::assertInstanceOf(RealtimeSession::class, $session);
        $session->start();
        self::lose($spy, 'leave');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));

        $listener->reset();

        self::assertFalse($session->isReadOnly());
        $session->getStorage()->setId($id);
        $session->set('note', 'next request');
        self::assertSame(['cart' => ['sku-1' => 2], 'note' => 'next request'], $this->storedAttributes($id));
    }

    /**
     * A session on the id whose login failed: the first step of its id
     * change went unanswered, and the client answers again afterwards.
     */
    private function failedLogin(string $id, ?TestLogger $logger = null): RealtimeSession
    {
        $spy = Connection::connect(new SpyRedis());
        $session = $this->sessionOn($this->storeOn($spy), $id, $logger);
        $session->start();
        self::lose($spy, 'leave');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());

        return $session;
    }

    /**
     * A client on which each of the first $times id changes of $id is
     * overtaken: just before its second step, another request finds the
     * change older than a lock lives and undoes it.
     */
    private function overtaking(string $id, int $times): SpyRedis
    {
        $spy = Connection::connect(new SpyRedis());
        $count = 0;
        $spy->before = function (string $command, mixed ...$arguments) use ($id, $times, &$count): void {
            if (!self::isCall($command, $arguments, 'arrive') || ++$count > $times) {
                return;
            }

            $this->age($id);
            self::assertSame(SessionState::Live, $this->store()->touch($id)->state);
        };

        return $spy;
    }

    /**
     * Makes the first step of an id change look older than a lock lives, by
     * the time its mark has left.
     */
    private function age(string $id): void
    {
        self::assertTrue($this->redis->pexpire($this->markKey($id), RedisJsonSessionStore::ENDED_SECONDS * 1000 - self::LOCK_TTL_MS - 1_000));
    }

    /**
     * Makes every function call of the steps fail the way a lost connection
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

        return \in_array($command, ['FCALL', 'FCALL_RO'], true) && \is_string($function) && str_ends_with($function, '_'.$step);
    }

    /**
     * The new ids the second steps were sent for, in order.
     *
     * @return list<string>
     */
    private function newIds(SpyRedis $spy): array
    {
        $ids = [];

        foreach ($spy->functionCalls() as [$function, $keys]) {
            if (str_ends_with($function, '_arrive')) {
                $ids[] = substr($keys[0] ?? '', \strlen($this->prefix) + 2, -1);
            }
        }

        return $ids;
    }

    private static function renames(RecordingStore $store): int
    {
        return \count(array_keys($store->calls, 'rename', true));
    }

    private function storeOn(SpyRedis $spy): RedisJsonSessionStore
    {
        return new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: self::LOCK_TTL_MS);
    }

    private function sessionOn(SessionStoreInterface $store, string $id, ?TestLogger $logger = null): RealtimeSession
    {
        $storage = $this->storage($store, logger: $logger);
        $storage->setId($id);

        return new RealtimeSession($storage);
    }

    /**
     * What the id's document holds, without the store's metadata.
     *
     * @return array<array-key, mixed>|null
     */
    private function values(string $id): ?array
    {
        $document = $this->document($id);
        unset($document['_meta']);

        return $document;
    }

    private static function attributeBag(RealtimeSession $session): RealtimeAttributeBag
    {
        $bag = $session->getBag('attributes');
        self::assertInstanceOf(RealtimeAttributeBag::class, $bag);

        return $bag;
    }
}
