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
 * stores nothing more but flash messages, so the token the firewall stores
 * at the response never signs in the id that did not change, and a message
 * about the failure reaches the next page.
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
    private const DROPPED = 'The session id could not be changed, so what this request writes to the session from now on is not stored, but flash messages on the session it arrived with.';

    /**
     * What the storage logs for a flash write the store failed at in a
     * read-only request, the operation in place of %s.
     */
    private const FLASH_FAILED = 'The session store failed at a flash message after the session id could not be changed; the %s was not finished: ';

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
     * after it but a flash message is dropped; the warning is logged once.
     */
    public function testALoginOvertakenTwiceThrowsAndTheRequestStoresNothingMoreButFlashes(): void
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
        $session->getFlashBag()->add('notice', 'Sign in again.');
        $session->set('cart', 'changed');
        $calls = \count($store->calls);
        $session->save();

        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
        self::assertSame(['notice' => ['Sign in again.']], $this->document($id)['_symfony_flashes'] ?? null);
        self::assertSame([self::DROPPED], $logger->messages('warning'), 'logged once');
        self::assertSame(['The session id could not be changed in this request; the set was dropped.'], $logger->messages('debug'));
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
     * A flash message of a login whose session is kept aside is dropped as
     * every write is, and told as one: the session is not on its id until a
     * later request puts it back.
     */
    public function testAFlashOfALoginKeptAsideIsDropped(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        self::lose($spy, 'arrive', 'shut', 'restore');
        $logger = new TestLogger();
        $session = $this->sessionOn($this->storeOn($spy), $id, $logger);
        $session->start();

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        $session->getFlashBag()->add('notice', 'Sign in again.');

        self::assertSame([self::DROPPED], $logger->messages('warning'), 'the message is refused as a write');
        self::assertSame([], $session->getFlashBag()->all(), 'nothing to take while the session is aside');
        self::assertTrue($this->exists($this->documentKey($id).':moving'), 'the session is aside');

        $session->save();

        self::assertNull($session->getStorage()->getSavedStatus());
        $this->age($id);
        self::assertSame([], $this->session($id)->getFlashBag()->peekAll(), 'back, without the message');
        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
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
     * Each write of an attribute, and what it answers in a request whose
     * login failed: a removal answers what it leaves, update() hands its
     * closure the stored value, getLocked() reads it.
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
    }

    /**
     * @param \Closure(RealtimeSession): mixed $write
     */
    #[DataProvider('writes')]
    public function testEveryWriteOfAnAttributeInARequestWhoseLoginFailedIsDroppedAndReadsAnswer(\Closure $write, mixed $answer): void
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
     * Each write of the flash bag in a request whose login failed, the
     * messages it leaves on the id, and what it answers.
     *
     * @return iterable<string, array{\Closure(RealtimeSession): mixed, array<mixed>, mixed}>
     */
    public static function flashWrites(): iterable
    {
        yield 'add' => [static function (RealtimeSession $session): mixed {
            $session->getFlashBag()->add('notice', 'Sign in again.');

            return null;
        }, ['notice' => ['kept', 'Sign in again.']], null];
        yield 'set' => [static function (RealtimeSession $session): mixed {
            $session->getFlashBag()->set('notice', ['Sign in again.']);

            return null;
        }, ['notice' => ['Sign in again.']], null];
        yield 'setAll' => [static function (RealtimeSession $session): mixed {
            $session->getFlashBag()->setAll(['error' => ['Sign in again.']]);

            return null;
        }, ['error' => ['Sign in again.']], null];
        yield 'get' => [static fn (RealtimeSession $session): mixed => $session->getFlashBag()->get('notice'), [], ['kept']];
        yield 'all' => [static fn (RealtimeSession $session): mixed => $session->getFlashBag()->all(), [], ['notice' => ['kept']]];
    }

    /**
     * A flash message is stored on the id the session stays on, and a read
     * of the messages takes them, as in any request: the next page shows
     * what this one left, while every other write stays dropped.
     *
     * @param \Closure(RealtimeSession): mixed $write
     * @param array<mixed>                     $flashes
     */
    #[DataProvider('flashWrites')]
    public function testTheFlashBagOfARequestWhoseLoginFailedWorksOnItsId(\Closure $write, array $flashes, mixed $answer): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $this->session($id)->getFlashBag()->add('notice', 'kept');
        $logger = new TestLogger();
        $session = $this->failedLogin($id, $logger);

        self::assertSame($answer, $write($session));

        // before another request reads the id
        self::assertSame([$this->documentKey($id)], $this->keysOf($id), 'no lock, no mark');
        self::assertSame($flashes, $this->session($id)->getFlashBag()->peekAll(), 'as another request reads them');
        self::assertSame($flashes, $session->getFlashBag()->peekAll());
        self::assertSame([], $logger->messages('warning'), 'a message stored is no refused write');

        $session->set('_security_main', 'token');
        $session->save();

        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id), 'the token is not stored');
        self::assertSame([self::DROPPED], $logger->messages('warning'));
        self::assertNull($session->getStorage()->getSavedStatus());

        // the next request on the id takes the messages
        self::assertSame($flashes, $this->session($id)->getFlashBag()->all());
        self::assertSame([], $this->session($id)->getFlashBag()->peekAll());
    }

    /**
     * A request that came without a cookie, wrote, and failed at its login:
     * its id was issued in the request and no browser holds it, so a flash
     * message is not stored there.
     */
    public function testAFlashOfACookielessRequestWhoseLoginFailedIsDropped(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $session = $this->sessionOn($this->storeOn($spy), '', $logger);
        $session->set('cart', ['sku-1' => 2]);
        $id = $session->getId();
        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
        self::lose($spy, 'leave');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        self::assertSame($id, $session->getId());

        $this->assertFlashesDropped($session, $logger);
    }

    /**
     * A copy took the request to a new id, and the login after it failed:
     * the browser holds the id it came with, not the copy's, so a flash
     * message is stored on neither.
     */
    public function testAFlashOnTheIdACopyReachedBeforeAFailedLoginIsDropped(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $session = $this->sessionOn($this->storeOn($spy), $id, $logger);
        $session->start();
        self::assertTrue($session->migrate());
        $copy = $session->getId();
        self::assertNotSame($id, $copy);
        self::lose($spy, 'leave');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        self::assertSame($copy, $session->getId());

        $this->assertFlashesDropped($session, $logger);
    }

    /**
     * A logout and a login in one request, the login failing: the logout
     * ended the id the browser came with and put the request on a fresh one,
     * which no browser holds, so a flash message is stored on neither.
     */
    public function testAFlashAfterALogoutAndAFailedLoginInOneRequestIsDropped(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $session = $this->sessionOn($this->storeOn($spy), $id, $logger);
        $session->start();
        self::assertTrue($session->invalidate());
        $session->set('cart', ['sku-2' => 1]);
        $fresh = $session->getId();
        self::assertSame(['cart' => ['sku-2' => 1]], $this->storedAttributes($fresh));
        self::lose($spy, 'leave');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        self::assertSame($fresh, $session->getId());

        $this->assertFlashesDropped($session, $logger);
    }

    /**
     * A request without a cookie whose first write failed, and its login
     * after: the issued id has no document, and a flash message creates
     * none.
     */
    public function testAFlashOnAnIdWhoseFirstWriteFailedIsDropped(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $session = $this->sessionOn($this->storeOn($spy), '', $logger);
        self::lose($spy, 'set', 'leave');

        try {
            $session->set('cart', ['sku-1' => 2]);
            self::fail('the write went through');
        } catch (StoreException) {
        }

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        self::assertSame([], $this->snapshot());

        $this->assertFlashesDropped($session, $logger);
    }

    /**
     * A cookie whose id the store has no session for, and a login that
     * failed before the session started: a flash message creates no
     * document under that id, which the store never issued.
     */
    public function testAFlashOnAnUnknownIdWhoseLoginFailedIsDropped(): void
    {
        $id = self::unusedId();
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $session = $this->sessionOn($this->storeOn($spy), $id, $logger);
        self::lose($spy, 'touch');

        try {
            $session->migrate(true);
            self::fail('the login went through');
        } catch (StoreException) {
        }

        $spy->before = null;
        self::assertTrue($session->isReadOnly());
        self::assertSame($id, $session->getId());

        $this->assertFlashesDropped($session, $logger);
        self::assertSame([], $this->snapshot());
    }

    /**
     * The id a read-only request is handed after save() is another session,
     * not the one it arrived with: a flash is not stored there.
     */
    public function testAFlashOnAnotherIdHandedInAfterTheLoginFailedIsDropped(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $other = $this->liveId(['cart' => ['sku-9' => 1]]);
        $logger = new TestLogger();
        $session = $this->failedLogin($id, $logger);
        $session->save();
        $session->setId($other);
        $session->start();

        self::assertTrue($session->isReadOnly());
        self::assertSame($other, $session->getId());

        $this->assertFlashesDropped($session, $logger);
    }

    /**
     * Each flash write, the step of the store it fails at, and its name in
     * the log.
     *
     * @return iterable<string, array{string, string, \Closure(RealtimeSession): void}>
     */
    public static function failingFlashWrites(): iterable
    {
        yield 'add' => ['append', 'add', static function (RealtimeSession $session): void {
            $session->getFlashBag()->add('notice', 'Sign in again.');
        }];
        yield 'set' => ['set', 'set', static function (RealtimeSession $session): void {
            $session->getFlashBag()->set('notice', ['Sign in again.']);
        }];
        yield 'setAll at the lock' => ['lock', 'setAll', static function (RealtimeSession $session): void {
            $session->getFlashBag()->setAll(['notice' => ['Sign in again.']]);
        }];
        yield 'setAll at the removal' => ['remove', 'setAll', static function (RealtimeSession $session): void {
            $session->getFlashBag()->setAll(['notice' => ['Sign in again.']]);
        }];
    }

    /**
     * A flash message the store fails at, while Redis cannot be reached say,
     * in a request whose login failed: the write is dropped and logged
     * without the id, and nothing is thrown, so the response about the
     * failed login still goes out. The lock of a setAll() is given back.
     *
     * @param \Closure(RealtimeSession): void $write
     */
    #[DataProvider('failingFlashWrites')]
    public function testAFlashWriteTheStoreFailsAtAfterAFailedLoginIsDroppedAndLogged(string $step, string $operation, \Closure $write): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $this->session($id)->getFlashBag()->add('notice', 'kept');
        $before = $this->values($id);
        $spy = Connection::connect(new SpyRedis());
        $logger = new TestLogger();
        $session = $this->failedLogin($id, $logger, $spy);
        self::lose($spy, $step);

        try {
            $write($session);
        } catch (\Throwable $e) {
            self::fail('the flash write threw: '.$e->getMessage());
        } finally {
            $spy->before = null;
        }

        $warnings = $logger->messages('warning');
        self::assertCount(1, $warnings);
        self::assertStringStartsWith(\sprintf(self::FLASH_FAILED, $operation), $warnings[0]);
        self::assertStringContainsString('read error on connection', $warnings[0]);
        self::assertStringNotContainsString($id, json_encode($logger->records, \JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->values($id));
        self::assertSame([$this->documentKey($id)], $this->keysOf($id), 'no lock, no mark');
    }

    /**
     * The storage's clear(), which invalidate() runs before it changes the
     * id, in a request whose login failed: the attributes stay, as every
     * write of them is dropped, and the flash messages are taken, as their
     * read is.
     */
    public function testAClearOfTheStorageInARequestWhoseLoginFailedTakesTheFlashesAndKeepsTheAttributes(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $this->session($id)->getFlashBag()->add('notice', 'kept');
        $logger = new TestLogger();
        $session = $this->failedLogin($id, $logger);

        $session->getStorage()->clear();

        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
        self::assertSame([], $this->session($id)->getFlashBag()->peekAll());
        self::assertSame([self::DROPPED], $logger->messages('warning'));
        self::assertSame(['sku-1' => 2], $session->get('cart'));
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
     * A flash message between the storage's clear() and an id change, in a
     * request whose login failed: the clear's removal of the attributes was
     * dropped, so the id change ends the session as a logout does, and
     * moves none of them to a new id.
     */
    public function testAFlashBetweenAClearAndAnIdChangeOfARequestWhoseLoginFailedLeavesTheChangeAnEnd(): void
    {
        $id = $this->liveId(['_security_main' => 'earlier-token']);
        $session = $this->failedLogin($id);

        $session->getStorage()->clear();
        $session->getFlashBag()->add('notice', 'You are signed out.');
        self::assertSame(['earlier-token'], array_values($this->storedAttributes($id) ?? []), 'the clear was dropped');
        self::assertTrue($session->migrate(true));

        self::assertFalse($session->isReadOnly());
        self::assertNotSame($id, $session->getId());
        self::assertNull($this->document($id));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($id));
        self::assertNull($this->document($session->getId()), 'nothing moved to the new id');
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
    private function failedLogin(string $id, ?TestLogger $logger = null, ?SpyRedis $spy = null): RealtimeSession
    {
        $spy ??= Connection::connect(new SpyRedis());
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
     * Adds, sets and replaces flash messages in a read-only request that is
     * not on the session the browser came with: each is dropped and told as
     * a refused write, and no key under the test's prefix changes or appears.
     */
    private function assertFlashesDropped(RealtimeSession $session, TestLogger $logger): void
    {
        $before = $this->snapshot();
        $flashes = $session->getFlashBag();
        $flashes->add('notice', 'Sign in again.');
        $flashes->set('error', ['Sign in again.']);
        $flashes->setAll(['error' => ['Sign in again.']]);
        $session->save();

        self::assertSame($before, $this->snapshot(), 'no key changed or appeared');
        self::assertSame([self::DROPPED], $logger->messages('warning'));
        self::assertSame([], $flashes->peekAll());
        self::assertNull($session->getStorage()->getSavedStatus());
    }

    /**
     * Every key under the test's prefix, with its value as DUMP serializes
     * it.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $keys = [];
        $cursor = null;

        do {
            $found = $this->redis->scan($cursor, $this->prefix.':*', 500);

            foreach (\is_array($found) ? $found : [] as $key) {
                $dump = $this->redis->dump($key);

                if (\is_string($dump)) {
                    $keys[$key] = $dump;
                }
            }
        } while ($cursor > 0);

        ksort($keys);

        return $keys;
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
