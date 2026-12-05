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
use Artigo\Session\Store\StoreException;
use Artigo\Session\Tests\Store\SpyRedis;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A form login whose id change fails, through the firewall, in an
 * application that answers the error with a flash message asking the
 * visitor to sign in again: the message reaches the next page on the old
 * cookie, which is not signed in.
 */
final class FailedLoginFlashTest extends AppTestCase
{
    private const MESSAGE = 'The sign-in failed; please try again.';

    private const DROPPED = 'The session id could not be changed, so what this request writes to the session from now on is not stored, but flash messages on the session it arrived with.';

    private const FLASH_FAILED = 'The session store failed at a flash message after the session id could not be changed; the {operation} was not finished: {message}';

    public function testAFlashAddedAfterAFailedLoginIsShownOnTheOldCookieWhichIsNotSignedIn(): void
    {
        $browser = $this->browser('held');
        $browser->disableReboot();
        $browser->request('GET', '/session/write?name=cart&value=sku-1');
        $old = $this->sessionId($browser);
        self::assertNotNull($old);
        $browser->request('GET', '/login');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        $page = (string) $browser->getResponse()->getContent();
        $this->answerFailedLoginsWithAFlash($browser);
        $spy = $browser->getContainer()->get('app.spy_redis');
        self::assertInstanceOf(SpyRedis::class, $spy);

        // the first step of the id change goes unanswered, each time it is asked
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && str_ends_with($function, '_leave')) {
                throw new \RedisException('read error on connection');
            }
        };

        try {
            $browser->request('POST', '/login', [
                '_username' => 'alice',
                '_password' => Kernel::USERS['alice'],
                '_csrf_token' => self::formToken($page),
            ]);
        } finally {
            $spy->before = null;
        }

        self::assertTrue($browser->getResponse()->isRedirect('/flash/show'), (string) $browser->getResponse()->getContent());
        self::assertSame([], self::sessionCookies($browser), 'no cookie is sent');
        self::assertSame($old, $this->sessionId($browser));
        self::assertArrayNotHasKey('_security_main', $this->attributes($old), 'the old id is not signed in');
        self::assertSame(['notice' => [self::MESSAGE]], $this->document($old)['_symfony_flashes'] ?? null);
        $warnings = $this->logger($browser)->messages('warning');
        self::assertSame([self::DROPPED], array_values(array_intersect($warnings, [self::DROPPED])), 'the token was refused, and told once');

        // the next pages on the old cookie
        $browser->followRedirect();
        self::assertSame(json_encode([self::MESSAGE]), $browser->getResponse()->getContent());
        $browser->request('GET', '/home');
        self::assertSame('user: anonymous', $browser->getResponse()->getContent());
        self::assertSame($old, $this->sessionId($browser));
        self::assertArrayNotHasKey('_security_main', $this->attributes($old));
        self::assertSame([], $this->document($old)['_symfony_flashes'] ?? [], 'the message was shown once');
        self::assertSame('sku-1', $this->attributes($old)['cart'] ?? null);
    }

    /**
     * What an application may do about a sign-in the store failed: tell the
     * visitor with a flash message and send them to a page that shows it.
     */
    private function answerFailedLoginsWithAFlash(KernelBrowser $browser): void
    {
        $dispatcher = $browser->getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            $session = $event->getRequest()->getSession();

            if (!$event->getThrowable() instanceof StoreException || !$session instanceof RealtimeSession || !$session->isReadOnly()) {
                return;
            }

            $session->getFlashBag()->add('notice', self::MESSAGE);
            $event->setResponse(new RedirectResponse('/flash/show'));
        });
    }

    /**
     * The flash message the application adds about the failed login meets
     * an unreachable Redis as well: it is dropped and logged, and the
     * visitor still gets the application's redirect, on the old cookie,
     * which is not signed in.
     */
    public function testAFlashThatCannotBeStoredAfterAFailedLoginStillLeavesTheRedirect(): void
    {
        $browser = $this->browser('held');
        $browser->disableReboot();
        $browser->request('GET', '/session/write?name=cart&value=sku-1');
        $old = $this->sessionId($browser);
        self::assertNotNull($old);
        $browser->request('GET', '/login');
        $page = (string) $browser->getResponse()->getContent();
        $this->answerFailedLoginsWithAFlash($browser);
        $spy = $browser->getContainer()->get('app.spy_redis');
        self::assertInstanceOf(SpyRedis::class, $spy);

        // the id change and the flash message go unanswered
        $spy->before = static function (string $command, mixed ...$arguments): void {
            $function = $arguments[0] ?? null;

            if ('FCALL' === $command && \is_string($function) && (str_ends_with($function, '_leave') || str_ends_with($function, '_append'))) {
                throw new \RedisException('read error on connection');
            }
        };

        try {
            $browser->request('POST', '/login', [
                '_username' => 'alice',
                '_password' => Kernel::USERS['alice'],
                '_csrf_token' => self::formToken($page),
            ]);
        } finally {
            $spy->before = null;
        }

        self::assertTrue($browser->getResponse()->isRedirect('/flash/show'), (string) $browser->getResponse()->getContent());
        self::assertSame([], self::sessionCookies($browser), 'no cookie is sent');
        self::assertSame($old, $this->sessionId($browser));
        self::assertArrayNotHasKey('_security_main', $this->attributes($old), 'the old id is not signed in');
        self::assertSame([], $this->document($old)['_symfony_flashes'] ?? [], 'the message was not stored');
        $warnings = $this->logger($browser)->messages('warning');
        self::assertContains(self::FLASH_FAILED, $warnings);
        self::assertContains(self::DROPPED, $warnings, 'the token was refused');

        $browser->followRedirect();
        self::assertSame('[]', $browser->getResponse()->getContent());
        $browser->request('GET', '/home');
        self::assertSame('user: anonymous', $browser->getResponse()->getContent());
    }

    private function logger(KernelBrowser $browser): MemoryLogger
    {
        $logger = $browser->getContainer()->get('logger');
        self::assertInstanceOf(MemoryLogger::class, $logger);

        return $logger;
    }
}
