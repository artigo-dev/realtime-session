<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\EventListener;

use Artigo\Session\EventListener\RealtimeSessionListener;
use Artigo\Session\RealtimeSession;
use Artigo\Session\Storage\RealtimeSessionStorageFactory;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Store\SlowIdChangeException;
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Connection;
use Artigo\Session\Tests\SessionTestCase;
use Artigo\Session\Tests\Store\SpyRedis;
use Artigo\Session\Tests\TestLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What the listener sends for the session cookie, as the exact Set-Cookie
 * lines, and what is left in Redis:
 *
 *  1. an existing session, read only: nothing is sent;
 *  2. the first write of a new session: the cookie is sent;
 *  3. invalidate(): the old id is ended; the new id's cookie is sent only when
 *     something is written after, otherwise the cookie is cleared;
 *  4. a request on an ended id: nothing is sent and nothing is cleared;
 *  5. a cookie of an id that does not exist, read only: the cookie is cleared
 *     and nothing is created;
 *  6. a login whose id change fails: nothing is sent or cleared, and nothing
 *     the request writes after it is stored.
 */
final class CookieCasesTest extends SessionTestCase
{
    /**
     * What a request whose id change failed logs at its first dropped write.
     */
    private const DROPPED = 'The session id could not be changed, so what this request writes to the session from now on is not stored, but flash messages on the session it arrived with.';

    public function testAnExistingSessionReadOnlySendsNothing(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $before = $this->storedAttributes($id);

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session): void {
            self::assertSame('first-user', $session->get('user'));
        });

        self::assertSame([], $this->setCookies($response));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->hasCacheControlDirective('public'));
        self::assertSame($before, $this->storedAttributes($id));
    }

    public function testTheFirstWriteOfANewSessionSendsTheCookie(): void
    {
        $id = null;

        $response = $this->respond(new Request(), static function (RealtimeSession $session) use (&$id): void {
            $session->set('user', 'first-user');
            $id = $session->getId();
        });

        self::assertIsString($id);
        self::assertSame(['PHPSESSID='.$id.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($id));
    }

    public function testANewSessionThatIsOnlyReadSendsNothingAndCreatesNothing(): void
    {
        $id = null;

        $response = $this->respond(new Request(), static function (RealtimeSession $session) use (&$id): void {
            self::assertNull($session->get('user'));
            $id = $session->getId();
        });

        self::assertIsString($id);
        self::assertSame([], $this->setCookies($response));
        self::assertSame([], $this->keysOf($id));
    }

    public function testInvalidateWithoutAWriteAfterClearsTheCookie(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $new = null;

        $response = $this->respond($this->requestWith($old), static function (RealtimeSession $session) use (&$new): void {
            $session->invalidate();
            $new = $session->getId();
        });

        self::assertIsString($new);
        self::assertCount(1, $this->setCookies($response));
        self::assertMatchesRegularExpression('/^PHPSESSID=deleted; expires=[^;]+; Max-Age=0; path=\/; httponly; samesite=lax$/', $this->setCookies($response)[0]);
        self::assertSame('1', $this->mark($old));
        self::assertNull($this->document($old));
        self::assertSame([], $this->keysOf($new));
    }

    public function testInvalidateWithAWriteAfterSendsTheNewId(): void
    {
        $old = $this->liveId(['user' => 'first-user']);
        $new = null;

        $response = $this->respond($this->requestWith($old), static function (RealtimeSession $session) use (&$new): void {
            $session->invalidate();
            $session->getFlashBag()->add('notice', 'You are signed out.');
            $new = $session->getId();
        });

        self::assertIsString($new);
        self::assertSame(['PHPSESSID='.$new.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame('1', $this->mark($old));
        self::assertSame(['notice' => ['You are signed out.']], $this->document($new)['_symfony_flashes'] ?? null);
    }

    /**
     * The browser may hold the cookie of the id that replaced the ended one:
     * a request that writes nothing sends and clears nothing.
     */
    public function testARequestOnAnEndedIdThatWritesNothingSendsAndClearsNothing(): void
    {
        $controllers = [
            'read' => static fn (RealtimeSession $session): mixed => $session->get('user'),
            'invalidate' => static fn (RealtimeSession $session): bool => $session->invalidate(),
            'migrate' => static fn (RealtimeSession $session): bool => $session->migrate(true),
        ];

        foreach ($controllers as $name => $controller) {
            [$old, $successor] = $this->movedSession();

            $response = $this->respond($this->requestWith($old), $controller);

            self::assertSame([], $this->setCookies($response), $name);
            self::assertSame(['user' => 'first-user'], $this->storedAttributes($successor), $name);
            self::assertSame($successor, $this->mark($old), $name);
        }
    }

    public function testARequestOnAnEndedIdThatWritesSendsTheCookieOfAFreshId(): void
    {
        [$old, $successor] = $this->movedSession();
        $new = null;

        $response = $this->respond($this->requestWith($old), static function (RealtimeSession $session) use (&$new): void {
            $session->set('cart', ['sku-1' => 1]);
            $new = $session->getId();
        });

        self::assertIsString($new);
        self::assertNotContains($new, [$old, $successor]);
        self::assertSame(['PHPSESSID='.$new.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame(['cart' => ['sku-1' => 1]], $this->storedAttributes($new));
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($successor), 'the session that replaced it is left alone');
        self::assertSame($successor, $this->mark($old));
    }

    public function testAnIdEndedByAnotherRequestWhileThisOneRanIsNotCleared(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $successor = null;

        $response = $this->respond($this->requestWith($id), function (RealtimeSession $session) use ($id, &$successor): void {
            self::assertSame('first-user', $session->get('user'));

            // a login in another request of the same browser moves the session
            $other = $this->session($id);
            $other->migrate(true);
            $other->save();
            $successor = $other->getId();

            $session->migrate(true);
        });

        self::assertIsString($successor);
        self::assertSame([], $this->setCookies($response));
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($successor));
    }

    public function testAnIdThisRequestMovedToAndAnotherEndedGetsNoCookie(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $new = null;

        $response = $this->respond($this->requestWith($id), function (RealtimeSession $session) use ($id, &$new): void {
            // a logout in another request that started before this one moved the session
            $logout = $this->session($id);
            $logout->start();

            $session->migrate(true);
            $new = $session->getId();

            $logout->invalidate();
        });

        self::assertIsString($new);
        self::assertSame('1', $this->mark($new));
        self::assertSame([], $this->setCookies($response));
    }

    public function testALoginOnAnEndedIdSendsTheCookieOfAFreshId(): void
    {
        [$old, $successor] = $this->movedSession();
        $new = null;

        $response = $this->respond($this->requestWith($old), static function (RealtimeSession $session) use (&$new): void {
            $session->migrate(true);
            $session->set('_security_main', 'token');
            $new = $session->getId();
        });

        self::assertIsString($new);
        self::assertNotContains($new, [$old, $successor]);
        self::assertSame(['PHPSESSID='.$new.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame(['_security_main' => 'token'], $this->storedAttributes($new));
        self::assertSame(['user' => 'first-user'], $this->storedAttributes($successor));
    }

    /**
     * A login whose id change failed halfway while Redis could not be
     * reached, so the session stayed aside: the request writes nothing more,
     * its token included, the response leaves the cookie as it is, and the
     * next request of the browser, once Redis answers again, has the session
     * back on its id, as it was.
     */
    public function testALoginWhoseIdChangeStoppedHalfwayKeepsTheCookieAndTheNextRequestHasTheSession(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && 1 === preg_match('/_(arrive|shut|restore)$/', $function)) {
                throw new \RedisException('read error on connection');
            }
        };
        $logger = new TestLogger();
        $listener = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: 300), logger: $logger));
        $failure = null;
        $readOnly = null;

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$failure, &$readOnly): void {
            try {
                $session->migrate(true);
            } catch (StoreException $e) {
                $failure = $e->getMessage();
            }

            $readOnly = $session->isReadOnly();
            // as the firewall stores the token at the response
            $session->set('_security_main', 'token');
        }, $listener);

        self::assertStringStartsWith('The session id could not be changed, and the session is kept aside', (string) $failure);
        self::assertTrue($readOnly);
        self::assertSame([self::DROPPED], $logger->messages('warning'));
        self::assertSame([], $this->setCookies($response));

        // Redis answers again
        $spy->before = null;
        $read = null;
        $next = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$read): void {
            $read = $session->get('cart');
        }, $listener);

        self::assertSame(['sku-1' => 2], $read);
        self::assertSame([], $this->setCookies($next));
        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
        self::assertNull($this->mark($id));
    }

    /**
     * A login whose id change is slower than a lock lives, while another
     * request of the browser comes on the same cookie: that request undoes
     * the change and reads the session on its id. The login tries the
     * change once more, to another new id, and goes through: the session and
     * the token are under that id, whose cookie the response sends, and the
     * first new id is shut.
     */
    public function testALoginOvertakenByAnotherRequestOfTheBrowserIsTriedOnceMoreAndGoesThrough(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        [$login, $seen, $newKeys] = $this->overtakingLogin($id, 1);
        $outcome = null;

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$outcome): void {
            $session->start();

            try {
                $outcome = [$session->migrate(true), $session->isReadOnly()];
            } catch (StoreException $e) {
                self::fail('the login was not tried once more: '.$e->getMessage());
            }

            $session->set('_security_main', 'token');
        }, $login);

        self::assertSame([[$id, ['sku-1' => 2], []]], $seen->list, 'the other request read the session on its id');
        self::assertSame([true, false], $outcome);
        self::assertCount(2, $newKeys->list, 'tried once more');
        [$first, $second] = $newKeys->list;
        $new = substr($second, \strlen($this->prefix) + 2, -1);
        self::assertSame($this->documentKey($new), $second);
        self::assertNotSame($id, $new);
        self::assertSame(['PHPSESSID='.$new.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame(['cart' => ['sku-1' => 2], '_security_main' => 'token'], $this->storedAttributes($new));
        self::assertNull($this->document($id));
        self::assertSame($new, $this->mark($id));
        self::assertSame(0, $this->redis->exists($first), 'nothing under the first new id');
        self::assertSame('0', $this->redis->get($first.':ended'), 'the first new id is shut');

        $read = null;
        $old = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$read): void {
            $read = [$session->get('_security_main'), $session->get('cart')];
        });

        self::assertSame([null, null], $read, 'the old cookie is not signed in');
        self::assertSame([], $this->setCookies($old));
    }

    /**
     * The same login, overtaken at its second try too: it fails as a failed
     * id change does. It stays on the id with its values and writes nothing
     * more, so the token the firewall stores at the response is not stored;
     * its response sends no cookie, and the old cookie is not signed in.
     */
    public function testALoginOvertakenTwiceFailsAndTheOldCookieIsNotSignedIn(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        [$login, $seen, $newKeys] = $this->overtakingLogin($id, 2);
        $outcome = null;

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$outcome): void {
            $session->start();

            try {
                $session->migrate(true);
                $outcome = ['migrated'];
            } catch (StoreException $e) {
                $outcome = [$e::class, $e->getMessage(), $session->getId(), $session->get('cart'), $session->isEnded(), $session->isReadOnly()];
            }

            $session->set('_security_main', 'token');
        }, $login);

        self::assertSame([[$id, ['sku-1' => 2], []], [$id, ['sku-1' => 2], []]], $seen->list, 'the other request read the session on its id both times');
        self::assertSame([SlowIdChangeException::class, 'The session id could not be changed in time, so the change was undone; the session stays on its id.', $id, ['sku-1' => 2], false, true], $outcome);
        self::assertCount(2, $newKeys->list, 'tried once more, and no more');
        self::assertSame([], $this->setCookies($response));
        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id), 'the token is not stored');
        self::assertSame([$this->documentKey($id)], $this->keysOf($id), 'no mark, no copy aside, no lock');

        foreach ($newKeys->list as $newKey) {
            self::assertSame(0, $this->redis->exists($newKey), 'nothing under a new id');
            self::assertSame('0', $this->redis->get($newKey.':ended'), 'each new id is shut');
        }

        $read = null;
        $next = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$read): void {
            $read = [$session->get('_security_main'), $session->get('cart'), $session->isReadOnly()];
        });

        self::assertSame([null, ['sku-1' => 2], false], $read, 'the old cookie is not signed in');
        self::assertSame([], $this->setCookies($next));
    }

    /**
     * A failed login of a session that holds nothing by then: the response
     * leaves the cookie alone, where an empty session would have it cleared.
     */
    public function testAFailedLoginOfAnEmptiedSessionClearsNoCookie(): void
    {
        $id = $this->liveId(['user' => 'first-user']);
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            // the first step goes unanswered, each time it is asked
            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_leave')) {
                throw new \RedisException('read error on connection');
            }
        };
        $login = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => new RedisJsonSessionStore($spy, $this->prefix, 60)));

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session): void {
            $session->remove('user');

            try {
                $session->migrate(true);
                self::fail('the login went through');
            } catch (StoreException) {
                self::assertTrue($session->isReadOnly());
            }
        }, $login);

        self::assertSame([], $this->setCookies($response));
        self::assertSame([], $this->storedAttributes($id), 'the session holds nothing');
    }

    /**
     * A new session saved earlier in the request, whose login then fails as
     * the session starts again: what that save answered does not send the
     * cookie either.
     */
    public function testANewSessionSavedBeforeItsLoginFailedGetsNoCookie(): void
    {
        $spy = Connection::connect(new SpyRedis());
        $login = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => new RedisJsonSessionStore($spy, $this->prefix, 60)));
        $id = '';

        $response = $this->respond(new Request(), static function (RealtimeSession $session) use ($spy, &$id): void {
            $session->set('cart', ['sku-1' => 2]);
            $session->save();
            $id = $session->getId();
            self::assertTrue($session->getStorage()->getSavedStatus()?->isLive());

            // the touch that starts the session again goes unanswered
            $spy->before = static function (string $command, mixed ...$arguments): void {
                $function = $arguments[0] ?? null;

                if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_touch')) {
                    throw new \RedisException('read error on connection');
                }
            };

            try {
                $session->migrate(true);
                self::fail('the login went through');
            } catch (StoreException) {
                self::assertTrue($session->isReadOnly());
                self::assertFalse($session->isStarted());
            }

            $spy->before = null;
        }, $login);

        self::assertSame([], $this->setCookies($response));
        self::assertSame(['cart' => ['sku-1' => 2]], $this->storedAttributes($id));
    }

    /**
     * The same login, while a logout of the browser that started before it
     * ends the id between the two steps: the id really is ended, so the
     * login goes on on a fresh, empty id and its response sends that id's
     * cookie.
     */
    public function testALoginWhoseIdALogoutEndedBetweenTheStepsGoesOnOnAFreshId(): void
    {
        $id = $this->liveId(['cart' => ['sku-1' => 2]]);
        $logout = $this->session($id);
        $logout->start();
        $done = false;
        $spy = Connection::connect(new SpyRedis());
        $spy->before = static function (string $command, mixed ...$arguments) use ($logout, &$done): void {
            $function = $arguments[0] ?? null;

            if (!$done && 'FCALL' === $command && \is_string($function) && str_ends_with($function, '_arrive')) {
                $done = true;
                $logout->invalidate();
                $logout->save();
            }
        };
        $login = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => new RedisJsonSessionStore($spy, $this->prefix, 60)));
        $new = null;

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$new): void {
            self::assertTrue($session->migrate(true));
            self::assertNull($session->get('cart'));
            $session->set('_security_main', 'token');
            $new = $session->getId();
        }, $login);

        self::assertTrue($done);
        self::assertIsString($new);
        self::assertNotSame($id, $new);
        self::assertSame(['PHPSESSID='.$new.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame(['_security_main' => 'token'], $this->storedAttributes($new));
        self::assertNull($this->document($id));
        self::assertIsString($this->mark($id));
    }

    public function testACookieOfAnUnknownIdReadOnlyIsClearedAndNothingIsCreated(): void
    {
        $unknown = self::unusedId();

        $response = $this->respond($this->requestWith($unknown), static function (RealtimeSession $session) use ($unknown): void {
            self::assertNull($session->get('user'));
            self::assertSame([], $session->getFlashBag()->peekAll());
            self::assertSame($unknown, $session->getId());
        });

        self::assertCount(1, $this->setCookies($response));
        self::assertMatchesRegularExpression('/^PHPSESSID=deleted; expires=[^;]+; Max-Age=0; path=\/; httponly; samesite=lax$/', $this->setCookies($response)[0]);
        self::assertSame([], $this->keysOf($unknown));
    }

    public function testAWriteUnderAnUnknownIdGoesToAFreshId(): void
    {
        $unknown = self::unusedId();
        $new = null;

        $response = $this->respond($this->requestWith($unknown), static function (RealtimeSession $session) use (&$new): void {
            $session->set('user', 'first-user');
            $new = $session->getId();
        });

        self::assertIsString($new);
        self::assertNotSame($unknown, $new);
        self::assertSame(['PHPSESSID='.$new.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
        self::assertSame([], $this->keysOf($unknown));
    }

    public function testASessionEmptiedByItsLastRemovalClearsTheCookie(): void
    {
        $id = $this->liveId(['user' => 'first-user']);

        $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session): void {
            $session->remove('user');
        });

        self::assertCount(1, $this->setCookies($response));
        self::assertStringStartsWith('PHPSESSID=deleted;', $this->setCookies($response)[0]);
    }

    public function testASessionSavedEarlierInTheRequestStillGetsItsCookie(): void
    {
        $id = null;

        $response = $this->respond(new Request(), static function (RealtimeSession $session) use (&$id): void {
            $session->set('user', 'first-user');
            $session->save();
            $id = $session->getId();
        });

        self::assertIsString($id);
        self::assertSame(['PHPSESSID='.$id.'; path=/; httponly; samesite=lax'], $this->setCookies($response));
    }

    public function testAReadThatIsNotCountedAsUseStillDecidesTheCookie(): void
    {
        $unknown = self::unusedId();

        // as the firewall reads its token: the use is taken back
        $response = $this->respond($this->requestWith($unknown), static function (RealtimeSession $session): void {
            $usageIndex = $session->getUsageIndex();
            $session->get('_security_main');
            $usageIndexReference = &$session->getUsageIndex();
            $usageIndexReference = $usageIndex;
        });

        self::assertCount(1, $this->setCookies($response));
        self::assertStringStartsWith('PHPSESSID=deleted;', $this->setCookies($response)[0]);
        self::assertTrue($response->headers->hasCacheControlDirective('public'));
        self::assertFalse($response->headers->hasCacheControlDirective('private'));
        self::assertFalse($response->headers->has('Expires'));
    }

    public function testNoCookieIsSentWhenCookiesAreOff(): void
    {
        $listener = $this->listener(['use_cookies' => false]);

        $response = $this->respond(new Request(), static fn (RealtimeSession $session) => $session->set('user', 'first-user'), $listener);
        self::assertSame([], $this->setCookies($response));

        $response = $this->respond($this->requestWith(self::unusedId()), static fn (RealtimeSession $session): mixed => $session->get('user'), $listener);
        self::assertSame([], $this->setCookies($response));
    }

    /**
     * One request through the listener: the controller works on the session
     * and answers a response that caches may keep, unless the session was
     * used.
     *
     * @param \Closure(RealtimeSession): mixed $controller
     */
    private function respond(Request $request, \Closure $controller, ?RealtimeSessionListener $listener = null): Response
    {
        $listener ??= $this->listener();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $listener->onKernelRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $session = $request->getSession();
        self::assertInstanceOf(RealtimeSession::class, $session);
        $controller($session);

        $response = (new Response())->setPublic()->setMaxAge(60);
        $listener->onKernelResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }

    private function requestWith(string $id): Request
    {
        $request = new Request();
        $request->cookies->set('PHPSESSID', $id);

        return $request;
    }

    /**
     * The Set-Cookie lines of the response, as sent.
     *
     * @return list<string>
     */
    private function setCookies(Response $response): array
    {
        return array_map(strval(...), $response->headers->all('set-cookie'));
    }

    /**
     * A listener whose store holds the login up between the two steps of
     * each of its first $times id changes, for longer than a lock lives,
     * while another request of the browser comes on the same cookie. With
     * it, what that request saw each time, [id, cart, Set-Cookie lines], and
     * the document key of each new id the login tried.
     *
     * @return array{RealtimeSessionListener, object{list: list<list<mixed>>}, object{list: list<string>}}
     */
    private function overtakingLogin(string $id, int $times): array
    {
        $lockTtlMs = 300;
        $other = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => new RedisJsonSessionStore(Connection::connect(), $this->prefix, 60, lockTtlMs: $lockTtlMs)));
        $seen = new class {
            /**
             * @var list<list<mixed>>
             */
            public array $list = [];
        };
        $newKeys = new class {
            /**
             * @var list<string>
             */
            public array $list = [];
        };
        $spy = Connection::connect(new SpyRedis());
        $spy->before = function (string $command, mixed ...$arguments) use ($id, $lockTtlMs, $other, $times, $seen, $newKeys): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' !== $command || !\is_string($function) || !str_ends_with($function, '_arrive')) {
                return;
            }

            // the new id's document key, the step's first key
            $newKeys->list[] = \is_string($arguments[2] ?? null) ? $arguments[2] : '';

            if (\count($newKeys->list) > $times) {
                return;
            }

            // the login is held up between the two steps
            usleep(($lockTtlMs + 100) * 1000);
            $read = [];
            $response = $this->respond($this->requestWith($id), static function (RealtimeSession $session) use (&$read): void {
                $read = [$session->getId(), $session->get('cart')];
            }, $other);
            $read[] = $this->setCookies($response);
            $seen->list[] = $read;
        };
        $login = $this->listener(storageFactory: new RealtimeSessionStorageFactory(fn (): RedisJsonSessionStore => new RedisJsonSessionStore($spy, $this->prefix, 60, lockTtlMs: $lockTtlMs)));

        return [$login, $seen, $newKeys];
    }

    /**
     * An id whose session moved on to another id in an earlier request.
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
