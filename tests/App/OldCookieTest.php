<?php

declare(strict_types=1);

/*
 * This file is part of the artigo/realtime-session package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Artigo\Session\Tests\App;

use Artigo\Session\Store\RedisJsonSessionStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A browser that sends the cookie of an id ended before its request: the
 * response of a logout or a login that never reached it, a tab that kept the
 * cookie from before a login. Its request starts on a fresh id at its first
 * write and gets that id's cookie; it never reaches the session the old id
 * was moved to.
 */
final class OldCookieTest extends AppTestCase
{
    public function testAWriteAfterALostLogoutResponseIsKeptUnderAFreshId(): void
    {
        $browser = $this->signedOutWithTheOldCookie();
        $ended = $this->sessionId($browser);
        self::assertNotNull($ended);

        $browser->request('GET', '/session/write?name=seen&value=cart-item');

        self::assertSame('written', $browser->getResponse()->getContent());
        $fresh = self::freshId($browser);
        self::assertNotSame($ended, $fresh);

        $browser->request('GET', '/session/read');
        self::assertSame('seen: "cart-item"', $browser->getResponse()->getContent());
        $browser->request('GET', '/flash/add?message=saved');
        $browser->request('GET', '/flash/show');
        self::assertSame('["saved"]', $browser->getResponse()->getContent());
        self::assertSame($fresh, $this->sessionId($browser));
        self::assertNull($this->document($ended));
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($ended));
    }

    /**
     * The CSRF token of the login form is kept under the fresh id the form's
     * request takes, so the first try signs in.
     */
    public function testALoginFormLoadedWithAnEndedCookieSignsInOnTheFirstTry(): void
    {
        $browser = $this->signedOutWithTheOldCookie();
        $ended = $this->sessionId($browser);

        $browser->request('GET', '/login');
        $token = self::formToken((string) $browser->getResponse()->getContent());
        $form = self::freshId($browser);
        self::assertNotSame($ended, $form, 'the token went to a fresh id');
        self::assertIsString($this->attributes($form)['_csrf/authenticate'] ?? null);
        $browser->request('POST', '/login', ['_username' => 'alice', '_password' => Kernel::USERS['alice'], '_csrf_token' => $token]);

        self::assertResponseRedirects('/home');
        $browser->request('GET', '/private');
        self::assertSame('secret of alice', $browser->getResponse()->getContent());
    }

    public function testTheCookieFromBeforeALoginNeverLeadsToTheSignedInSession(): void
    {
        $browser = $this->browser();
        $browser->followRedirects(false);
        $browser->request('GET', '/login');
        $before = $this->sessionId($browser);
        $after = $this->login($browser);
        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertSame($after, $this->mark($before));
        $signedIn = $this->attributes($after);

        // a tab that kept the cookie from before the login
        self::sendId($browser, $before);
        $browser->request('GET', '/session/write?name=seen&value=cart-item');
        $fresh = self::freshId($browser);
        $browser->request('GET', '/private');

        self::assertNotContains($fresh, [$before, $after]);
        self::assertResponseRedirects('http://localhost/login', null, 'the fresh id is not signed in');
        self::assertArrayNotHasKey('_security_main', $this->attributes($fresh));
        self::assertSame($signedIn, $this->attributes($after), 'the signed-in session is as it was');

        self::sendId($browser, $after);
        $browser->request('GET', '/private');
        self::assertSame('secret of alice', $browser->getResponse()->getContent());
    }

    /**
     * The first of two submits of the same form moved the session on, and its
     * response never reached the browser. The second, with the old cookie,
     * finds no token under the fresh id it takes; it fails, its response
     * gives the browser that fresh id, and the next try signs in.
     */
    public function testASecondSubmitWithTheOldCookieFailsOnceAndTheNextTrySignsIn(): void
    {
        $browser = $this->browser();
        $browser->followRedirects(false);
        $browser->request('GET', '/login');
        $before = $this->sessionId($browser);
        self::assertNotNull($before);
        $token = self::formToken((string) $browser->getResponse()->getContent());
        $credentials = ['_username' => 'alice', '_password' => Kernel::USERS['alice'], '_csrf_token' => $token];

        $browser->request('POST', '/login', $credentials);
        self::assertResponseRedirects('/home');
        $after = $this->sessionId($browser);
        self::sendId($browser, $before);
        $browser->request('POST', '/login', $credentials);

        self::assertResponseRedirects('http://localhost/login');
        $fresh = self::freshId($browser);
        self::assertNotContains($fresh, [$before, $after]);

        $browser->request('GET', '/login');
        self::assertStringContainsString('error: Invalid CSRF token.', (string) $browser->getResponse()->getContent());
        $browser->request('POST', '/login', ['_csrf_token' => self::formToken((string) $browser->getResponse()->getContent())] + $credentials);
        self::assertResponseRedirects('/home');
        $browser->request('GET', '/private');
        self::assertSame('secret of alice', $browser->getResponse()->getContent());
    }

    /**
     * The id of the cookie the last response set; the browser sends it
     * alone from here on.
     */
    private static function freshId(KernelBrowser $browser): string
    {
        $lines = self::sessionCookies($browser);
        self::assertCount(1, $lines, 'the response sets the cookie of a fresh id');
        $id = self::capture('/^'.self::COOKIE.'=([0-9A-Za-z]{32}); path=\/; httponly; samesite=lax$/', $lines[0]);
        self::sendId($browser, $id);

        return $id;
    }

    /**
     * A browser that signed in and out, and holds the cookie of the ended id
     * still: the logout's response, which cleared it, never reached it.
     */
    private function signedOutWithTheOldCookie(): KernelBrowser
    {
        $browser = $this->browser();
        $browser->followRedirects(false);
        $id = $this->login($browser);
        self::assertNotNull($id);
        $browser->request('GET', '/logout');
        self::assertNull($this->sessionId($browser), 'the logout cleared the cookie');
        self::assertSame(RedisJsonSessionStore::NO_SUCCESSOR, $this->mark($id));

        self::sendId($browser, $id);

        return $browser;
    }
}
