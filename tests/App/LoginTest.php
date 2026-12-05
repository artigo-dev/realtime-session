<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\RealtimeSession;
use Artigo\Session\Store\RedisJsonSessionStore;
use Artigo\Session\Tests\Converter\TenantLockedException;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Signing in and out through the firewall, as a browser sees it and as
 * Redis holds it.
 */
final class LoginTest extends AppTestCase
{
    public function testALoginMovesTheSessionToAnIdThatHoldsTheToken(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/login');
        $before = $this->sessionId($browser);
        self::assertNotNull($before, 'the login page keeps its CSRF token in the session');
        self::assertIsString($this->attributes($before)['_csrf/authenticate'] ?? null);

        $after = $this->login($browser);

        self::assertResponseRedirects('/home');
        self::assertNotNull($after);
        self::assertNotSame($before, $after, 'the session moved to another id');
        self::assertSame([self::COOKIE.'='.$after.'; path=/; httponly; samesite=lax'], self::sessionCookies($browser));
        $attributes = $this->attributes($after);
        self::assertIsString($attributes['_security_main'] ?? null);
        self::assertStringContainsString('alice', $attributes['_security_main']);
        self::assertArrayNotHasKey('_csrf/authenticate', $attributes, 'the CSRF tokens were cleared');
        self::assertNull($this->document($before));
        self::assertSame($after, $this->mark($before), 'the old id names the one that replaced it');

        $browser->request('GET', '/home');
        self::assertSame('user: alice', $browser->getResponse()->getContent());
    }

    public function testALogoutEndsTheSessionAndClearsTheCookie(): void
    {
        $browser = $this->browser();
        $id = $this->login($browser);
        self::assertNotNull($id);

        $browser->request('GET', '/logout');

        self::assertResponseRedirects('/home');
        $cookies = self::sessionCookies($browser);
        self::assertCount(1, $cookies);
        self::assertStringStartsWith(self::COOKIE.'=deleted;', $cookies[0]);
        self::assertNull($this->sessionId($browser));
        self::assertNull($this->document($id));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($id), 'the id is ended, and nothing replaced it');
        self::assertContains($this->markKey($id), $this->keys());

        foreach ($this->keys() as $key) {
            self::assertStringEndsWith(':ended', $key, 'only the marks of ended ids are left');
        }

        $browser->request('GET', '/home');
        self::assertSame('user: anonymous', $browser->getResponse()->getContent());
    }

    /**
     * A tab that still sends the cookie from before the login cannot sign
     * the session out: its id is ended, so its logout ends nothing else and
     * sends no cookie, which would replace the browser's newer one. Symfony's
     * own listener clears the cookie in this case.
     */
    public function testALogoutWithTheCookieFromBeforeTheLoginLeavesTheSessionSignedIn(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/login');
        $before = $this->sessionId($browser);
        $after = $this->login($browser);
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertNotSame($before, $after);

        self::sendId($browser, $before);
        $browser->request('GET', '/logout');

        self::assertResponseRedirects('/home');
        self::assertSame([], self::sessionCookies($browser), 'no cookie sent or cleared');
        self::assertSame($after, $this->mark($before));
        self::assertIsString($this->attributes($after)['_security_main'] ?? null, 'the session is still signed in');

        self::sendId($browser, $after);
        $browser->request('GET', '/home');
        self::assertSame('user: alice', $browser->getResponse()->getContent());
    }

    public function testAFailedLoginShowsTheNameAndTheErrorAndALoginGoesWhereTheVisitorWasHeaded(): void
    {
        $browser = $this->browser();
        $browser->request('GET', '/private');
        self::assertResponseRedirects('http://localhost/login');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::assertSame('http://localhost/private', $this->attributes($id)['_security.main.target_path'] ?? null);

        $id = $this->login($browser, 'alice', 'wrong');

        self::assertResponseRedirects('http://localhost/login');
        self::assertNotNull($id);
        $attributes = $this->attributes($id);
        self::assertSame('alice', $attributes['_security.last_username'] ?? null);
        self::assertSame(
            ['__class' => BadCredentialsException::class, 'message' => 'The presented password is invalid.', 'code' => 0],
            $attributes['_security.last_error'] ?? null,
            'stored as readable data, without the token or the exception before it',
        );

        $browser->request('GET', '/login');
        // the error page of debug quotes this file, these words among it
        self::assertResponseIsSuccessful();
        $page = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString("\nlast username: alice\nerror: Invalid credentials.\n", $page);
        self::assertArrayNotHasKey('_security.last_error', $this->attributes($id), 'an error is shown once');

        $this->login($browser);

        self::assertResponseRedirects('http://localhost/private');
        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::assertArrayNotHasKey('_security.main.target_path', $this->attributes($id));
        $browser->followRedirect();
        self::assertSame('secret of alice', $browser->getResponse()->getContent());
    }

    /**
     * An error of the application with a field of its own, below an
     * abstract class of Symfony, is stored and shown with its message.
     */
    public function testAFailedLoginWithAnErrorOfTheApplicationShowsItsMessage(): void
    {
        $browser = $this->browser();

        $id = $this->login($browser, TenantUserChecker::LOCKED);

        self::assertResponseRedirects('http://localhost/login');
        self::assertNotNull($id);
        self::assertSame(
            ['__class' => TenantLockedException::class, 'message' => 'The tenant acme is locked.', 'code' => 0, 'messageKey' => 'The account of %tenant% is locked.', 'messageData' => ['%tenant%' => 'acme']],
            $this->attributes($id)['_security.last_error'] ?? null,
        );

        $browser->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString("\nlast username: carol\nerror: The account of acme is locked.\n", (string) $browser->getResponse()->getContent());
        self::assertArrayNotHasKey('_security.last_error', $this->attributes($id), 'an error is shown once');
    }

    public function testLoginUserSignsTheBrowserIn(): void
    {
        $browser = $this->browser();

        $browser->loginUser(new InMemoryUser('alice', Kernel::USERS['alice'], ['ROLE_USER']));

        $id = $this->sessionId($browser);
        self::assertNotNull($id);
        self::assertIsString($this->attributes($id)['_security_main'] ?? null);
        $browser->request('GET', '/private');
        self::assertSame('secret of alice', $browser->getResponse()->getContent());
    }

    public function testTheBrowsersSessionIsTheApplicationsSession(): void
    {
        $browser = $this->browser();

        $session = $browser->getSession();
        self::assertInstanceOf(RealtimeSession::class, $session);
        $session->set('seen', 'from the test');
        $session->save();

        $id = $this->sessionId($browser);
        self::assertSame($session->getId(), $id);
        self::assertSame('from the test', $this->attributes($id)['seen'] ?? null);
        $browser->request('GET', '/session/read');
        self::assertSame('seen: "from the test"', $browser->getResponse()->getContent());
    }

    /**
     * An id the store has no session for is not taken over: loginUser()
     * writes to a fresh id, and the browser keeps sending the cookie it had.
     * Symfony's test storage takes any id.
     */
    public function testLoginUserOnACookieWithoutASessionSignsNothingIn(): void
    {
        $browser = $this->browser();
        $unknown = bin2hex(random_bytes(16));
        self::sendId($browser, $unknown);

        $browser->loginUser(new InMemoryUser('alice', Kernel::USERS['alice'], ['ROLE_USER']));

        self::assertSame($unknown, $this->sessionId($browser));
        self::assertNull($this->document($unknown));
        $browser->request('GET', '/private');
        self::assertResponseRedirects('http://localhost/login');
    }
}
